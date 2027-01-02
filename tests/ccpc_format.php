<?php declare(strict_types=1);

// 离线校验 XmuContestFormat::ccpcLayout() 在封榜前、封榜后、评委视角和 ICPC 模式下的行为。
// 用法：php tests/ccpc_format.php <domjudge-webapp 目录>

$root = dirname(__DIR__);
$webapp = $argv[1] ?? '/var/lib/xmu-judge/domserver/webapp';
require_once $webapp . '/vendor/autoload.php';
require_once $root . '/extension/src/Service/XmuContestFormat.php';

use App\Entity\{Contest, ContestProblem, Problem, Team, TeamCategory};
use App\Service\XmuContestFormat;
use App\Utils\FreezeData;
use App\Utils\Scoreboard\{Scoreboard, ScoreboardMatrixItem, TeamScore};

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

$now = time();
$contest = (new Contest())->setName('CCPC Test')
    ->setStarttime($now - 3600)->setEndtime((string)($now + 14400))
    ->setFreezetime((string)($now + 10800));

$cat = (new TeamCategory())->setCategoryid(1)->setName('Team')->setSortorder(0)->setVisible(true);
$teams = [];
for ($i = 1; $i <= 10; ++$i) {
    $teams[$i] = (new Team())->setTeamid($i)->setName("T$i")->setCategory($cat);
}
$problems = [];
foreach (['A', 'B', 'C'] as $idx => $short) {
    $p = (new Problem())->setName("Prob $short");
    (new ReflectionProperty(Problem::class, 'probid'))->setValue($p, $idx + 1);
    $problems[$idx + 1] = (new ContestProblem())->setContest($contest)->setProblem($p)->setShortname($short);
}

// 10 支队 => 20% 门槛 = 2 队。A 题 3 队 AC（揭晓），B 题 1 队 AC（匿名），C 题 0 队 AC（匿名）。
$matrix = [];
$scores = [];
foreach ($teams as $tid => $team) {
    $scores[$tid] = new TeamScore($team, null, false);
    foreach ($problems as $pid => $_cp) {
        $ac = ($pid === 1 && $tid <= 3) || ($pid === 2 && $tid === 1);
        $wa = ($pid === 3 && $tid === 1);
        $matrix[$tid][$pid] = new ScoreboardMatrixItem(
            isCorrect: $ac,
            isFirst: $ac && $tid === 1,
            numSubmissions: $ac || $wa ? 1 : 0,
            numSubmissionsPending: 0,
            time: $ac ? 600 : 0,
            penaltyTime: 0,
            runtime: 0
        );
    }
}

$ref = new ReflectionClass(Scoreboard::class);
/** @var Scoreboard $board */
$board = $ref->newInstanceWithoutConstructor();
$setProp = static function (string $name, mixed $val) use ($ref, $board): void {
    $p = $ref->getProperty($name);
    $p->setValue($board, $val);
};
$setProp('contest', $contest);
$setProp('problems', $problems);
$setProp('matrix', $matrix);
$setProp('scores', $scores);
$freezeLive = new FreezeData($contest);
$freezeLive->setForceValue(FreezeData::KEY_SHOW_FROZEN, false);
$setProp('freezeData', $freezeLive);

// 1. ICPC 赛制返回 null
assertTrue(XmuContestFormat::ccpcLayout($board, $contest, 'icpc', false) === null, 'ICPC 模式不应匿名');

// 2. 评委视角返回 null
assertTrue(XmuContestFormat::ccpcLayout($board, $contest, 'ccpc', true) === null, '评委视角不应匿名');

// 3. CCPC 封榜前：A 揭晓，B/C 匿名，且 T1 匿名列按 AC(B) -> WA(C) 排序
$layout = XmuContestFormat::ccpcLayout($board, $contest, 'ccpc', false);
assertTrue($layout !== null, 'CCPC 封榜前应返回匿名布局');
assertTrue($layout['visibleCount'] === 1 && $layout['visible'][0]->getShortname() === 'A', '仅 A 题应揭晓');
assertTrue(count($layout['hidden']) === 2, 'B/C 两题应匿名');
$t1Order = array_map(static fn(ContestProblem $cp) => $cp->getShortname(), $layout['rowOrder'][1]);
assertTrue($t1Order === ['A', 'B', 'C'], 'T1 匿名列应按已过题在前、试过未过题在后排序');

// 4. 封榜后全部揭晓（返回 null）
$freezeLive->setForceValue(FreezeData::KEY_SHOW_FROZEN, true);
assertTrue(XmuContestFormat::ccpcLayout($board, $contest, 'ccpc', false) === null, '封榜时应全部揭晓');

echo "CCPC 赛制匿名揭晓单元测试通过。\n";
