<?php declare(strict_types=1);

use App\Service\XmuSeasonSummary;

require_once __DIR__ . '/../extension/src/Service/XmuSeasonSummary.php';

$medals = [
    'a' => ['members' => ['乙', '甲', '甲'], 'award' => '金牌'],
    'b' => ['members' => ['甲', '丙'], 'award' => '银牌'],
    'c' => ['members' => ['乙'], 'award' => '铜牌'],
];
$rows = XmuSeasonSummary::recipients($medals, [
    'assigned' => ['a' => ['甲' => 1, '乙' => 2], 'c' => ['乙' => 2]],
    'pending' => ['甲' => ['b' => true]],
]);

if (array_key_first($rows) !== '甲' || count($rows) !== 3 || $rows['甲']['pending'] !== 1) {
    throw new RuntimeException('按参赛姓名汇总，待确认的排在前面。');
}
if ($rows['甲']['awards'] !== ['金牌' => 1, '银牌' => 1, '铜牌' => 0] || $rows['甲']['total'] !== 2) {
    throw new RuntimeException('同队同名只列一条，奖牌总数应与逐站明细一致。');
}
if ($rows['甲']['linked'] !== 1 || $rows['乙']['linked'] !== 2 || $rows['丙']['linked'] !== 0) {
    throw new RuntimeException('已关联项数应按每条获奖记录的匹配结果计算。');
}
if (XmuSeasonSummary::recipients([], ['assigned' => [], 'pending' => []]) !== []) {
    throw new RuntimeException('没有获奖记录时名单应为空。');
}

$official = ['members' => ['甲'], 'award' => '未获奖', 'rank' => 100, 'solved' => 0, 'penalty' => 0, 'name' => '示例队'];
$event = ['year' => 2025, 'site' => '甲站', 'lines' => [10, 30, 60]];
$seasons = [2025 => [
    ['key' => 'icpcA', 'teams' => [['anchor' => 'medal', 'award' => '铜牌', 'rank' => 52] + $official]] + $event,
    ['key' => 'ccpcB', 'teams' => [['anchor' => 'ranked'] + $official]] + $event,
]];
$records = XmuSeasonSummary::profileEntries($seasons);
if (array_keys($records) !== ['ranked', 'medal'] || $records['ranked']['award'] !== '未获奖'
    || $records['ranked']['site'] !== 'CCPC 甲站' || $records['ranked']['team'] !== '示例队') {
    throw new RuntimeException('个人赛季明细应按站次倒序，保留正式排名的零题队伍。');
}
$excluded = [
    ['award' => '打星'], ['award' => null], ['award' => '待定'], ['members' => []],
    ['rank' => null], ['rank' => 0], ['participated' => false], ['status' => '缺席'],
];
$teams = array_map(static fn(array $case): array => $case + ['anchor' => 'invalid'] + $official, $excluded);
if (XmuSeasonSummary::profileEntries([2025 => [
    ['key' => 'icpcC', 'teams' => $teams] + $event,
    ['key' => 'ccpcD', 'teams' => [['anchor' => 'no-lines'] + $official], 'lines' => null] + $event,
]]) !== []) {
    throw new RuntimeException('缺席、未公布成绩和无正式名次的记录不能显示为未获奖。');
}
echo "获奖名单汇总检查通过。\n";
