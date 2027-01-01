<?php declare(strict_types=1);

namespace App\Service;

use App\Utils\Utils;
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
        private readonly XmuPractice $practice,
    ) {}

    public function isDeleted(int $pid): bool
    {
        return (bool)$this->db->fetchOne('SELECT 1 FROM xmu_problem_deleted WHERE probid = ?', [$pid]);
    }

    // 仅用于比对浏览器历史记录的归属，避免在历史中留下用户编号或会话 ID。
    public function submissionFormScope(int $pid, int $uid, string $session): string
    {
        return hash_hmac('sha256', serialize(['submission-form', $pid, $uid, $session]), $this->secret);
    }

    /** @return array{bool, bool, bool, ?string, bool} 可编辑、可删除、可应用验题、锁定原因、仅从题库移除 */
    public function permissions(int $pid, ?int $uid, bool $admin, bool $allowRemoval = false): array
    {
        if ($this->isDeleted($pid)) {
            return [false, false, false, null, false];
        }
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
        // 物理删除会级联删除比赛题目和提交。评委的编辑权限不包含移除关联题目的权限。
        $removeOnly = $hasSubs || $bindings['n'] || $this->db->fetchOne(
            'SELECT 1 FROM xmu_history_submission WHERE probid = ? LIMIT 1', [$pid]
        );
        $canDelete = $removeOnly ? $admin && $allowRemoval : $admin || $canApply;
        return [$admin || $canApply, $canDelete, $canApply, $admin || $owned ? $reason : null, $removeOnly];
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

    /** 题库标识、网页和后台任务共用账号检查。非管理员还须核对题目本身的出题人。 */
    public function trialActors(array $uids): array
    {
        if (!$uids) {
            return [];
        }
        return $this->db->fetchAllAssociativeIndexed(
            "SELECT u.userid, u.teamid, MAX(r.role IN ('admin', 'super_admin')) AS admin
               FROM user u JOIN userrole ur USING (userid) JOIN role r USING (roleid)
               LEFT JOIN team t ON t.teamid = u.teamid LEFT JOIN team_category tc ON tc.categoryid = t.categoryid
              WHERE u.userid IN (?) AND u.enabled = 1 AND (u.teamid IS NULL OR t.enabled = 1)
                AND (tc.externalid IS NULL OR tc.externalid <> 'xmu-team')
              GROUP BY u.userid, u.teamid
             HAVING MAX(r.role = 'judgehost') = 0 AND (admin
                 OR MAX(r.role = 'team' AND tc.externalid = 'xmu-solo')
                 OR MAX(r.role = 'jury' AND (u.teamid IS NULL OR tc.externalid = 'xmu-solo')))",
            [$uids], [ArrayParameterType::INTEGER]
        );
    }

    public function isProblemAuthor(int $pid, int $uid): bool
    {
        return (bool)$this->db->fetchOne('SELECT 1 FROM xmu_problem_author WHERE probid = ? AND userid = ?', [$pid, $uid]);
    }

    /** 将题目加入自己的比赛不授予验题资格。公开后可以复验，原题和数据的写权限仍由 permissions 决定。 */
    public function trialMode(int $pid, int $uid): ?string
    {
        $user = $this->trialActors([$uid])[$uid] ?? null;
        if (!$user || $this->isDeleted($pid)) {
            return null;
        }
        if ($user['admin']) {
            return 'admin';
        }
        if (!$this->isProblemAuthor($pid, $uid)) {
            return null;
        }
        if ($this->permissions($pid, $uid, false)[2]) {
            return 'author';
        }
        if (!$this->dataReleased($pid) || $this->practice->hasLiveContest()
            || $this->hasActiveVirtualParticipationForProblem($pid, $uid, $user['teamid'])) {
            return null;
        }
        return 'author';
    }

    public function canRun(int $pid, int $uid): bool
    {
        return $this->trialMode($pid, $uid) !== null;
    }

    public function publicProblemIds(array $pids, ?array $archive = null): array
    {
        $cids = array_keys($archive ?? $this->practice->archive());
        return $cids ? $this->db->fetchFirstColumn(
            'SELECT DISTINCT probid FROM contestproblem WHERE allow_submit = 1 AND cid IN (?) AND probid IN (?)',
            [$cids, $pids], [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER]
        ) : [];
    }

    public function dataReleased(int $pid, ?bool $archived = null): bool
    {
        $archived ??= (bool)$this->practice->archive(onlyPid: $pid);
        if (!$archived || $this->isDeleted($pid)) {
            return false;
        }
        return $this->practice->allContestsFinished($pid);
    }

    public function hasActiveVirtualParticipationForProblem(int $pid, ?int $userId, ?int $teamId): bool
    {
        if ($teamId === null && $userId === null) {
            return false;
        }
        $now = Utils::now();
        $clauses = [];
        $params = [$pid, $now, $now];
        if ($teamId !== null) {
            $clauses[] = 'v.teamid = ?';
            $params[] = $teamId;
        }
        if ($userId !== null) {
            $clauses[] = 'v.userid = ?';
            $params[] = $userId;
            $clauses[] = 'EXISTS (SELECT 1 FROM xmu_roster r WHERE r.teamid = v.teamid AND r.userid = ?)';
            $params[] = $userId;
        }
        return (bool)$this->db->fetchOne(
            'SELECT 1
               FROM xmu_virtual_participation v
               JOIN contestproblem cp ON cp.cid = v.cid AND cp.probid = ?
              WHERE v.starttime <= ? AND v.endtime > ? AND (' . implode(' OR ', $clauses) . ')
                AND NOT ' . XmuContestRegistration::OFFICIAL_PARTICIPANT . '
              LIMIT 1',
            $params
        );
    }

    public function contests(int $pid): array
    {
        return $this->db->fetchFirstColumn('SELECT cid FROM contestproblem WHERE probid = ? ORDER BY cid', [$pid]);
    }

    /** 仅追加正式点。已发布比赛须全部结束并解冻，历史回放不等同于原生提交。 */
    public function appendPolicy(int $pid, int $uid, string $principal, string $binding): array
    {
        $impact = $this->impact($pid, false);
        $published = !$impact['drafts'];
        $contests = $this->db->fetchAllAssociative(
            'SELECT c.cid, c.starttime_enabled, c.activatetime, c.starttime, c.endtime, c.deactivatetime,
                    c.freezetime, c.unfreezetime, r.cid AS rated,
                    (c.enabled OR a.published_at IS NOT NULL) AND
                      (c.endtime IS NULL OR c.endtime > UNIX_TIMESTAMP() OR (c.freezetime IS NOT NULL
                          AND (c.unfreezetime IS NULL OR c.unfreezetime > UNIX_TIMESTAMP()))) AS protected,
                    EXISTS (SELECT 1 FROM xmu_virtual_participation v WHERE v.cid = c.cid
                        AND v.starttime <= UNIX_TIMESTAMP(NOW(6)) AND v.endtime > UNIX_TIMESTAMP(NOW(6))) AS playing
               FROM contestproblem cp JOIN contest c ON c.cid = cp.cid
               LEFT JOIN xmu_contest_author a ON a.cid = c.cid
               LEFT JOIN xmu_rated_contest r ON r.cid = c.cid
              WHERE cp.probid = ? ORDER BY c.cid', [$pid]
        );
        $historyCount = (int)$this->db->fetchOne('SELECT COUNT(*) FROM xmu_history_submission WHERE probid = ?', [$pid]);
        $history = $historyCount > 0;
        $mode = $this->trialMode($pid, $uid);
        $reason = match (true) {
            $principal === '' => '请使用本人账号重新登录。',
            $principal !== $mode || !in_array($mode, ['admin', 'author'], true)
                || (($published || $history) && $mode !== 'admin') => '当前账号无权追加正式点。',
            $impact['locked'] => '关联比赛已锁定或封存。',
            $impact['hasSubmissions'] => '本题已有原生提交，不能追加正式点。',
            array_filter(array_column($contests, 'rated')) !== [] => '本题已关联积分赛。',
            array_filter(array_column($contests, 'protected')) !== [] => '关联比赛尚未结束或解冻。',
            array_filter(array_column($contests, 'playing')) !== [] => '本题仍有虚拟参赛进行中。',
            XmuContestCheck::shouldPauseProblemJobs($this->db) => '比赛进行中，暂不能追加正式点。',
            default => '',
        };
        $approval = $reason ? null : hash_hmac('sha256', serialize([
            'append', $pid, $uid, $mode, $impact['token'], $contests, $historyCount, $binding,
        ]), $this->secret);
        return compact('published', 'history', 'historyCount', 'reason', 'approval');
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
