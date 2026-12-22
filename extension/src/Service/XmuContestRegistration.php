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

    public function register(int $cid, int $teamId): void
    {
        $this->db->executeStatement(
            'INSERT IGNORE INTO xmu_contest_registration (cid, teamid) VALUES (?, ?)',
            [$cid, $teamId]
        );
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
