<?php declare(strict_types=1);

use App\Service\XmuRating;

require_once __DIR__ . '/../extension/src/Service/XmuRating.php';

function row(int $id, int $rank, int $solved = 4, ?bool $participated = null): array
{
    $record = ['id' => $id, 'name' => "team-$id", 'rank' => $rank, 'solved' => $solved,
        'penalty' => $solved > 0 ? $rank * 10 : 0];
    if ($participated !== null) {
        $record['participated'] = $participated;
    }
    return $record;
}

function stage(int $cid, array $rows, int $problems = 12): array
{
    return ['cid' => $cid, 'name' => "训练赛 #$cid", 'date' => '12-12', 'problems' => $problems, 'rows' => $rows];
}

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function near(float $actual, float $expected): void
{
    check(is_finite($actual) && abs($actual - $expected) < 1e-12,
        sprintf('预期 %.16g，实际 %.16g', $expected, $actual));
}

$empty = ['ratings' => [], 'stages' => [], 'divisor' => 0];
$small = stage(90, [row(101, 1), row(102, 2), row(103, 3), row(104, 4, 0)]);
$noTasks = stage(91, [row(101, 1), row(102, 2), row(103, 3), row(104, 4)], 0);
check(XmuRating::calculate([]) === $empty, '空赛季');
check(XmuRating::calculate([$small, $noTasks, stage(92, []), stage(93, [row(1, 1, 0)])]) === $empty,
    '无题、全零或不足 4 人过题的场次应排除');

// 原始名次跳号，压缩后的有效顺序为 1、2、2、4，并列第二的平均名次为 2.5。
$gapped = stage(27, [row(5, 11, 0), row(3, 5, 2), row(4, 9, 1), row(2, 5, 2), row(1, 2, 3), row(6, 11, 0, false)], 10);
$result = XmuRating::calculate([$small, $gapped, $noTasks]);
$ratings = $result['ratings'];
$index = array_column($ratings, null, 'id');
check($result['divisor'] === 1 && array_is_list($ratings), '仅计有效赛事');
check($result['stages'] === [['cid' => 27, 'name' => '训练赛 #27', 'date' => '12-12', 'problems' => 10,
    'n' => 4, 'maxSolved' => 3]], '保留场次元数据，移除原始成绩');
check(array_column($ratings, 'rank') === [1, 2, 2, 4, 5, 5], '并列后应跳号');
near($index[1]['rating'], 92); // 80 × 3 / (10 / 3) + 20
near($index[4]['rating'], 24);
$detail = $index[2]['scores'][27];
check($detail['rank'] === 5 && $detail['solved'] === 2 && $detail['penalty'] === 50, '保留原生场内数据');
near($detail['avgRank'], 2.5);
near($detail['solvePoints'], 48);
near($detail['rankPoints'], 10);
near($detail['score'], 58);
check($index[5]['played'] === 1 && $index[6]['played'] === 0, '交题未通过和未参赛应分开统计');
foreach ([5, 6] as $id) {
    $zero = $index[$id]['scores'][27];
    check($zero['rank'] === 0 && $zero['avgRank'] === 0.0 && $zero['solvePoints'] === 0.0 &&
        $zero['rankPoints'] === 0.0 && $zero['score'] === 0.0, '零题不计名次分');
    check($index[$id]['best'] === 0.0 && $index[$id]['rating'] === 0.0, '零分账号仍应在榜');
}

$allTied = XmuRating::calculate([stage(3, [row(1, 1), row(2, 1), row(3, 1), row(4, 1)])]);
foreach ($allTied['ratings'] as $team) {
    check($team['rank'] === 1, '全体并列');
    near($team['rating'], 90);
    near($team['scores'][3]['rankPoints'], 10);
}

// 10 队与 30 人试算，最高解题数超过题数的三分之一，采用实际最高值。
foreach ([10, 30] as $n) {
    $rows = [];
    for ($i = 1; $i <= $n; ++$i) {
        $rows[] = row($i, $i, $i === 1 ? 8 : ($i === $n ? 1 : 5));
    }
    $result = XmuRating::calculate([stage(60, array_reverse($rows))]);
    check(count($result['ratings']) === $n && $result['stages'][0]['n'] === $n, '有效人数');
    near($result['ratings'][0]['rating'], 100);
    near($result['ratings'][$n - 1]['rating'], 10);
    $middle = $result['ratings'][$n / 2 - 1];
    near($middle['rating'], $n === 10 ? 50 + 100 / 9 : 50 + 300 / 29);
    near($middle['scores'][60]['solvePoints'], 50);
}

