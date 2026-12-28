<?php declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\{ArrayParameterType, Connection};

final class XmuSeasonResults
{
    // 公开链接和后台候选账号使用相同条件，排除共用账号与兼任其他角色的选手。
    private const PLAYERS = "FROM `user` u
        JOIN team t ON t.teamid = u.teamid AND t.enabled = 1 AND u.enabled = 1
        JOIN team_category c ON c.categoryid = t.categoryid AND c.visible = 1 AND c.externalid = 'xmu-solo'
        JOIN userrole ur ON ur.userid = u.userid
        JOIN `role` r ON r.roleid = ur.roleid AND r.`role` = 'team'
        JOIN xmu_person p ON p.userid = u.userid
            AND NOT EXISTS (SELECT 1 FROM `user` u2 WHERE u2.teamid = t.teamid AND u2.userid <> u.userid AND u2.enabled = 1)
            AND NOT EXISTS (SELECT 1 FROM userrole ur2 WHERE ur2.userid = u.userid AND ur2.roleid <> ur.roleid)";

    public function __construct(private readonly Connection $db) {}

    /** 同一站的队名唯一。重排队伍或修正名次时，成绩链接保持不变。 */
    public static function anchor(string $event, string $team): string
    {
        return $event . '-' . substr(hash('sha256', $team), 0, 16);
    }

    public static function all(): array
    {
        $seasons = json_decode(file_get_contents(__DIR__ . '/../../resources/seasons.json'), true, flags: JSON_THROW_ON_ERROR);
        $seasons = array_filter($seasons, static fn(int $year): bool => $year >= 2019, ARRAY_FILTER_USE_KEY);
        krsort($seasons);
        foreach ($seasons as $year => $events) {
            foreach ($events as $i => $event) {
                $event['year'] = $year;
                if (isset($event['individualAwards'])) {
                    // 每人独立关联账号，沿用参赛署名作为稳定的行标识，不把同奖项的人当成队友。
                    $event['individual'] = true;
                    $event['teams'] = [];
                    foreach ($event['individualAwards'] as $award => $names) {
                        foreach ($names as $name) {
                            $event['teams'][] = ['name' => $name, 'members' => [$name], 'award' => $award];
                        }
                    }
                    unset($event['individualAwards']);
                }
                foreach ($event['teams'] as $j => $team) {
                    $event['teams'][$j]['anchor'] = self::anchor($event['key'], $team['name']);
                }
                $seasons[$year][$i] = $event;
            }
        }
        return $seasons;
    }

    /** 按公开署名查询，不依赖个人账号。 */
    public static function byName(array $seasons, string $member): array
    {
        $matches = [];
        foreach ($seasons as $events) {
            foreach (array_reverse($events) as $event) {
                $event['teams'] = array_values(array_filter($event['teams'],
                    static fn(array $team): bool => in_array($member, $team['members'], true)));
                if ($event['teams']) {
                    $matches[] = $event;
                }
            }
        }
        return $matches;
    }

    /** @return array<string, array> 按赛站和参赛者定位，奖项始终取自当前公开成绩。 */
    public static function awards(?array $seasons = null): array
    {
        $medals = [];
        foreach ($seasons ?? self::all() as $events) {
            foreach (array_reverse($events) as $event) {
                $counts = array_count_values(array_merge(...array_column($event['teams'], 'members')));
                $repeated = array_filter($counts, static fn(int $count): bool => $count > 1);
                foreach ($event['teams'] as $team) {
                    $individual = $event['individual'] ?? false;
                    if ($team['members'] && ($individual || in_array($team['award'], ['金牌', '银牌', '铜牌'], true))) {
                        $medals[$team['anchor']] = [
                            'year' => $event['year'], 'key' => $event['key'], 'date' => $event['date'],
                            'site' => $individual ? '天梯赛个人奖' : strtoupper(substr($event['key'], 0, 4)) . ' ' . $event['site'],
                            'individual' => $individual,
                            'team' => $team['name'], 'members' => $team['members'], 'award' => $team['award'],
                            'repeated' => $repeated,
                        ];
                    }
                }
            }
        }
        return $medals;
    }

