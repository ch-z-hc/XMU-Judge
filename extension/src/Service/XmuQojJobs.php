<?php declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;
use DomainException;

final class XmuQojJobs
{
    public const PAUSED_STATUS = '比赛期间暂停领取新任务';

    public function __construct(private readonly Connection $db, private readonly XmuQojDesktop $desktop) {}

    /** @return list<string> */
    public static function sources(string $text): array
    {
        if (strlen($text) > 8192) {
            throw new DomainException('题号清单过长，请分批提交。');
        }
        $items = preg_split('/[\s,，、]+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        $keys = [];
        foreach ($items ?: [] as $index => $item) {
            $normalized = preg_replace('/[?#].*$/', '', $item);
            if (preg_match('~\A#?([1-9]\d{0,7})\z~', $normalized, $m)) {
                $keys['problem/' . $m[1]] = true;
            } elseif (preg_match('~\A(?:https?://)?qoj\.ac/(?:contest/[1-9]\d{0,7}/)?problem/([1-9]\d{0,7})(?:/statement/[a-zA-Z_]+)?/?\z~i', $normalized, $m)) {
                $keys['problem/' . $m[1]] = true;
            } elseif (preg_match('~\A(?:https?://)?qoj\.ac/contest/([1-9]\d{0,7})/?\z~i', $normalized, $m)) {
                $keys['contest/' . $m[1]] = true;
            } else {
                $lineNo = $index + 1;
                throw new DomainException("第 {$lineNo} 项「{$item}」格式无效，请填写 QOJ 题号、题目链接或已结束的比赛链接。");
            }
        }
        if (!$keys || count($keys) > 30) {
            throw new DomainException('每次请提交 1 至 30 项。');
        }
        return array_keys($keys);
    }

    public function authorized(int $uid): bool
    {
        return (bool)$this->db->fetchOne(
            "SELECT 1
               FROM user u
               LEFT JOIN team t ON t.teamid = u.teamid
               LEFT JOIN team_category tc ON tc.categoryid = t.categoryid
              WHERE u.userid = ?
                AND u.enabled = 1
                AND (u.teamid IS NULL OR (t.enabled = 1 AND tc.externalid = 'xmu-solo'))
                AND NOT EXISTS (
                    SELECT 1 FROM userrole ur JOIN role r USING(roleid)
                     WHERE ur.userid = u.userid AND r.role = 'judgehost'
                )
                AND (
                    EXISTS (
                        SELECT 1 FROM userrole ur JOIN role r USING(roleid)
                         WHERE ur.userid = u.userid AND r.role IN ('admin', 'super_admin', 'jury')
                    )
                    OR (
                        tc.externalid = 'xmu-solo'
                        AND EXISTS (
                            SELECT 1 FROM userrole ur JOIN role r USING(roleid)
                             WHERE ur.userid = u.userid AND r.role = 'team'
                        )
                    )
                )",
            [$uid]
        );
    }

    public function enqueue(int $uid, array $sources, ?string $payload = null, ?int $parent = null, ?string $version = null): int
    {
        if ($payload !== null && (count($sources) !== 1 || !str_starts_with($sources[0], 'problem/'))) {
            throw new DomainException('补充题面时请只填写一个题号。');
        }
        $version = $payload === null ? $version : null;
        return $this->db->transactional(function () use ($uid, $sources, $payload, $parent, $version) {
            $this->db->fetchOne('SELECT userid FROM user WHERE userid = ? FOR UPDATE', [$uid]);
            if (!$this->authorized($uid)) {
                throw new DomainException('当前账号没有导入权限。');
            }
            if ($version !== null) {
                $this->desktop->requireReady($uid, $version);
            }
            $active = $this->db->fetchFirstColumn("SELECT source FROM xmu_qoj_job WHERE userid = ? AND state IN ('queued','running','waiting')", [$uid]);
            $new = array_diff(array_unique($sources), $active);
            if (count($new) + count($active) > 60) {
                throw new DomainException('当前任务较多，请等一部分完成后再添加。');
            }
            foreach ($new as $source) {
                $this->db->insert('xmu_qoj_job', [
                    'userid' => $uid, 'source' => $source, 'payload' => $payload, 'parentid' => $parent,
                    'account_version' => $version,
                ]);
            }
            return count($new);
        });
    }

    public function change(int $uid, int $id, bool $cancel, ?string $version = null): void
    {
        if ($cancel) {
            $updated = $this->db->executeStatement("UPDATE xmu_qoj_job SET state='cancelled', stage='已取消', detail='', updated_at=NOW()
                WHERE userid=? AND id=? AND state IN ('queued','running','waiting')", [$uid, $id]);
            if ($updated === 0) {
                throw new DomainException('未找到可取消的任务。');
            }
            return;
        }
        $this->db->transactional(function () use ($uid, $id, $version) {
            $this->db->fetchOne('SELECT userid FROM user WHERE userid=? FOR UPDATE', [$uid]);
            if (!$this->authorized($uid)) {
                throw new DomainException('当前账号没有导入权限。');
            }
            $job = $this->db->fetchAssociative("SELECT source,account_version,payload IS NOT NULL AS uploaded FROM xmu_qoj_job WHERE userid=? AND id=?
                AND state IN ('failed','blocked','cancelled') FOR UPDATE", [$uid, $id]);
            if (!$job || $this->db->fetchOne("SELECT COUNT(*)>=60 OR COALESCE(SUM(source=?),0)>0 FROM xmu_qoj_job
                    WHERE userid=? AND state IN ('queued','running','waiting')", [$job['source'], $uid])) {
                throw new DomainException('该任务已在处理中或当前队列已满。');
            }
            $version = $job['uploaded'] ? null : ($version ?? $job['account_version']);
            if ($version !== null) {
                $this->desktop->requireReady($uid, $version);
            }
            $this->db->executeStatement("UPDATE xmu_qoj_job SET state='queued', stage='排队中', percent=0,
                detail='', history=NULL, account_version=?, updated_at=NOW() WHERE userid=? AND id=?", [$version, $uid, $id]);
        });
    }

    public function listing(int $uid, int $page): array
    {
        $worker = $this->db->fetchAssociative('SELECT status, heartbeat>=NOW()-INTERVAL 30 SECOND AS online
            FROM xmu_qoj_worker WHERE id=1');
        $workerState = !$worker || !$worker['online'] ? 'offline'
            : ($worker['status'] === self::PAUSED_STATUS ? 'paused' : 'online');
        $active = (int)$this->db->fetchOne("SELECT COUNT(*) FROM xmu_qoj_job WHERE userid=? AND state IN ('queued','running')", [$uid]);
        $rows = $this->db->fetchAllAssociative("SELECT j.id,j.source,j.parentid,j.title,j.state,j.stage,j.percent,j.detail,j.history,
            j.account_version, j.payload IS NOT NULL AS uploaded, j.updated_at,
            CASE WHEN d.probid IS NULL THEN p.probid END AS probid,
            EXISTS (SELECT 1 FROM contestproblem cp WHERE cp.probid = p.probid) AS assigned,
            TIMESTAMPDIFF(SECOND,j.started_at,NOW()) AS elapsed
            FROM xmu_qoj_job j
            LEFT JOIN xmu_problem_author a ON a.probid=j.probid AND a.userid=j.userid
            LEFT JOIN problem p ON p.probid=a.probid
            LEFT JOIN xmu_problem_deleted d ON d.probid=j.probid
            WHERE j.userid=?
            ORDER BY (j.state IN ('running','queued','waiting')) DESC, (j.state='running') DESC,
                CASE WHEN j.state='queued' THEN j.id END, j.id DESC LIMIT 21 OFFSET " . (($page - 1) * 20), [$uid]);
        $more = count($rows) > 20;
        $jobs = array_slice($rows, 0, 20);
        foreach ($jobs as &$row) {
            $row['assigned'] = $row['probid'] !== null && $row['assigned'];
            if ($row['assigned']) {
                $row['probid'] = null;
            }
            $row['history'] = json_decode($row['history'] ?? '[]', true);
        }
        $account = $this->desktop->view($uid);
        return compact('jobs', 'active', 'worker', 'workerState', 'page', 'more', 'account');
    }
}
