<?php declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use DomainException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final class XmuFeedback
{
    public const PAGE_SIZE = 40;
    public const MAX_LENGTH = 8000;

    public function __construct(private readonly Connection $db) {}

    public function count(int $uid, bool $inbox): int
    {
        return (int) ($inbox
            ? $this->db->fetchOne('SELECT COUNT(*) FROM xmu_feedback WHERE pending = 1')
            : $this->db->fetchOne('SELECT COUNT(*) FROM xmu_feedback WHERE owner_id = ? AND unread = 1', [$uid]));
    }

    private const SUMMARY = 'SELECT f.*, u.username, m.created_at
        FROM xmu_feedback f JOIN user u ON u.userid = f.owner_id
        JOIN xmu_feedback_message m ON m.id = f.last_message';

    public function threads(int $uid, bool $inbox, int $page): array
    {
        $sql = self::SUMMARY . ($inbox
            ? ' ORDER BY f.pending DESC, f.last_message DESC'
            : ' WHERE f.owner_id = ? ORDER BY f.unread DESC, f.last_message DESC');
        return $this->db->fetchAllAssociative($sql . ' LIMIT ' . (self::PAGE_SIZE + 1)
            . ' OFFSET ' . (($page - 1) * self::PAGE_SIZE), $inbox ? [] : [$uid]);
    }

    public function thread(int $uid, bool $inbox, int $id): array
    {
        $row = $this->db->fetchAssociative(self::SUMMARY . ' WHERE f.id = ?'
            . ($inbox ? '' : ' AND f.owner_id = ?'), $inbox ? [$id] : [$id, $uid]);
        if (!$row) {
            throw new NotFoundHttpException();
        }
        return $row;
    }

    public function messages(array $thread, int $since = 0): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT id, staff, body, image_count, created_at FROM xmu_feedback_message
             WHERE thread_id = ? AND id > ? AND id <= ? ORDER BY id',
            [$thread['id'], $since, $thread['last_message']]
        );
    }

    public function image(int $uid, bool $admin, int $message, int $position): string
    {
        $data = $this->db->fetchOne(
            'SELECT i.content FROM xmu_feedback_image i
             JOIN xmu_feedback_message m ON m.id = i.message_id
             JOIN xmu_feedback f ON f.id = m.thread_id
             WHERE i.message_id = ? AND i.position = ?' . ($admin ? '' : ' AND f.owner_id = ?'),
            $admin ? [$message, $position] : [$message, $position, $uid]
        );
        if (!$data) {
            throw new NotFoundHttpException();
        }
        return $data;
    }

    public function read(int $uid, int $id, int $last): void
    {
        // 只确认浏览器已显示的那条回复，保留同时到达的新回复。
        $this->db->executeStatement('UPDATE xmu_feedback SET unread = 0
            WHERE owner_id = ? AND id = ? AND last_message = ? AND unread = 1', [$uid, $id, $last]);
    }

    private function previous(int $uid, string $key, ?string $formKey = null): array|false
    {
        return $this->db->fetchAssociative('SELECT id, thread_id, request_key, staff, body, image_count
            FROM xmu_feedback_message WHERE sender_id = ? AND request_key IN (?, ?)
            ORDER BY (request_key = ?) DESC LIMIT 1', [$uid, $key, $formKey, $key]);
    }

    private function checkRate(int $uid, int $images): void
    {
        $recent = $this->db->fetchAssociative('SELECT COUNT(*) AS total, COALESCE(SUM(image_count),0) AS images
            FROM xmu_feedback_message WHERE sender_id = ? AND created_at >= ?', [$uid, time() - 60]);
        if ($recent['total'] >= 20 || $recent['images'] + $images > 20) {
            throw new TooManyRequestsHttpException(60, '发送较频繁，请稍后再试。');
        }
    }

    public function send(int $uid, bool $inbox, int $id, string $key, string $body, array $files): int
    {
        if ($id) {
            $this->thread($uid, $inbox, $id);
        } elseif ($inbox) {
            throw new NotFoundHttpException();
        }
        $body = trim(str_replace(["\r\n", "\r"], "\n", $body));
        if (!preg_match('/^[a-f0-9]{32}$/D', $key)) {
            throw new DomainException('请刷新页面后再发送。');
        }
        if (!mb_check_encoding($body, 'UTF-8') || mb_strlen($body) > self::MAX_LENGTH) {
            throw new DomainException('每条消息最多 ' . self::MAX_LENGTH . ' 个字符。');
        }
        if (!$files && !preg_match('/[^\p{Z}\p{C}\s]/u', $body)) {
            throw new DomainException('请填写内容或添加图片。');
        }
        // 断网重试会沿用表单标识。同一份图文只保存一次，改稿或换图是新消息。
        $formKey = $key;
        $hashes = XmuFeedbackImage::fingerprints($files);
        $key = substr(hash('sha256', serialize([$formKey, $inbox, $id, $body, $hashes])), 0, 32);
        $previous = $this->previous($uid, $key, $formKey);
        if ($previous && $previous['request_key'] === $key) {
            return (int)$previous['thread_id'];
        }
        // 发布前已送达、发布后才重试的消息只有旧表单标识，需核对已保存的正文和图片。
        if ($previous && (!$id || $id === (int)$previous['thread_id']) && $inbox === (bool)$previous['staff']
            && $body === $previous['body'] && count($files) === (int)$previous['image_count']) {
            $images = array_map(XmuFeedbackImage::encode(...), array_values($files));
            $stored = $files ? $this->db->fetchFirstColumn('SELECT SHA2(content, 256) FROM xmu_feedback_image
                WHERE message_id = ? ORDER BY position', [$previous['id']]) : [];
            if ($stored === array_map(static fn(string $image) => hash('sha256', $image), $images)) {
                return (int)$previous['thread_id'];
            }
        }
        $this->checkRate($uid, count($files));

        $images ??= array_map(XmuFeedbackImage::encode(...), array_values($files));
        try {
            return $this->db->transactional(function (Connection $db) use ($uid, $id, $inbox, $key, $body, $images): int {
                // 转码期间可能已有其他请求送达，锁定发送者后再复核额度。
                $db->fetchOne('SELECT userid FROM `user` WHERE userid = ? FOR UPDATE', [$uid]);
                $this->checkRate($uid, count($images));
                if ($id) {
                    // 同一对话的最后一条消息及其待回复状态必须一起更新。
                    $db->fetchOne('SELECT id FROM xmu_feedback WHERE id = ? FOR UPDATE', [$id]);
                } else {
                    $subject = trim(preg_replace('/\s+/u', ' ', $body));
                    $db->insert('xmu_feedback', [
                        'owner_id' => $uid, 'subject' => $subject === '' ? '图片反馈' : mb_substr($subject, 0, 100),
                    ]);
                    $id = (int)$db->lastInsertId();
                }
                $db->insert('xmu_feedback_message', [
                    'thread_id' => $id, 'sender_id' => $uid, 'staff' => (int)$inbox, 'body' => $body,
                    'created_at' => time(), 'image_count' => count($images), 'request_key' => $key,
                ]);
                $mid = (int)$db->lastInsertId();
                foreach ($images as $pos => $image) {
                    $db->insert('xmu_feedback_image', [
                        'message_id' => $mid, 'position' => $pos, 'content' => $image,
                    ], ['content' => ParameterType::BINARY]);
                }
                // 补充信息不代表已看过管理员回复，只有浏览器确认可见后才清除未读。
                $changes = ['last_message' => $mid, 'pending' => (int)!$inbox];
                if ($inbox) {
                    $changes['unread'] = 1;
                }
                $db->update('xmu_feedback', $changes, ['id' => $id]);
                return $id;
            });
        } catch (UniqueConstraintViolationException|TooManyRequestsHttpException $error) {
            // 同一条消息可能刚好用完额度，重试仍返回已保存的对话。
            $previous = $this->previous($uid, $key) ?: throw $error;
            return (int)$previous['thread_id'];
        }
    }
}
