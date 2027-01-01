<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\Contest;
use App\Utils\Utils;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final class XmuContestRegistration
{
    public const LIVE_PROBLEMSET_SUBMIT_DENIED = '你已报名正在进行的比赛，比赛过程中不能在题库提交代码。';

    // v 是待检查的场次和队伍。预约后补录正式身份时，保留原记录，排期和榜单均不再计入虚拟参赛。
    // 历史个人赛按完整学号匹配同场名单，不依赖提交记录或源码。
    public const OFFICIAL_PARTICIPANT = '(
        EXISTS (SELECT 1 FROM xmu_contest_registration r WHERE r.cid = v.cid AND r.teamid = v.teamid)
        OR EXISTS (SELECT 1 FROM submission s
                     JOIN contest c ON c.cid = s.cid
                     LEFT JOIN xmu_upsolve u ON u.submitid = s.submitid
                    WHERE s.cid = v.cid AND s.teamid = v.teamid AND s.valid = 1 AND u.submitid IS NULL
                      AND s.submittime >= c.starttime AND s.submittime < c.endtime)
        OR EXISTS (SELECT 1 FROM xmu_history_player h
                     JOIN xmu_person p ON p.student_number = h.student_number
                     JOIN user u ON u.userid = p.userid AND u.enabled = 1
                    WHERE h.cid = v.cid AND u.teamid = v.teamid)
    )';

    public function __construct(private readonly Connection $db) {}

    public function isRegistered(int $cid, int $teamId, bool $lock = false): bool
    {
        return (bool)$this->db->fetchOne(
            'SELECT 1 FROM xmu_contest_registration WHERE cid = ? AND teamid = ?' . ($lock ? ' LOCK IN SHARE MODE' : ''),
            [$cid, $teamId]
        );
    }

    // 非公开比赛只认本场显式授权的队伍，同组或向所有队伍开放均不能替代授权。
    public function isTeamListed(int $cid, int $teamId, bool $lock = false): bool
    {
        return (bool)$this->db->fetchOne(
            'SELECT 1 FROM contestteam WHERE cid = ? AND teamid = ?' . ($lock ? ' LOCK IN SHARE MODE' : ''),
            [$cid, $teamId]
        );
    }

    /**
     * @param list<int> $cids
     * @return array<int, true>
     */
    public function registeredContestIds(int $teamId, array $cids): array
    {
        if (!$cids) {
            return [];
        }
        $rows = $this->db->fetchFirstColumn(
            'SELECT cid FROM xmu_contest_registration WHERE teamid = ? AND cid IN (?)',
            [$teamId, array_values(array_unique(array_map('intval', $cids)))],
            [1 => ArrayParameterType::INTEGER]
        );
        $set = [];
        foreach ($rows as $cid) {
            $set[(int)$cid] = true;
        }
        return $set;
    }

    /**
     * DOMjudge 的同组场次包含未邀请本队的非公开比赛。列表只补入明确邀请或已经报名的场次。
     * @param array<int, Contest> $active
     * @param array<int, true> $registered
     * @return array<int, Contest>
     */
    public function visibleContests(int $teamId, array $active, array $registered): array
    {
        $private = [];
        foreach ($active as $cid => $contest) {
            if (!$contest->getPublic() && !isset($registered[$cid])) {
                $private[] = $cid;
            }
        }
        if (!$private) {
            return $active;
        }
        $listed = $this->db->fetchFirstColumn(
            'SELECT cid FROM contestteam WHERE teamid = ? AND cid IN (?)',
            [$teamId, $private], [1 => ArrayParameterType::INTEGER]
        );
        foreach (array_diff($private, $listed) as $cid) {
            unset($active[$cid]);
        }
        return $active;
    }

    public const CONFLICT = '你或队员已有时间重叠的比赛或虚拟参赛。';
    public const CHANGED = '参赛状态已改变，请返回比赛列表确认当前场次。';

    /**
     * 报名与预约先锁参赛队伍，再按相同顺序锁定个人账号。队伍不同但有共同队员的请求也会串行。
     * 获取行锁后才读取其他队伍的赛程，避免使用锁等待前的快照。
     *
     * @param list<int> $joining
     * @return list<array{mode:string,cid:int,teamid:int,starttime:float,endtime:float}>
     */
    public function schedule(int $teamId, bool $lock = false, array $joining = []): array
    {
        return $this->readSchedule($teamId, $lock, $joining, false);
    }

    /** 报名和 VP 预约都在各自的事务内先锁比赛，再进入这里。 */
    public function bookingSchedule(int $teamId): array
    {
        return $this->readSchedule($teamId, true, [], false, $this->db->getTransactionNestingLevel() === 1);
    }

    private function readSchedule(int $teamId, bool $lock, array $joining, bool $rescheduling, bool $fresh = false): array
    {
        if ($lock) {
            if (!$this->db->isTransactionActive()) {
                throw new \LogicException('参赛检查必须在事务内执行。');
            }
            $enabled = $this->db->fetchOne('SELECT enabled FROM team WHERE teamid = ? FOR UPDATE', [$teamId]);
            if (!$enabled && !$rescheduling) {
                throw new \DomainException('参赛账号已停用。');
            }
        }
        // 队伍行已锁定，名单只需共享读，避免不同队伍在反查共同成员时互等。
        $read = $lock ? ' LOCK IN SHARE MODE' : '';
        $suffix = $lock ? ' FOR UPDATE' : '';
        $members = $joining ?: $this->db->fetchFirstColumn(
            'SELECT userid FROM xmu_roster WHERE teamid = ?' . $read, [$teamId]
        );
        // 分别按队伍索引和用户主键加锁，避免 OR 条件扫描并锁定无关账号。
        $users = $this->db->fetchAllKeyValue(
            'SELECT userid, teamid FROM `user` WHERE teamid = ? ORDER BY userid' . $suffix, [$teamId]
        );
        if ($members) {
            $users += $this->db->fetchAllKeyValue(
                'SELECT userid, teamid FROM `user` WHERE userid IN (?) ORDER BY userid' . $suffix,
                [$members], [ArrayParameterType::INTEGER]
            );
        }
        // 新事务到此才第一次普通读取，避免给空的赛程范围加间隙锁。
        // 外层事务和改期流程可能已有旧快照，等到成员锁后仍使用当前读。
        if ($fresh) {
            $read = '';
        }
        $others = $users ? $this->db->fetchFirstColumn(
            'SELECT teamid FROM xmu_roster WHERE userid IN (?)' . $read, [array_keys($users)], [ArrayParameterType::INTEGER]
        ) : [];
        $teams = array_values(array_unique(array_filter([$teamId, ...array_values($users), ...$others])));
        $official = self::OFFICIAL_PARTICIPANT;
        $rows = $this->db->fetchAllAssociative(
            "(SELECT 'contest' AS mode, r.cid, r.teamid, GREATEST(c.activatetime, c.starttime) AS starttime,
                    LEAST(c.endtime, COALESCE(c.deactivatetime, c.endtime)) AS endtime
               FROM xmu_contest_registration r JOIN contest c USING (cid)
              WHERE r.teamid IN (?) AND c.enabled = 1 AND c.starttime_enabled = 1$read)
              UNION ALL
            (SELECT 'vp', v.cid, v.teamid, v.starttime, v.endtime
               FROM xmu_virtual_participation v JOIN contest c USING (cid)
              WHERE v.teamid IN (?) AND c.enabled = 1 AND NOT $official$read)",
            [$teams, $teams], [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER]
        );
        return array_map(static fn(array $r) => [
            'mode' => $r['mode'], 'cid' => (int)$r['cid'], 'teamid' => (int)$r['teamid'],
            'starttime' => (float)$r['starttime'], 'endtime' => (float)$r['endtime'],
        ], $rows);
    }

    /** 在修改时间的事务内，复查所有受影响的报名和重新启用的虚拟参赛。 */
    public function checkRescheduled(int $cid, bool $reactivated): void
    {
        $now = Utils::now();
        $teams = $this->db->fetchFirstColumn(
            'SELECT r.teamid FROM xmu_contest_registration r JOIN contest c USING (cid)
              WHERE r.cid = ? AND c.enabled = 1 AND c.starttime_enabled = 1 AND c.endtime > ?
              LOCK IN SHARE MODE', [$cid, $now]
        );
        if ($reactivated) {
            $teams = array_merge($teams, $this->db->fetchFirstColumn(
                'SELECT teamid FROM xmu_virtual_participation WHERE cid = ? AND endtime > ? LOCK IN SHARE MODE',
                [$cid, $now]
            ));
        }
        sort($teams, SORT_NUMERIC);
        foreach (array_unique($teams) as $team) {
            $schedule = $this->readSchedule((int)$team, true, [], true);
            foreach ($schedule as $key => $slot) {
                if ($slot['teamid'] !== (int)$team || $slot['cid'] !== $cid || ($slot['mode'] === 'vp' && !$reactivated)) {
                    continue;
                }
                $other = $schedule;
                unset($other[$key]);
                if (self::overlaps($other, max($now, $slot['starttime']), $slot['endtime'])) {
                    throw new \DomainException('调整后的时间与已报名选手或队员的其他比赛或虚拟参赛重叠，请选择其他时段。');
                }
            }
        }
    }

    public static function overlaps(array $schedule, float $start, float $end): bool
    {
        foreach ($schedule as $slot) {
            if (max($start, $slot['starttime']) < min($end, $slot['endtime'])) {
                return true;
            }
        }
        return false;
    }

    /** 邀请接受和管理员换人均只校验新加入的成员。 */
    public function checkJoining(int $teamId, array $joining): void
    {
        if (!$joining) {
            return;
        }
        $schedule = $this->schedule($teamId, true, $joining);
        $other = array_filter($schedule, static fn($s) => $s['teamid'] !== $teamId);
        $now = Utils::now();
        foreach ($schedule as $slot) {
            if ($slot['teamid'] === $teamId && self::overlaps($other, max($slot['starttime'], $now), $slot['endtime'])) {
                throw new \DomainException(self::CONFLICT);
            }
        }
    }

    /** 只在实际移除成员时调用。未来预约和其他队伍的参赛不影响当前队伍调整名单。 */
    public function checkLeaving(int $teamId): void
    {
        $schedule = $this->readSchedule($teamId, true, [], true);
        $now = Utils::now();
        foreach ($schedule as $slot) {
            if ($slot['teamid'] === $teamId && $slot['starttime'] <= $now && $now < $slot['endtime']) {
                throw new \DomainException('比赛或虚拟参赛进行中，暂不能退队或移除队员。');
            }
        }
    }

    public function running(int $teamId, ?float $now = null): array
    {
        $now ??= Utils::now();
        return array_values(array_filter($this->schedule($teamId),
            static fn($s) => $s['starttime'] <= $now && $now < $s['endtime']));
    }

    public function isCurrent(int $teamId, string $mode, int $cid, float $now): bool
    {
        $active = $this->running($teamId, $now);
        return count($active) === 1 && $active[0]['teamid'] === $teamId
            && $active[0]['mode'] === $mode && $active[0]['cid'] === $cid;
    }

    public function register(int $cid, int $teamId): void
    {
        $this->db->transactional(function () use ($cid, $teamId): void {
            // 与后台改期及预约保持相同顺序，先锁比赛再锁队伍。
            $c = $this->db->fetchAssociative(
                'SELECT activatetime, deactivatetime, public, starttime, endtime, starttime_enabled
                   FROM contest WHERE cid = ? AND enabled = 1 LOCK IN SHARE MODE',
                [$cid]
            );
            if (!$c || (!$c['public'] && !$this->isTeamListed($cid, $teamId, true))) {
                throw new \DomainException(self::CHANGED);
            }
            $schedule = $this->bookingSchedule($teamId);
            $registered = $this->isRegistered($cid, $teamId, $this->db->getTransactionNestingLevel() > 1);
            // 等待队伍或报名记录的锁期间，入场窗口可能已经关闭。
            $now = Utils::now();
            if ($c['activatetime'] === null || $c['activatetime'] > $now
                || ($c['deactivatetime'] !== null && $c['deactivatetime'] <= $now)
                || ($c['starttime_enabled'] && $now >= $c['endtime'])) {
                throw new \DomainException(self::CHANGED);
            }
            if ($registered) {
                return;
            }
            if ($c['starttime_enabled'] && self::overlaps($schedule, max($now, (float)$c['starttime']), (float)$c['endtime'])) {
                throw new \DomainException(self::CONFLICT);
            }
            $this->db->insert('xmu_contest_registration', ['cid' => $cid, 'teamid' => $teamId]);
        });
    }

    /**
     * 返回当前队伍已报名且正在进行中的比赛 ID 列表。
     *
     * @return list<int>
     */
    public function registeredLiveContestIds(int $teamId, ?float $now = null): array
    {
        $now ??= Utils::now();
        return array_map('intval', $this->db->fetchFirstColumn(
            'SELECT r.cid
               FROM xmu_contest_registration r
               JOIN contest c ON c.cid = r.cid
              WHERE r.teamid = ?
                AND c.enabled = 1 AND c.starttime_enabled = 1
                AND c.activatetime <= ? AND c.starttime <= ? AND c.endtime > ?
                AND (c.deactivatetime IS NULL OR c.deactivatetime > ?)',
            [$teamId, $now, $now, $now, $now]
        ));
    }

    /** 当前队伍是否已报名任意一场正在进行的比赛。 */
    public function hasRegisteredLiveContest(int $teamId, ?float $now = null): bool
    {
        return $this->registeredLiveContestIds($teamId, $now) !== [];
    }

    /** 原生缓存按截止时间筛选，改期前的提交可能已不属于正式赛。 */
    public function needsScoreboardReplay(Contest $contest): bool
    {
        return (bool)$this->db->fetchOne(
            'SELECT 1 FROM submission s LEFT JOIN xmu_upsolve u USING(submitid)
              WHERE s.cid = ? AND s.valid = 1 AND s.submittime < ?
                AND (s.submittime < ? OR u.submitid IS NOT NULL) LIMIT 1',
            [$contest->getCid(), $contest->getEndtime(), $contest->getStarttime()]
        );
    }

    /**
     * 返回应展示在某场比赛榜单上的队伍 ID 集合：仅含已报名该比赛的队伍，
     * 同时兼容在引入报名表前已有赛内正式提交的历史赛记录。
     *
     * @return array<int, true>
     */
    public function scoreboardTeamIds(int $cid): array
    {
        $rows = $this->db->fetchFirstColumn(
            'SELECT r.teamid FROM xmu_contest_registration r WHERE r.cid = ?
             UNION
             SELECT DISTINCT s.teamid
               FROM submission s
               JOIN contest c ON c.cid = s.cid
               LEFT JOIN xmu_upsolve u ON u.submitid = s.submitid
              WHERE s.cid = ? AND s.valid = 1 AND u.submitid IS NULL
                AND s.submittime >= c.starttime AND s.submittime < c.endtime',
            [$cid, $cid]
        );
        $set = [];
        foreach ($rows as $teamId) {
            $set[(int)$teamId] = true;
        }
        return $set;
    }
}
