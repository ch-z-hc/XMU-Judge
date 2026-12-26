<?php declare(strict_types=1);

namespace App\Service;

final class XmuSeasonSummary
{
    public static function totals(array $events): array
    {
        $teams = array_merge(...array_column($events, 'teams'));
        return [
            'sites' => count($events),
            'teamCount' => count($teams),
            'awards' => array_count_values(array_filter(array_column($teams, 'award'))),
            'showMembers' => (bool)array_filter(array_column($teams, 'members')),
        ];
    }

    /** 个人资料展示正式参赛成绩，后台奖项归属与奖牌数仍只计算金银铜。 */
    public static function profileEntries(array $seasons): array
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
                    $unawarded = $award === '未获奖' && is_int($rank) && $rank > 0
                        && !empty($event['lines'][2]) && ($team['participated'] ?? true)
                        && !in_array($team['status'] ?? null, ['缺席', '未参赛', '未参加'], true);
                    if (empty($team['members']) || (!$unawarded && !in_array($award, ['金牌', '银牌', '铜牌'], true))) {
                        continue;
                    }
                    $entries[$team['anchor']] = [
                        'year' => $event['year'], 'key' => $event['key'],
                        'site' => strtoupper(substr($event['key'], 0, 4)) . ' ' . $event['site'],
                        'team' => $team['name'], 'members' => $team['members'], 'award' => $award,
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
                    'total' => 0, 'linked' => 0, 'pending' => count($matches['pending'][$name] ?? []),
                ];
                ++$rows[$name]['total'];
                ++$rows[$name]['awards'][$medal['award']];
                if (isset($matches['assigned'][$anchor][$name])) {
                    ++$rows[$name]['linked'];
                }
            }
        }
        ksort($rows);
        return array_intersect_key($rows, $matches['pending']) + array_diff_key($rows, $matches['pending']);
    }
}
