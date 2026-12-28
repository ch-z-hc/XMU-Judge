<?php declare(strict_types=1);

use App\Service\{XmuSeasonResults, XmuSeasonSummary};

require_once __DIR__ . '/../extension/src/Service/XmuSeasonResults.php';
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

$star = ['anchor' => 'star', 'award' => '打星', 'rank' => null, 'projectedRank' => 5, 'members' => ['曾用名', '丙']] + $official;
$another = ['anchor' => 'another', 'members' => ['曾用名'], 'award' => '银牌'] + $official;
$absent = ['anchor' => 'absent', 'status' => '缺席'] + $star;
$pending = ['anchor' => 'pending', 'status' => '待定'] + $another;
$seasons[2025][] = ['key' => 'icpcE', 'teams' => [$another, $star, $absent, $pending]] + $event;
$seasons[2024][] = ['year' => 2024, 'key' => 'icpcF', 'teams' => [['anchor' => 'previous'] + $official]] + $event;
$entries = XmuSeasonSummary::profileEntries($seasons, fullHistory: true);
if (array_keys($entries) !== ['another', 'star', 'ranked', 'medal', 'previous']
    || !isset($entries['star']['repeated']['曾用名']) || isset(XmuSeasonSummary::profileEntries($seasons)['star'])) {
    throw new RuntimeException('独立详情保留打星和同站重名标记，排除缺席和待定。');
}
$profiles = [
    'star' => ['曾用名' => 10, '丙' => 20], 'another' => ['曾用名' => 30],
    'ranked' => ['甲' => 10], 'medal' => ['甲' => 30], 'previous' => ['甲' => 10],
];
$history = XmuSeasonSummary::personHistory($seasons, $profiles, 10);
if (array_column($history['events'], 'key') !== ['icpcE', 'ccpcB', 'icpcF']
    || array_keys($history['profiles']) !== ['star', 'ranked', 'previous'] || $history['profiles']['star']['丙'] !== 20
    || $history['sites'] !== 3 || $history['teamCount'] !== 3 || !$history['showMembers']
    || $history['awards'] !== ['打星' => 1, '未获奖' => 2] || $history['events'][0]['teams'][0] !== $star
    || $history['events'][1]['teams'][0]['schoolRankSpan'] !== 1) {
    throw new RuntimeException('个人详情须按账号保留异名归属与队友，仅汇总本人的参赛队次。');
}
$other = XmuSeasonSummary::personHistory($seasons, $profiles, 30);
$none = XmuSeasonSummary::personHistory($seasons, $profiles, 999);
if ($other['awards'] !== ['银牌' => 1, '铜牌' => 1] || $none['events'] || $none['profiles']
    || $none['showMembers'] || $none['teamCount'] || $none['sites'] || $none['awards']) {
    throw new RuntimeException('同名选手的奖牌不能混计，未关联选手应无记录。');
}
$table = XmuSeasonSummary::table([['teams' => [$another, $official, $star, $official]] + $event]);
if (array_column($table['events'][0]['teams'], 'schoolRankSpan') !== [2, 1]) {
    throw new RuntimeException('校排只能合并相邻正式队，打星队独立显示预计名次。');
}
$upcomingTeam = ['anchor' => 'upcoming-a', 'name' => '待赛队', 'members' => ['甲'], 'solved' => null, 'penalty' => null, 'rank' => null, 'award' => null, 'status' => '待定'];
$upcoming = ['year' => 2026, 'key' => 'icpc2026ecfinal', 'site' => 'EC Final', 'schoolRank' => null, 'lines' => null, 'teams' => [$upcomingTeam, ['anchor' => 'upcoming-b', 'name' => '待赛二队'] + $upcomingTeam]];
$upcomingTable = XmuSeasonSummary::table([$upcoming]);
if ($upcomingTable['sites'] !== 1 || $upcomingTable['teamCount'] !== 2 || $upcomingTable['awards'] !== []
    || array_column($upcomingTable['events'][0]['teams'], 'schoolRankSpan') !== [2]
    || XmuSeasonSummary::profileEntries([2026 => [$upcoming]], fullHistory: true) !== []) {
    throw new RuntimeException('待赛赛站应合并校排、不计入奖牌，且不进入个人历史成绩。');
}
$archive = XmuSeasonResults::all();
$season = XmuSeasonSummary::totals($archive[2025]);
$details = XmuSeasonSummary::table($archive[2025]);
$online = array_values(array_filter($details['events'], static fn($event) => $event['preliminary'] ?? false));
if ($season['sites'] !== 15 || $season['teamCount'] !== 59 || count($online) !== 3
    || $season['ladder'] !== ['国一' => 13, '国二' => 8, '国三' => 6]
    || $details['teamCount'] !== 59 || $details['events'][0]['key'] !== 'icpc2025preliminary-1'
    || $details['awards'] !== $season['awards'] || $season['awards']['金牌'] !== 3
    || $details['ladder'][0]['date'] !== '2026-04-18') {
    throw new RuntimeException('网络赛应计入赛站和队次，天梯赛个人奖不能混入奖牌。');
}
if (XmuSeasonSummary::totals($archive[2019])['ladder'] !== null
    || XmuSeasonSummary::totals($archive[2020])['ladder'] !== ['国二' => 9, '国三' => 12]) {
    throw new RuntimeException('缺少天梯赛记录与某个奖项无人获得应当区分。');
}
$winner = $details['ladder'][0]['winners']['国一'][0];
$preliminary = $online[0]['teams'][0];
$person = $winner['name'];
$anchor = $winner['anchor'];
$awards = XmuSeasonResults::awards($archive);
$modal = XmuSeasonSummary::profileEntries($archive);
$history = XmuSeasonSummary::profileEntries($archive, fullHistory: true);
if (!$awards[$anchor]['individual'] || $modal[$anchor]['award'] !== '国一' || $modal[$anchor]['team'] !== ''
    || isset($awards[$preliminary['anchor']]) || isset($modal[$preliminary['anchor']])
    || !array_key_exists($preliminary['anchor'], $history) || $history[$preliminary['anchor']]['award'] !== null) {
    throw new RuntimeException('天梯赛只显示个人奖，网络赛名次只进入参赛记录。');
}
$matches = XmuSeasonResults::matchAwards([$anchor => $awards[$anchor]], [8 => ['full_name' => $person]], []);
$recipient = XmuSeasonSummary::recipients([$anchor => $awards[$anchor]], $matches)[$person];
$record = XmuSeasonSummary::personHistory($archive, $matches['assigned'], 8);
if ($recipient['ladder'] !== 1 || $recipient['linked'] !== 1 || array_sum($recipient['awards']) !== 0
    || $record['teamCount'] !== 0 || $record['sites'] !== 0 || $record['awards'] || $record['ladder']
    || !$record['hasIndividualRows'] || $record['events'][0]['teams'] !== [$winner]) {
    throw new RuntimeException('个人奖应能独立关联账号，同奖项的其他选手不能出现在该账号的成绩里。');
}
$byName = XmuSeasonResults::byName($archive, $person);
$mixed = XmuSeasonSummary::table($byName, history: true);
$teamOnly = XmuSeasonSummary::totals($byName);
if (!$mixed['hasIndividualRows'] || $mixed['ladder'] || !$mixed['sites']
    || array_column($mixed['events'], 'key') !== array_column($byName, 'key')
    || $mixed['sites'] !== $teamOnly['sites'] || $mixed['teamCount'] !== $teamOnly['teamCount']
    || $mixed['awards'] !== $teamOnly['awards']) {
    throw new RuntimeException('个人页应按原顺序混排天梯赛与队伍成绩，个人奖不计入队伍统计。');
}
$season2021 = XmuSeasonSummary::table(array_filter($archive[2021],
    static fn($event) => $event['preliminary'] ?? false));
if (array_column($season2021['events'], 'schoolRank') !== [8, 72] || $season2021['teamCount'] !== 5
    || $season2021['showMembers']) {
    throw new RuntimeException('2021 年 ICPC 两场网络赛按原榜记录校排，不跨场补队员。');
}
echo "赛站、网络赛和天梯赛个人奖检查通过。\n";
