<?php declare(strict_types=1);

namespace App\Service;

final class XmuRating
{
    public const WINDOW = 8;
    public const BEST = 6;
    public const MIN_SOLVERS = 4;

    private const ABSENT = [
        'score' => 0.0, 'solvePoints' => 0.0, 'rankPoints' => 0.0, 'selected' => false,
        'solved' => 0, 'rank' => 0, 'avgRank' => 0.0, 'penalty' => 0, 'participated' => false,
    ];

    /**
     * 结算后再补入未上榜的个人账号，不参与计分、名次和分场明细。
     *
     * @param list<array> $ratings
     * @param array<int, array> $players 以 teamid 为键，按选手昵称和编号排序。
     * @return list<array>
     */
    public static function withPlayers(array $ratings, array $players): array
    {
        $rows = array_column($ratings, null, 'id');
        foreach ($players as $id => $player) {
            $rows[$id] ??= ['id' => $id, 'name' => $player['name'], 'rank' => null, 'rating' => null];
            $rows[$id]['person'] = $player;
        }
        return array_values($rows);
    }

    /**
     * 同一年度、同一组别的正式成绩，按开赛时间从新到旧传入。
     * 场内保留原生 ICPC 名次，仅为积分计算剔除无效名次并取并列名次的平均值。
     *
     * @param list<array{cid:int,problems:int,rows:list<array{id:int,name:string,rank:int,
     *     solved:int,penalty:int,participated?:bool}>}> $contests
     * @return array{ratings:list<array>,stages:list<array>,divisor:int}
     */
    public static function calculate(array $contests): array
    {
        $teams = [];
        $stages = [];
        foreach ($contests as $contest) {
            if ($contest['problems'] <= 0) {
                continue;
            }
            $rows = $contest['rows'];
            $solvers = array_filter($rows, static fn(array $row): bool => $row['solved'] > 0);
            $n = count($solvers);
            if ($n < self::MIN_SOLVERS) {
                continue;
            }

            $counts = array_count_values(array_column($solvers, 'rank'));
            ksort($counts, SORT_NUMERIC);
            $ahead = 0;
            $averageRanks = [];
            foreach ($counts as $rank => $size) {
                $averageRanks[$rank] = $ahead + ($size + 1) / 2.0;
                $ahead += $size;
            }
            $maxSolved = max(array_column($solvers, 'solved'));
            $benchmark = max($maxSolved, $contest['problems'] / 3);
            unset($contest['rows']);
            $contest['n'] = $n;
            $contest['maxSolved'] = $maxSolved;
            $stages[] = $contest;

            foreach ($rows as $row) {
                $id = $row['id'];
                $teams[$id] ??= ['id' => $id, 'name' => $row['name'], 'scores' => []];
                $solved = $row['solved'];
                $rank = $solved > 0 ? $row['rank'] : 0;
                $avgRank = $solved > 0 ? $averageRanks[$rank] : 0.0;
                $solvePoints = 80.0 * $solved / $benchmark;
                $rankPoints = $solved > 0 ? 20.0 * ($n - $avgRank) / ($n - 1) : 0.0;
                $teams[$id]['scores'][$contest['cid']] = [
                    'score' => $solvePoints + $rankPoints, 'solvePoints' => $solvePoints,
                    'rankPoints' => $rankPoints, 'selected' => false, 'solved' => $solved,
                    'rank' => $rank, 'avgRank' => $avgRank, 'penalty' => $row['penalty'],
                    'participated' => $solved > 0 || ($row['participated'] ?? true),
                ];
            }
            if (count($stages) === self::WINDOW) {
                break;
            }
        }

        $divisor = min(self::BEST, count($stages));
        $blank = array_fill_keys(array_column($stages, 'cid'), self::ABSENT);
        $ratings = [];
        foreach ($teams as $team) {
            $team['scores'] = array_replace($blank, $team['scores']);
            $scores = [];
            foreach ($team['scores'] as $cid => $detail) {
                if ($detail['participated']) {
                    $scores[$cid] = $detail['score'];
                }
            }
            // 同分优先选较新的场次。缺席只补零，所有人除以同一个场次数。
            arsort($scores, SORT_NUMERIC);
            $team['played'] = count($scores);
            $team['best'] = $scores ? reset($scores) : 0.0;
            $team['rating'] = 0.0;
            foreach (array_slice($scores, 0, $divisor, true) as $cid => $score) {
                $team['scores'][$cid]['selected'] = true;
                $team['rating'] += $score;
            }
            $team['rating'] /= $divisor;
            $ratings[] = $team;
        }

        usort($ratings, static fn(array $a, array $b): int => $b['rating'] <=> $a['rating']);
        foreach ($ratings as $i => $entry) {
            // 只在判定并列时容忍浮点计算误差，按每组的最高分比较以免误差逐行累积。
            if ($i === 0 || $top - $entry['rating'] > 1e-10) {
                $rank = $i + 1;
                $top = $entry['rating'];
            }
            $ratings[$i]['rank'] = $rank;
        }
        return ['ratings' => $ratings, 'stages' => $stages, 'divisor' => $divisor];
    }
}
