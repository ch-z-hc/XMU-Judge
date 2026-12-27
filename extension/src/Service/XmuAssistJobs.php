<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\Problem;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;

/** 检查期间不写题目、试判稿或测试点。只有确认采纳才将同一版本的候选稿交给原有保存流程。 */
final class XmuAssistJobs
{
    public function __construct(
        private readonly Connection $db,
        private readonly EntityManagerInterface $em,
        private readonly XmuProblemAccess $access,
        private readonly XmuProblemEditor $editor,
        private readonly XmuBuildFiles $files,
        private readonly XmuBuildJobs $build,
    ) {}

    public static function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function isAdmin(int $uid): bool
    {
        return (bool)$this->db->fetchOne("SELECT MAX(r.role IN ('admin', 'super_admin')) AND NOT MAX(r.role = 'judgehost')
            FROM user u JOIN userrole ur USING (userid) JOIN role r USING (roleid)
            LEFT JOIN team t ON t.teamid = u.teamid
            WHERE u.userid = ? AND u.enabled = 1 AND (u.teamid IS NULL OR t.enabled = 1)", [$uid]);
    }

    private function online(): bool
    {
        return (bool)$this->db->fetchOne("SELECT IS_USED_LOCK('xmu_assist_worker') IS NOT NULL");
    }

    /** 可选服务未安装时隐藏入口。工作进程离线时仍可查看和撤销本人的任务。 */
    public function available(int $pid, int $uid): bool
    {
        return $this->isAdmin($uid) && ($this->online() || (
            $this->db->fetchOne("SELECT 1 FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_name = 'xmu_problem_assist'")
            && $this->db->fetchOne('SELECT 1 FROM xmu_problem_assist WHERE probid = ? AND userid = ?', [$pid, $uid])
        ));
    }

    public function checkPermission(int $uid): void
    {
        if (!$this->isAdmin($uid)) {
            throw new DomainException('管理员权限已变化。');
        }
        if ($this->db->fetchOne('SELECT 1 FROM contest WHERE enabled = 1 AND starttime_enabled = 1
                AND starttime <= UNIX_TIMESTAMP() AND endtime > UNIX_TIMESTAMP() LIMIT 1')) {
            throw new DomainException('比赛进行中，暂不发送题目或执行复测。');
        }
    }

    public function checkSource(array $task): void
    {
        $pid = (int)$task['probid'];
        $this->verifyVersion($pid, (int)$task['userid'], (int)$task['version'], false);
        if ($task['impact'] !== $this->access->impact($pid, false)['token']) {
            throw new DomainException('关联比赛或提交已变化，请刷新后重新检查。');
        }
        $this->files->snapshot($pid, $task['fingerprint']);
    }

    private function verifyVersion(int $pid, int $uid, int $version, bool $lock = true): void
    {
        $current = $this->db->fetchAssociative('SELECT version, state FROM xmu_problem_build
            WHERE probid = ? AND userid = ?' . ($lock ? ' FOR UPDATE' : ''), [$pid, $uid]);
        if ($version !== (int)($current['version'] ?? 0) || in_array($current['state'] ?? '', ['queued', 'running'], true)) {
            throw new DomainException('试判稿已变化或正在运行，请刷新后重新检查。');
        }
    }

    public function enqueue(int $pid, int $uid, int $version, string $fingerprint, string $text): void
    {
        $draft = self::encode(XmuBuildJobs::draft($text));
        $this->db->transactional(function () use ($pid, $uid, $version, $fingerprint, $draft): void {
            $this->db->fetchOne('SELECT probid FROM problem WHERE probid = ? FOR UPDATE', [$pid]);
            $this->db->fetchOne('SELECT userid FROM user WHERE userid = ? FOR UPDATE', [$uid]);
            $this->checkPermission($uid);
            if (!$this->online()) {
                throw new DomainException('检查服务暂时离线，请稍后重新发起。');
            }
            $this->verifyVersion($pid, $uid, $version);
            if ($this->db->fetchOne("SELECT 1 FROM xmu_problem_assist WHERE userid = ?
                    AND state IN ('queued', 'running') FOR UPDATE", [$uid])) {
                throw new DomainException('已有题目正在检查，请等它完成或先取消。');
            }
            $this->files->snapshot($pid, $fingerprint);
            $this->db->delete('xmu_problem_assist', ['probid' => $pid, 'userid' => $uid]);
            $this->db->insert('xmu_problem_assist', [
                'probid' => $pid, 'userid' => $uid, 'request_id' => bin2hex(random_bytes(16)), 'version' => $version,
                'state' => 'queued', 'fingerprint' => $fingerprint, 'impact' => $this->access->impact($pid, false)['token'],
                'draft' => $draft, 'message' => '等待检查',
            ]);
        });
    }

    public function status(int $pid, int $uid): array
    {
        $row = $this->db->fetchAssociative("SELECT request_id AS id, version, state, message, review, fingerprint, impact,
                   IF(state = 'ready', draft, NULL) AS draft
            FROM xmu_problem_assist WHERE probid = ? AND userid = ?", [$pid, $uid]);
        if (!$row) {
            return ['state' => 'none'];
        }
        $row['version'] = (int)$row['version'];
        $row['review'] = json_decode($row['review'] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
        $row['stale'] = false;
        if ($row['state'] === 'ready') {
            try {
                $this->checkSource($row + ['probid' => $pid, 'userid' => $uid]);
                if (isset($row['review']['candidate'])) {
                    // 刷新后可恢复本次检查时的原始输入，候选稿只供服务端采纳。
                    $row['original'] = json_decode($row['draft'], true, flags: JSON_THROW_ON_ERROR);
                }
            } catch (DomainException) {
                $row['stale'] = true;
            }
        } elseif (in_array($row['state'], ['queued', 'running'], true) && !$this->online()) {
            $row['message'] = '检查服务离线，可取消本次检查。';
        }
        unset($row['fingerprint'], $row['impact'], $row['draft'], $row['review']['candidate']);
        return $row;
    }

    public function discard(int $pid, int $uid, string $id): void
    {
        $this->db->delete('xmu_problem_assist', ['probid' => $pid, 'userid' => $uid, 'request_id' => $id]);
    }

    public function accept(int $pid, int $uid, string $id, string $text): void
    {
        $key = [$pid, $uid, $id];
        $sql = "SELECT impact FROM xmu_problem_assist
                 WHERE probid = ? AND userid = ? AND request_id = ? AND state = 'ready'";
        $impact = $this->db->fetchOne($sql, $key);
        if (!$impact) {
            throw new DomainException('这份建议已失效，请重新检查。');
        }
        $contests = $this->access->contests($pid);
        $this->db->transactional(function () use ($pid, $uid, $id, $key, $impact, $contests, $text): void {
            $this->access->lockForApply($pid, $contests, $impact);
            $this->db->fetchOne('SELECT userid FROM user WHERE userid = ? FOR UPDATE', [$uid]);
            $this->checkPermission($uid);
            $row = $this->db->fetchAssociative("SELECT version, fingerprint, draft, review FROM xmu_problem_assist
                WHERE probid = ? AND userid = ? AND request_id = ? AND state = 'ready' FOR UPDATE", $key);
            if (!$row || $row['draft'] !== self::encode(XmuBuildJobs::draft($text))) {
                throw new DomainException('当前输入已变化。请保留修改并重新检查。');
            }
            $version = (int)$row['version'];
            $this->verifyVersion($pid, $uid, $version);
            $this->files->snapshot($pid, $row['fingerprint']);
            $review = json_decode($row['review'], true, flags: JSON_THROW_ON_ERROR);
            if (!$review['passed'] || !$review['changes'] || !isset($review['candidate'])) {
                throw new DomainException('这份建议没有通过复测的修改。');
            }
            $problem = $this->em->find(Problem::class, $pid);
            $candidate = $review['candidate'];
            if ($review['statement']) {
                $original = $this->editor->fields($problem);
                if (!XmuProblemReview::mayEditText($problem, $original, $this->access->permissions($pid, $uid, true)[2])) {
                    throw new DomainException('当前题面不允许写入，请核对关联比赛和提交。');
                }
                $fields = array_intersect_key($candidate['statement'], XmuProblemReview::SECTIONS) + $original;
                $this->editor->save($problem, $uid, $original, $fields, false, false);
                $this->em->flush();
            }
            // 使用服务端保留的候选稿启动常规试判，客户端不能替换其中的程序或扩大写入范围。
            $this->build->change($problem, $uid, $version, 'run', self::encode($candidate['draft']),
                $this->files->snapshot($pid)['fingerprint'], $id);
            $this->discard($pid, $uid, $id);
        });
    }
}
