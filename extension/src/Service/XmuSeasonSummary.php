<?php declare(strict_types=1);

namespace App\Service;

final class XmuSeasonSummary
{
    /** 赛站、网络赛和天梯赛分别统计，网络赛不占奖牌赛站，个人奖不计队次。 */
    private static function groups(array $events): array
    {
        $sites = $online = $ladder = [];
        foreach ($events as $event) {
            if ($event['individual'] ?? false) {
                $ladder[] = $event;
            } elseif ($event['preliminary'] ?? false) {
                $online[] = $event;
            } else {
                $sites[] = $event;
            }
        }
        return [$sites, $online, $ladder];
    }

    private static function teamTotals(array $events): array
    {
        $teams = array_merge(...array_column($events, 'teams'));
        return [
            'sites' => count($events),
            'teamCount' => count($teams),
            'awards' => array_count_values(array_filter(array_column($teams, 'award'))),
            'showMembers' => (bool)array_filter(array_column($teams, 'members')),
        ];
    }

    public static function totals(array $events): array
    {
        [$sites, $online, $ladder] = self::groups($events);
        $winners = array_merge(...array_column($ladder, 'teams'));
        return [
            ...self::teamTotals($sites),
            'online' => count($online),
            'ladder' => $ladder ? array_count_values(array_column($winners, 'award')) : null,
        ];
    }

    private static function teamTable(array $events): array
    {
        // 只合并相邻正式队的校排。打星队各占一格，赛站和奖牌线仍由全站共用。
        foreach ($events as $i => $event) {
            $first = null;
            foreach ($event['teams'] as $j => $team) {
                // 部分网络赛名单以同一署名填满多个席位，页面只列一次。
                if ($event['preliminary'] ?? false) {
                    $events[$i]['teams'][$j]['members'] = array_unique($team['members']);
                }
                if ($team['award'] === '打星') {
                    $first = null;
                    continue;
                }
                $first ??= $j;
                $events[$i]['teams'][$first]['schoolRankSpan'] = $j - $first + 1;
            }
        }
        return ['events' => $events, ...self::teamTotals($events)];
    }

    public static function table(array $events): array
    {
        [$sites, $online, $ladder] = self::groups($events);
        foreach ($ladder as $i => $event) {
            foreach ($event['teams'] as $winner) {
                $ladder[$i]['winners'][$winner['award']][] = $winner;
            }
        }
        return [
            ...self::teamTable($sites),
            'online' => self::teamTable($online),
            'ladder' => $ladder,
        ];
    }

    /** 按账号归属而非姓名筛选，保留原站次、队友和奖牌线。 */
    public static function personHistory(array $seasons, array $profiles, int $teamId): array
    {
        $events = $linked = [];
        foreach ($seasons as $season) {
            foreach (array_reverse($season) as $event) {
                $teams = [];
                foreach ($event['teams'] as $team) {
                    $anchor = $team['anchor'];
                    if (in_array($teamId, $profiles[$anchor] ?? [], true)) {
                        $teams[] = $team;
                        $linked[$anchor] = $profiles[$anchor];
                    }
                }
                if ($teams) {
                    $event['teams'] = $teams;
                    $events[] = $event;
                }
            }
        }
        return ['profiles' => $linked, ...self::table($events)];
    }

    /** 资料弹窗仅展示正式赛站成绩和个人奖，历届参赛记录还包含网络赛和打星队伍。 */
    public static function profileEntries(array $seasons, bool $fullHistory = false): array
    {
        $entries = [];
        foreach ($seasons as $events) {
            foreach (array_reverse($events) as $event) {
                // 同站重名需沿用原有人工确认规则，包括出现在其他队伍的同名选手。
                $counts = array_count_values(array_merge(...array_column($event['teams'], 'members')));
                $repeated = array_filter($counts, static fn(int $count): bool => $count > 1);
                foreach ($event['teams'] as $team) {
                    $award = $team['award'] ?? null;
                    $rank = $team['rank'] ?? null;
                    $individual = $event['individual'] ?? false;
                    $official = is_int($rank) && $rank > 0 && (
                        in_array($award, ['金牌', '银牌', '铜牌'], true)
                        || ($award === '未获奖' && !empty($event['lines'][2]))
                        || ($fullHistory && ($event['preliminary'] ?? false))
                    );
                    if (empty($team['members']) || !($team['participated'] ?? true)
                        || in_array($team['status'] ?? null, ['缺席', '未参赛', '未参加', '待定', '未公布'], true)
                        || (!$individual && !$official && !($fullHistory && $award === '打星'))) {
                        continue;
                    }
                    $entries[$team['anchor']] = [
                        'year' => $event['year'], 'key' => $event['key'],
                        'site' => $individual ? '天梯赛个人奖' : strtoupper(substr($event['key'], 0, 4)) . ' ' . $event['site'],
                        'team' => $individual ? '' : $team['name'], 'members' => $team['members'], 'award' => $award,
                        'repeated' => $repeated,
                    ];
                }
            }
        }
        return $entries;
    }

    public static function recipients(array $medals, array $matches): array
    {
        $rows = [];
        foreach ($medals as $anchor => $medal) {
            foreach (array_unique($medal['members']) as $name) {
                $rows[$name] ??= [
                    'awards' => ['金牌' => 0, '银牌' => 0, '铜牌' => 0],
                    'ladder' => 0,
                    'total' => 0, 'linked' => 0, 'pending' => count($matches['pending'][$name] ?? []),
                ];
                ++$rows[$name]['total'];
                if ($medal['individual'] ?? false) {
                    ++$rows[$name]['ladder'];
                } else {
                    ++$rows[$name]['awards'][$medal['award']];
                }
                if (isset($matches['assigned'][$anchor][$name])) {
                    ++$rows[$name]['linked'];
                }
            }
        }
        ksort($rows);
        return array_intersect_key($rows, $matches['pending']) + array_diff_key($rows, $matches['pending']);
    }
}
