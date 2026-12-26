<?php declare(strict_types=1);

namespace App\Service;

use App\Utils\Utils;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final class XmuContestRegistration
{
    public const LIVE_PROBLEMSET_SUBMIT_DENIED = '你已报名正在进行的比赛，比赛过程中不能在题库提交代码。';

    public function __construct(private readonly Connection $db) {}

    public function isRegistered(int $cid, int $teamId): bool
    {
        return (bool)$this->db->fetchOne(
            'SELECT 1 FROM xmu_contest_registration WHERE cid = ? AND teamid = ?',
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

    private function readSchedule(int $teamId, bool $lock, array $joining, bool $rescheduling): array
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
        $suffix = $lock ? ' FOR UPDATE' : '';
        $members = $joining ?: $this->db->fetchFirstColumn(
            'SELECT userid FROM xmu_roster WHERE teamid = ?' . $suffix, [$teamId]
        );
        $users = $members
            ? $this->db->fetchAllKeyValue(
                'SELECT userid, teamid FROM `user` WHERE teamid = ? OR userid IN (?) ORDER BY userid' . $suffix,
                [$teamId, $members], [1 => ArrayParameterType::INTEGER]
            )
            : $this->db->fetchAllKeyValue(
                'SELECT userid, teamid FROM `user` WHERE teamid = ? ORDER BY userid' . $suffix,
                [$teamId]
            );
        // 改期时 ORM 可能在等待成员锁前已读过其他表，必须读取锁等待之后的最新赛程。
        $read = $rescheduling ? ' LOCK IN SHARE MODE' : '';
        $others = $users ? $this->db->fetchFirstColumn(
            'SELECT teamid FROM xmu_roster WHERE userid IN (?)' . $read, [array_keys($users)], [ArrayParameterType::INTEGER]
        ) : [];
        $teams = array_values(array_unique(array_filter([$teamId, ...array_values($users), ...$others])));
        $rows = $this->db->fetchAllAssociative(
            "(SELECT 'contest' AS mode, r.cid, r.teamid, GREATEST(c.activatetime, c.starttime) AS starttime,
                    LEAST(c.endtime, COALESCE(c.deactivatetime, c.endtime)) AS endtime
               FROM xmu_contest_registration r JOIN contest c USING (cid)
              WHERE r.teamid IN (?) AND c.enabled = 1 AND c.starttime_enabled = 1$read)
              UNION ALL
            (SELECT 'vp', v.cid, v.teamid, v.starttime, v.endtime
               FROM xmu_virtual_participation v JOIN contest c USING (cid)
              WHERE v.teamid IN (?) AND c.enabled = 1$read)",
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
                'SELECT starttime, endtime, starttime_enabled FROM contest WHERE cid = ? AND enabled = 1 LOCK IN SHARE MODE',
                [$cid]
            );
            $schedule = $this->schedule($teamId, true);
            if ($this->isRegistered($cid, $teamId)) {
                return;
            }
            $now = Utils::now();
            if (!$c || ($c['starttime_enabled'] && $now >= $c['endtime'])) {
                throw new \DomainException(self::CHANGED);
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
              WHERE s.cid = ? AND s.valid = 1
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
