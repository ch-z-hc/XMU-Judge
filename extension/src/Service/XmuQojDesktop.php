<?php declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;
use DomainException;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/** 只有发起人本人在发起验证的 XMU 会话中能操作窗口。造题服务只有按题号读取的入口。 */
final class XmuQojDesktop
{
    private const KEY = 'xmu_qoj_window';
    private const ERRORS = [
        'busy' => '已有验证窗口或服务繁忙，请关闭旧窗口，稍后重试。',
        'home' => '请在窗口中登录并返回 QOJ 首页，等首页加载完成后再确认。',
        'login' => 'QOJ 首页仍显示未登录，请先完成登录。',
        'unknown' => '没有在 QOJ 首页确认登录状态，请检查是否已完成网站验证。',
        'changed' => 'QOJ 账号发生变化，请刷新官网首页后重新确认。',
        'different' => '请使用上次验证的 QOJ 账号。更换账号需先解除网页绑定。',
        'expired' => '验证窗口已关闭或超时，请重新打开。',
        'limited' => 'QOJ 暂时限制访问，请稍后重试。',
        'denied' => 'QOJ 未允许读取此题，请核对题目状态和访问权限。',
        'size' => 'QOJ 题面超过大小限制。',
        'format' => '无法核实 QOJ 题面格式，请检查原题。',
        'contest' => '未核实比赛已结束或题数超出限制，请填写已公开的题号。',
    ];

    public function __construct(private readonly Connection $db) {}

