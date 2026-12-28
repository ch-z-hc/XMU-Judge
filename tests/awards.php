<?php declare(strict_types=1);

use App\Service\XmuSeasonResults;

require_once __DIR__ . '/../extension/src/Service/XmuSeasonResults.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function result(string $key, string $team, array $members, string $award = '金牌'): array
{
    return ['name' => $team, 'members' => $members, 'award' => $award,
        'anchor' => XmuSeasonResults::anchor($key, $team)];
}

$first = result('icpcA', 'A', ['甲', '乙']);
$second = result('ccpcB', 'B', ['甲']);
$a = $first['anchor'];
$b = $second['anchor'];
$medals = XmuSeasonResults::awards([2025 => [
    ['year' => 2025, 'key' => 'icpcA', 'site' => 'A', 'date' => '2025-10-01', 'teams' => [
        $first, result('icpcA', 'C', []), result('icpcA', 'D', ['丁'], '打星'),
    ]],
    ['year' => 2025, 'key' => 'ccpcB', 'site' => 'B', 'date' => '2025-11-01', 'teams' => [
        $second, result('ccpcB', 'E', ['戊'], '未获奖'),
    ]],
]]);
check(array_keys($medals) === [$b, $a], '仅收录有参赛名单的获奖队伍');
$one = [1 => ['full_name' => '甲'], 2 => ['full_name' => '乙某']];
$two = $one + [3 => ['full_name' => '甲']];
$match = XmuSeasonResults::matchAwards($medals, $one, []);
check($match['assigned'] === [$b => ['甲' => 1], $a => ['甲' => 1]] && !$match['pending'], '逐字匹配并跨站关联');
$match = XmuSeasonResults::matchAwards($medals, $two, []);
check(!$match['assigned'] && count($match['pending']['甲']) === 2, '同名账号出现后暂停自动关联');
$seat = ['event_key' => 'icpcA', 'team_name' => 'A', 'member_name' => '甲'];
$manual = [$seat + ['userid' => 3]];
$match = XmuSeasonResults::matchAwards($medals, $two, $manual);
check($match['assigned'] === [$a => ['甲' => 3]] && isset($match['pending']['甲'][$b]), '手动确认只影响一个席位');
$renamed = $one + [3 => ['full_name' => '丙']];
$match = XmuSeasonResults::matchAwards($medals, $renamed, $manual);
check($match['assigned'] === [$b => ['甲' => 1], $a => ['甲' => 3]], '已确认的账号改名后保留关联');
foreach ([null, 3] as $id) {
    $match = XmuSeasonResults::matchAwards($medals, $one, [$seat + ['userid' => $id]]);
    check($match['assigned'] === [$b => ['甲' => 1]], '排除的席位与不再公开的人工关联均不转给同名账号');
}
$match = XmuSeasonResults::matchAwards($medals, $one, [['member_name' => '乙', 'userid' => 1] + $seat]);
check($match['assigned'][$a] === ['乙' => 1] && isset($match['pending']['甲'][$a]), '同一账号在同一站只占一个席位');
$repeated = XmuSeasonResults::awards([2025 => [
    ['year' => 2025, 'key' => 'icpcA', 'site' => 'A', 'date' => '2025-10-01', 'teams' => [
        $first, result('icpcA', 'F', ['甲'], '未获奖'),
    ]],
]]);
$match = XmuSeasonResults::matchAwards($repeated, $one, []);
check(!$match['assigned'] && isset($match['pending']['甲'][$a]), '同一站多支队伍出现同名时需人工确认');

echo "赛季奖项自动匹配、重名和人工确认检查通过。\n";
