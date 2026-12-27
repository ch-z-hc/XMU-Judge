<?php declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\{ArrayParameterType, Connection};
use DomainException;

/** 网页和后台试判共用题目归属、绑定比赛和提交检查。 */
final class XmuProblemAccess
{
    public const AUTHORED = 'SELECT probid FROM xmu_problem_author WHERE userid = ?
        UNION SELECT cp.probid FROM xmu_contest_author a JOIN contestproblem cp ON cp.cid = a.cid WHERE a.userid = ?';

    public function __construct(private readonly Connection $db) {}

    /** @return array{bool, bool, bool} 可编辑、可删除、可应用试判 */
    public function permissions(int $pid, ?int $uid, bool $admin): array
    {
        $owned = !$admin && $uid !== null && $this->db->fetchOne(
            'SELECT 1 FROM (' . self::AUTHORED . ') a WHERE a.probid = ?', [$uid, $uid, $pid]
        );
        $bindings = $this->db->fetchAssociative(
            'SELECT COUNT(*) AS n, MAX(c.enabled = 1 OR c.is_locked = 1 OR a.published_at IS NOT NULL OR r.cid IS NOT NULL) AS locked
               FROM contestproblem cp
               JOIN contest c ON c.cid = cp.cid
               LEFT JOIN xmu_contest_author a ON a.cid = c.cid
               LEFT JOIN xmu_rated_contest r ON r.cid = c.cid
              WHERE cp.probid = ?', [$pid]
        );
        $hasSubs = (bool)$this->db->fetchOne('SELECT 1 FROM submission WHERE probid = ? LIMIT 1', [$pid]);
        $canApply = ($admin || $owned) && !$bindings['locked'] && !$hasSubs;
        return [$admin || $canApply, ($admin || $canApply) && !$hasSubs && !$bindings['n'], $canApply];
    }

    /** 后台任务没有 HTTP 会话，领取和执行时重新核对账号状态与角色。 */
    public function canRun(int $pid, int $uid): bool
    {
        $user = $this->db->fetchAssociative(
            "SELECT MAX(r.role IN ('admin', 'jury')) AS jury, MAX(r.role = 'team' AND tc.externalid = 'xmu-solo') AS solo
               FROM user u JOIN userrole ur USING (userid) JOIN role r USING (roleid)
               LEFT JOIN team t ON t.teamid = u.teamid LEFT JOIN team_category tc ON tc.categoryid = t.categoryid
              WHERE u.userid = ? AND u.enabled = 1 AND (u.teamid IS NULL OR t.enabled = 1)
              HAVING MAX(r.role = 'judgehost') = 0", [$uid]
        );
        return $user && ($user['jury'] || $user['solo']) && $this->permissions($pid, $uid, (bool)$user['jury'])[0];
    }

    public function contests(int $pid): array
    {
        return $this->db->fetchFirstColumn('SELECT cid FROM contestproblem WHERE probid = ? ORDER BY cid', [$pid]);
    }

    /** 与发布保持一致，按比赛编号锁定比赛，再锁定题目，最后核对关联有无变化。 */
    public function lockForApply(int $pid, array $contests): void
    {
        if ($contests) {
            $this->db->fetchFirstColumn('SELECT cid FROM contest WHERE cid IN (?) ORDER BY cid FOR UPDATE',
                [$contests], [ArrayParameterType::INTEGER]);
        }
        $this->db->fetchOne('SELECT probid FROM problem WHERE probid = ? FOR UPDATE', [$pid]);
        if ($contests !== $this->db->fetchFirstColumn(
            'SELECT cid FROM contestproblem WHERE probid = ? ORDER BY cid FOR UPDATE', [$pid]
        )) {
            throw new DomainException('关联比赛已变化，请刷新后重新确认。');
        }
    }
}