    private function request(#[\SensitiveParameter] array $data): array
    {
        $socket = getenv('XMU_QOJ_DESKTOP_SOCKET') ?: '/run/xmu-judge-qoj-desktop/control.sock';
        $stream = @stream_socket_client('unix://' . $socket, $errno, $why, 1);
        if (!$stream) {
            return [];
        }
        try {
            $readPage = $data['op'] === 'read';
            $limit = $readPage ? 15000000 : 2048;
            $end = time() + ($readPage ? 60 : ($data['op'] === 'finish' ? 14 : 3));
            $line = json_encode($data, JSON_THROW_ON_ERROR) . "\n";
            if (@fwrite($stream, $line) !== strlen($line)) {
                return [];
            }
            $body = '';
            stream_set_timeout($stream, $readPage ? 5 : 2);
            while (!feof($stream) && time() < $end && strlen($body) < $limit) {
                $chunk = @fread($stream, 65536);
                if ($chunk === false || $chunk === '') {
                    if (stream_get_meta_data($stream)['timed_out']) {
                        if ($readPage) {
                            $this->db->executeStatement('UPDATE xmu_qoj_worker SET heartbeat=NOW() WHERE id=1');
                        }
                        continue;
                    }
                    break;
                }
                $body .= $chunk;
                if (str_ends_with($body, "\n")) {
                    $result = json_decode($body, true);
                    return is_array($result) ? $result : [];
                }
            }
            return [];
        } finally {
            fclose($stream);
        }
    }

    public function view(int $uid): ?array
    {
        $web = $this->db->fetchAssociative('SELECT version,hint,checked_at,expires_at,expires_at>NOW() AS live
            FROM xmu_qoj_web WHERE userid=?', [$uid]);
        if (!$web) {
            return null;
        }
        $web['live'] = $web['live'] && ($this->request([
            'op' => 'alive', 'uid' => $uid, 'version' => $web['version'],
        ])['status'] ?? '') === 'ready';
        $web['state'] = $web['live'] ? 'ready' : 'expired';
        return $web;
    }

    public function action(int $uid, SessionInterface $session, string $op, string $attempt): array
    {
        $current = $this->db->fetchAssociative('SELECT version,tag FROM xmu_qoj_web WHERE userid=?', [$uid]);
        if ($op === 'unlink') {
            if (!$current || !hash_equals($current['version'], $attempt)) {
                throw new DomainException('网页绑定已变化，请刷新。');
            }
            $this->db->transactional(function () use ($uid, $attempt) {
                $this->db->fetchOne('SELECT userid FROM user WHERE userid=? FOR UPDATE', [$uid]);
                $this->db->delete('xmu_qoj_web', ['userid' => $uid, 'version' => $attempt]);
                $this->db->executeStatement("UPDATE xmu_qoj_job SET state='cancelled', stage='网页绑定已解除',
                    detail='',updated_at=NOW() WHERE userid=? AND account_version=? AND state IN ('queued','running','waiting')",
                    [$uid, $attempt]);
            });
            $this->request(['op' => 'revoke', 'uid' => $uid, 'version' => $attempt]);
            $session->remove(self::KEY);
            return ['status' => 'closed'];
        }
        if ($op === 'start') {
            $version = $current['version'] ?? ('w' . substr(bin2hex(random_bytes(16)), 1));
            $owner = bin2hex(random_bytes(32));
            $attempt = bin2hex(random_bytes(16));
            $answer = $this->request(compact('uid', 'version', 'op', 'owner') + ['tag' => $current['tag'] ?? null]);
            if (($answer['status'] ?? '') === 'started') {
                $session->set(self::KEY, compact('uid', 'version', 'owner', 'attempt') + ['prior' => (bool)$current]);
                return ['status' => 'started', 'ticket' => $answer['ticket'], 'attempt' => $attempt,
                    'proof' => hash('sha256', 'xmu-qoj:' . $owner)];
            }
            throw self::error($answer);
        }
        $window = $session->get(self::KEY);
        if (!in_array($op, ['finish', 'ping', 'cancel'], true) || !$window || $window['uid'] !== $uid
            || !hash_equals($window['attempt'], $attempt)) {
            throw new DomainException(self::ERRORS['expired']);
        }
        $version = $window['version'];
        $reply = $this->request(compact('op', 'uid', 'version') + ['owner' => $window['owner']]);
        $status = $reply['status'] ?? '';
        if ($op === 'cancel' || $status === 'expired') {
            $session->remove(self::KEY);
        }
        if ($op === 'cancel' || ($op === 'ping' && $status === 'open')) {
            return ['status' => $status];
        }
        if ($op !== 'finish' || $status !== 'ready') {
            throw self::error($reply);
        }
        $session->remove(self::KEY);
        try {
            $count = $this->db->transactional(function () use ($uid, $version, $window, $reply) {
                $this->db->fetchOne('SELECT userid FROM user WHERE userid=? FOR UPDATE', [$uid]);
                $current = $this->db->fetchAssociative('SELECT version,tag FROM xmu_qoj_web WHERE userid=? FOR UPDATE', [$uid]);
                if ($window['prior'] !== (bool)$current || ($current && ($current['version'] !== $version
                    || !hash_equals($current['tag'], $reply['tag'])))) {
                    throw new DomainException('网页绑定已变化，请重新验证。');
                }
                $this->db->executeStatement('INSERT INTO xmu_qoj_web (userid,version,tag,hint,expires_at)
                    VALUES (?,?,?,?,NOW()+INTERVAL 8 HOUR) ON DUPLICATE KEY UPDATE checked_at=NOW(),expires_at=VALUES(expires_at)',
                    [$uid, $version, $reply['tag'], $reply['hint']]);
                return $this->db->executeStatement("UPDATE xmu_qoj_job SET state='queued',stage='排队中',percent=0,
                    detail='',updated_at=NOW(),account_version=? WHERE userid=? AND (account_version=? OR account_version IS NULL)
                    AND state='waiting'", [$version, $uid, $version]);
            });
        } catch (\Throwable $e) {
            $this->request(['op' => 'revoke', 'uid' => $uid, 'version' => $version]);
            throw $e;
        }
        return ['status' => 'ready', 'resumed' => $count];
    }

    public function requireReady(int $uid, string $version): void
    {
        if (!preg_match('/\Aw[0-9a-f]{31}\z/', $version)) {
            throw new DomainException('请使用网页验证后重试。');
        }
        $web = $this->view($uid);
        if (!$web || !$web['live'] || $web['version'] !== $version) {
            throw new DomainException('网页验证已失效，请用原账号重新验证。');
        }
    }

    public function page(int $uid, string $version, string $source): array
    {
        if (!preg_match('~\A(?:contest|problem)/[1-9][0-9]{0,7}\z~', $source)) {
            throw new DomainException('无效的 QOJ 来源。');
        }
        $this->requireReady($uid, $version);
        $reply = $this->request(compact('uid', 'version', 'source') + ['op' => 'read']);
        if (($reply['status'] ?? '') !== 'ok') {
            throw self::error($reply);
        }
        $html = $reply['html'] ?? null;
        $pdf = $reply['pdf'] ?? null;
        if (!is_string($html) || !is_string($pdf) || !$html || strlen($html) > 1048576 || strlen($pdf) > 11184812) {
            throw new DomainException(self::ERRORS['format']);
        }
        return ['account_page' => $html, 'account_pdf' => $pdf];
    }

    private static function error(array $reply): DomainException
    {
        return new DomainException(self::ERRORS[$reply['status'] ?? ''] ?? '隔离浏览器暂时不可用，请稍后重试。');
    }
}