// 取最近 8 场中的最好 6 场。训练场和第 9 场出现的账号不能挤入窗口。
$season = [$small];
foreach ([4, 3, 2, 1, 3, 1, 4, 2, 1] as $i => $rank) {
    $rows = [row(1, $rank)];
    $rows[0]['name'] = $i ? 'older' : 'latest';
    $opponent = 2;
    foreach (range(1, 4) as $r) {
        if ($r !== $rank) {
            $rows[] = row($opponent++, $r);
        }
    }
    if ($i === 1) {
        $rows[] = row(20, 5, 1);
    }
    if ($i === 8) {
        $rows[] = row(200, 5);
    }
    $rows[] = row(10, 6, 0, true);
    $season[] = stage(45 - $i, $rows);
}
$window = XmuRating::calculate($season);
$index = array_column($window['ratings'], null, 'id');
check($window['divisor'] === 6 && array_column($window['stages'], 'cid') === range(45, 38), '最近 8 场的时间顺序');
check(!isset($index[101]) && !isset($index[200]), '窗口外人员');
check($index[1]['name'] === 'latest' && $index[1]['played'] === 8, '最新名称和出场次数');
near($index[1]['best'], 100);
near($index[1]['rating'], (90 + 2 * (80 + 40 / 3) + 2 * 100 + (80 + 20 / 3)) / 6);
check(array_keys(array_filter($index[1]['scores'], fn($s) => $s['selected'])) === [44, 43, 42, 41, 40, 38],
    '舍弃最低两场');
check(array_keys(array_filter($index[10]['scores'], fn($s) => $s['selected'])) === range(45, 40),
    '同分时先选最近的比赛');
check(array_keys($index[20]['scores']) === range(45, 38) && $index[20]['played'] === 1,
    '缺席也应补齐每场记录');
check(!$index[20]['scores'][45]['participated'] && !$index[20]['scores'][45]['selected'], '缺席不标记为参赛');
near($index[20]['scores'][45]['score'], 0);
near($index[20]['rating'], 20 / 6);
foreach (range(2, 8) as $numStages) {
    $partial = XmuRating::calculate(array_slice($season, 1, $numStages));
    check($partial['divisor'] === min(6, $numStages), '同组使用相同分母');
    near(array_column($partial['ratings'], 'rating', 'id')[20], 20 / min(6, $numStages));
}

// 第 1 和第 3 名的均值与两次第 2 名相等，二进制浮点误差不应打破并列。
$ties = XmuRating::calculate([
    stage(2, [row(1, 1), row(2, 2), row(3, 3), row(4, 4)]),
    stage(1, [row(3, 1), row(2, 2), row(1, 3), row(4, 4)]),
]);
check(array_column($ties['ratings'], 'rank') === [1, 1, 1, 4], '浮点并列应保留竞赛名次');
near($ties['ratings'][0]['rating'], 280 / 3);
// 无积分赛时照常显示已注册选手。同名选手只按参赛编号匹配。
$players = [
    9 => ['name' => '示例', 'full_name' => null],
    5 => ['name' => '示例', 'full_name' => '甲'],
    2 => ['name' => '示例', 'full_name' => '乙'],
];
$directory = XmuRating::withPlayers([], $players);
check(array_column($directory, 'id') === [9, 5, 2], '无积分赛时应保留名单顺序');
check($directory[0]['rank'] === null && $directory[0]['rating'] === null && !isset($directory[0]['scores']),
    '未计分者不能获得虚构成绩');
$merged = XmuRating::withPlayers($ratings, $players);
check(array_column($merged, 'id') === [...array_column($ratings, 'id'), 9], '参赛者不重复，未计分者排在最后');
foreach ($ratings as $i => $original) {
    $entry = $merged[$i];
    check(($entry['person'] ?? null) === ($players[$original['id']] ?? null), '按编号匹配公开资料');
    unset($entry['person']);
    check($entry === $original, '合并名单不得改变已有成绩、并列名次或零分记录');
}

echo "XMU 训练积分测试通过。\n";
