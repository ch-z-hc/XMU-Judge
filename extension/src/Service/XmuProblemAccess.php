<?php declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\{ArrayParameterType, Connection};
use DomainException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** 网页和后台验题共用题目归属、绑定比赛和提交检查。 */
final class XmuProblemAccess
{
    public const AUTHORED = 'SELECT probid FROM xmu_problem_author WHERE userid = ?
        UNION SELECT cp.probid FROM xmu_contest_author a JOIN contestproblem cp ON cp.cid = a.cid WHERE a.userid = ?';

    public function __construct(
        private readonly Connection $db,
        #[Autowire('%kernel.secret%')] private readonly string $secret,
    ) {}

    /** @return array{bool, bool, bool, ?string} 可编辑、可删除、可应用验题、仅作者与评委可见的锁定原因 */
    public function permissions(int $pid, ?int $uid, bool $admin): array
    {
        $owned = !$admin && $uid !== null && $this->db->fetchOne(
            'SELECT 1 FROM (' . self::AUTHORED . ') a WHERE a.probid = ?', [$uid, $uid, $pid]
        );
        $bindings = $this->db->fetchAssociative(
            'SELECT COUNT(*) AS n, MAX(c.enabled = 1 OR a.published_at IS NOT NULL) AS published,
                    MAX(c.is_locked = 1 OR c.finalizetime IS NOT NULL) AS locked, MAX(r.cid IS NOT NULL) AS rated
               FROM contestproblem cp
               JOIN contest c ON c.cid = cp.cid
               LEFT JOIN xmu_contest_author a ON a.cid = c.cid
               LEFT JOIN xmu_rated_contest r ON r.cid = c.cid
              WHERE cp.probid = ?', [$pid]
        );
        $hasSubs = (bool)$this->db->fetchOne('SELECT 1 FROM submission WHERE probid = ? LIMIT 1', [$pid]);
        $reason = match (true) {
            (bool)$bindings['published'] => '关联比赛已发布。',
            (bool)$bindings['locked'] => '关联比赛已锁定。',
            (bool)$bindings['rated'] => '本题已关联积分赛。',
            $hasSubs => '本题已有提交，评测机验题也计入提交。',
            default => null,
        };
        $canApply = ($admin || $owned) && $reason === null;
        return [$admin || $canApply, ($admin || $canApply) && !$hasSubs && !$bindings['n'], $canApply,
            $admin || $owned ? $reason : null];
    }

    /** 草稿名称仅供有比赛管理权限的用户核对，校验值不暴露其他场次的编号和名称。 */
    public function impact(int $pid, bool $manager): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT c.cid, c.name, cp.shortname, c.enabled, c.is_locked, c.finalizetime, a.published_at, r.cid AS rated
               FROM contestproblem cp JOIN contest c ON cp.cid = c.cid
               LEFT JOIN xmu_contest_author a ON a.cid = c.cid
               LEFT JOIN xmu_rated_contest r ON r.cid = c.cid
              WHERE cp.probid = ? ORDER BY cp.cid', [$pid]
        );
        $lastSubmission = $this->db->fetchOne(
            'SELECT submitid FROM submission WHERE probid = ? ORDER BY submitid DESC LIMIT 1', [$pid]
        );
        return [
            'count' => count($rows),
            'names' => $manager ? array_column($rows, 'name') : [],
            'drafts' => !array_filter($rows, static fn(array $row) => $row['enabled'] || $row['published_at'] !== null),
            'locked' => (bool)array_filter($rows, static fn(array $row) => $row['is_locked'] || $row['finalizetime'] !== null),
            'hasSubmissions' => $lastSubmission !== false,
            'token' => hash_hmac('sha256', serialize(['problem-impact', $pid, $rows, $lastSubmission]), $this->secret),
        ];
    }

    /** 后台任务没有 HTTP 会话，领取和执行时重新核对账号状态与角色。 */
    private function actor(int $uid): array|false
    {
        return $this->db->fetchAssociative(
            "SELECT MAX(r.role IN ('admin', 'super_admin')) AS admin, MAX(r.role = 'jury') AS jury,
                    MAX(r.role = 'team' AND tc.externalid = 'xmu-solo') AS solo, MAX(tc.externalid = 'xmu-team') AS shared,
                    MAX(u.teamid IS NULL OR tc.externalid = 'xmu-solo') AS personal
               FROM user u JOIN userrole ur USING (userid) JOIN role r USING (roleid)
               LEFT JOIN team t ON t.teamid = u.teamid LEFT JOIN team_category tc ON tc.categoryid = t.categoryid
              WHERE u.userid = ? AND u.enabled = 1 AND (u.teamid IS NULL OR t.enabled = 1)
              HAVING MAX(r.role = 'judgehost') = 0", [$uid]
        );
    }

    public function canRun(int $pid, int $uid): bool
    {
        $user = $this->actor($uid);
        return $user && ($user['admin'] || $user['jury'] || $user['solo'])
            && $this->permissions($pid, $uid, $user['admin'] || $user['jury'])[0];
    }

    /** 评委处理他人的题目时只能本地验题。 */
    public function trialMode(int $pid, int $uid): ?string
    {
        $user = $this->actor($uid);
        if (!$user || $user['shared']) {
            return null;
        }
        if ($user['admin']) {
            return 'admin';
        }
        if (($user['solo'] || ($user['jury'] && $user['personal'])) && $this->permissions($pid, $uid, false)[0]) {
            return 'author';
        }
        return $user['jury'] && !$this->db->fetchOne(
            'SELECT 1 FROM (' . self::AUTHORED . ') a WHERE a.probid = ?', [$uid, $uid, $pid]
        ) ? 'local' : null;
    }

    public function contests(int $pid): array
    {
        return $this->db->fetchFirstColumn('SELECT cid FROM contestproblem WHERE probid = ? ORDER BY cid', [$pid]);
    }

    /** 与发布保持一致，按比赛编号锁定比赛，再锁定题目，最后核对关联有无变化。 */
    public function lockForApply(int $pid, array $contests, string $expected): void
    {
        if ($contests) {
            $this->db->fetchFirstColumn('SELECT cid FROM contest WHERE cid IN (?) ORDER BY cid FOR UPDATE',
                [$contests], [ArrayParameterType::INTEGER]);
        }
        $this->db->fetchOne('SELECT probid FROM problem WHERE probid = ? FOR UPDATE', [$pid]);
        if ($contests !== $this->db->fetchFirstColumn(
            'SELECT cid FROM contestproblem WHERE probid = ? ORDER BY cid FOR UPDATE', [$pid]
        ) || !hash_equals($this->impact($pid, false)['token'], $expected)) {
            throw new DomainException('关联比赛或提交已变化，请刷新后重新核对影响范围。');
        }
    }
}