    /** 保存时只锁定实际要关联的账号。 */
    public function players(?array $lockIds = null): array
    {
        $sql = 'SELECT u.userid, u.username, p.full_name ' . self::PLAYERS;
        if ($lockIds === null) {
            return $this->db->fetchAllAssociativeIndexed($sql . ' ORDER BY p.full_name, u.username');
        }
        return $lockIds ? $this->db->fetchAllAssociativeIndexed(
            $sql . ' WHERE u.userid IN (?) ORDER BY u.userid FOR UPDATE', [$lockIds], [ArrayParameterType::INTEGER]
        ) : [];
    }

    public function decisions(): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT event_key, team_name, member_name, userid FROM xmu_season_award'
        );
    }

    /**
     * 先保留人工决定，再对其余席位逐字匹配。自动结果只在读取时计算，避免后来出现同名时先注册者占用奖项。
     * @return array{assigned: array<string, array<string, int>>, pending: array<string, array<string, bool>>}
     */
    public static function matchAwards(array $medals, array $players, array $decisions): array
    {
        $byName = $manual = $reserved = $assigned = $pending = [];
        foreach ($players as $id => $player) {
            $byName[$player['full_name']][] = $id;
        }
        foreach ($decisions as $row) {
            $anchor = self::anchor($row['event_key'], $row['team_name']);
            $id = (int)$row['userid'];
            $manual[$anchor][$row['member_name']] = $id;
            if ($id) {
                $reserved[$row['event_key']][$id] = true;
            }
        }
        foreach ($medals as $anchor => $medal) {
            foreach ($medal['members'] as $name) {
                if (isset($manual[$anchor][$name])) {
                    // 明确排除和已停用的人工关联都不能落到另一个同名账号上。
                    $id = $manual[$anchor][$name];
                    if (isset($players[$id])) {
                        $assigned[$anchor][$name] = $id;
                    }
                    continue;
                }
                $ids = $byName[$name] ?? [];
                if (!$ids) {
                    continue;
                }
                if (count($ids) > 1 || isset($medal['repeated'][$name]) || isset($reserved[$medal['key']][$ids[0]])) {
                    $pending[$name][$anchor] = true;
                } else {
                    $assigned[$anchor][$name] = $ids[0];
                }
            }
        }
        return ['assigned' => $assigned, 'pending' => $pending];
    }

    /** @return array<string, array<string, int>> 行标识 → 参赛署名 → 公开个人页 */
    public function awardProfiles(?array $medals = null): array
    {
        $medals ??= self::awards();
        if (!$medals) {
            return [];
        }
        $decisions = $this->decisions();
        // 个人页也要检查其他同名账号，不能先按当前账号过滤。
        $names = array_unique(array_merge(...array_column($medals, 'members')));
        $players = $this->db->fetchAllAssociativeIndexed(
            'SELECT u.userid, t.teamid, p.full_name ' . self::PLAYERS . '
             WHERE p.full_name IN (?) OR u.userid IN (?)',
            [array_values($names), array_column($decisions, 'userid')],
            [ArrayParameterType::STRING, ArrayParameterType::INTEGER]
        );
        $profiles = [];
        foreach (self::matchAwards($medals, $players, $decisions)['assigned'] as $anchor => $assigned) {
            foreach ($assigned as $name => $id) {
                $profiles[$anchor][$name] = (int)$players[$id]['teamid'];
            }
        }
        return $profiles;
    }

    public function seasonAwards(int $teamId): array
    {
        $medals = self::awards();
        $awards = [];
        foreach ($this->awardProfiles($medals) as $anchor => $profiles) {
            if (in_array($teamId, $profiles, true)) {
                $awards[$anchor] = $medals[$anchor];
            }
        }
        return $awards;
    }
}
