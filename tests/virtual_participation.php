<?php declare(strict_types=1);

// 在 MariaDB 临时表中验证虚拟参赛资格、时间模拟榜单、并发虚拟参赛者同步、终榜只看赛时队伍与 * 灰色标识。
// 用法：sudo -u xmudb /etc/xmu-judge/cli php -- /var/lib/xmu-judge/domserver/webapp < tests/virtual_participation.php

$webapp = $argv[1] ?? '/var/lib/xmu-judge/domserver/webapp';
require_once $webapp . '/config/load_db_secrets.php';

use App\Entity\{Contest, ContestProblem, Problem, ScoreboardType, Team, TeamCategory, User};
use App\Kernel;
use App\Service\{ConfigurationService, XmuContestRegistration, XmuPractice, XmuVirtualService};
use App\Utils\Utils;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Decorator\EntityManagerDecorator;
use Symfony\Component\Dotenv\Dotenv;

(new Dotenv())->bootEnv(WEBAPPDIR . '/.env');
$kernel = new Kernel($_ENV['APP_ENV'], false);
$kernel->boot();
$realEm = $kernel->getContainer()->get('doctrine')->getManager();

$socket = getenv('MYSQL_UNIX_PORT') ?: '/run/mysqld/mysqld.sock';
$params = ['driver' => 'pdo_mysql', 'dbname' => 'domjudge', 'user' => 'xmudb', 'password' => '', 'charset' => 'utf8mb4'];
if (is_file($socket) || file_exists($socket)) {
    $params['unix_socket'] = $socket;
} else {
    $params['host'] = '127.0.0.1';
}
$conn = DriverManager::getConnection($params);

// 临时表隔离，断开连接自动销毁，不触碰线上正式数据。
foreach ([
    'team_category', 'team', 'contest', 'problem', 'contestproblem',
    'submission', 'judging', 'xmu_upsolve', 'xmu_contest_registration',
    'xmu_virtual_participation', 'xmu_virtual_submission',
] as $table) {
    $conn->executeStatement("CREATE TEMPORARY TABLE tmp_schema_$table LIKE $table");
    $conn->executeStatement("CREATE TEMPORARY TABLE $table LIKE tmp_schema_$table");
}

function assertOk(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "ASSERTION FAILED: $msg\n");
        exit(1);
    }
}

$now = Utils::now();
$cStart = $now - 200000;
$cEnd = $cStart + 18000; // 5 小时比赛

$conn->insert('team_category', ['categoryid' => 6, 'externalid' => 'xmu-solo', 'name' => 'Individual', 'sortorder' => 1, 'visible' => 1]);
$conn->insert('team_category', ['categoryid' => 7, 'externalid' => 'xmu-team', 'name' => 'Team', 'sortorder' => 1, 'visible' => 1]);

foreach ([
    [101, 'o1', 'OfficialOne', 6],
    [102, 'vp1', 'PastVirtual', 6],
    [103, 'vp2', 'CurrVirtualA', 6],
    [104, 'vp3', 'CurrVirtualB', 6],
    [105, 'vp4', 'FutureVirtual', 6],
    [106, 'vp5', 'FreshSolo', 6],
    [107, 'tm1', 'TeamAccount', 7],
] as [$tid, $ext, $name, $cat]) {
    $conn->insert('team', [
        'teamid' => $tid, 'externalid' => $ext, 'name' => $name,
        'display_name' => $name, 'categoryid' => $cat, 'enabled' => 1,
    ]);
}

$conn->insert('contest', [
    'cid' => 50, 'externalid' => 'c50', 'shortname' => 'round-50', 'name' => '测试历史赛 #50',
    'activatetime' => $cStart - 3600, 'starttime' => $cStart, 'endtime' => $cEnd,
    'activatetime_string' => '-1:00:00', 'starttime_string' => '2026-01-01', 'endtime_string' => '+5:00:00',
    'enabled' => 1, 'starttime_enabled' => 1, 'public' => 1, 'open_to_all_teams' => 0,
]);

// 正式报名队伍 O1
$conn->insert('xmu_contest_registration', ['cid' => 50, 'teamid' => 101]);

// 构造实体对象
$catSolo = (new TeamCategory())->setExternalid('xmu-solo')->setName('Individual')->setVisible(true);
$catTeam = (new TeamCategory())->setExternalid('xmu-team')->setName('Team')->setVisible(true);

$makeTeam = static function (int $id, string $name, TeamCategory $cat): Team {
    $t = (new Team())->setName($name)->setCategory($cat)->setEnabled(true);
    (new ReflectionProperty(Team::class, 'teamid'))->setValue($t, $id);
    return $t;
};
$makeUser = static function (int $uid, Team $team): User {
    $u = (new User())->setUsername('u' . $uid)->setEnabled(true)->setTeam($team);
    (new ReflectionProperty(User::class, 'userid'))->setValue($u, $uid);
    return $u;
};

$contest = (new Contest())->setExternalid('c50')->setShortname('round-50')->setName('测试历史赛 #50')
    ->setEnabled(true)->setPublic(true)->setOpenToAllTeams(false)
    ->setScoreboardType(ScoreboardType::PASS_FAIL)->addTeamCategory($catSolo);
(new ReflectionProperty(Contest::class, 'cid'))->setValue($contest, 50);
(new ReflectionProperty(Contest::class, 'activatetime'))->setValue($contest, $cStart - 3600);
(new ReflectionProperty(Contest::class, 'starttime'))->setValue($contest, $cStart);
(new ReflectionProperty(Contest::class, 'endtime'))->setValue($contest, $cEnd);
(new ReflectionProperty(Contest::class, 'starttimeEnabled'))->setValue($contest, true);

$pA = (new Problem())->setName('Problem A');
(new ReflectionProperty(Problem::class, 'probid'))->setValue($pA, 501);
$pB = (new Problem())->setName('Problem B');
(new ReflectionProperty(Problem::class, 'probid'))->setValue($pB, 502);
$cpA = (new ContestProblem())->setContest($contest)->setProblem($pA)->setShortname('A')->setAllowSubmit(true)->setAllowJudge(true);
$cpB = (new ContestProblem())->setContest($contest)->setProblem($pB)->setShortname('B')->setAllowSubmit(true)->setAllowJudge(true);
$contest->addProblem($cpA)->addProblem($cpB);

$em = new class($realEm, $conn) extends EntityManagerDecorator {
    public function __construct($w, private \Doctrine\DBAL\Connection $c) { parent::__construct($w); }
    public function getConnection(): \Doctrine\DBAL\Connection { return $this->c; }
};

$practiceRef = new ReflectionClass(XmuPractice::class);
/** @var XmuPractice $practice */
$practice = $practiceRef->newInstanceWithoutConstructor();
$practiceRef->getProperty('em')->setValue($practice, $em);

$config = new class extends ConfigurationService {
    public function __construct() {}
    public function get(string $name, bool $onlyIfPublic = false): mixed
    {
        return match ($name) {
            'penalty_time' => 20,
            'compile_penalty' => false,
            'score_in_seconds' => false,
            default => null,
        };
    }
};

$reg = new XmuContestRegistration($conn);
$virtual = new XmuVirtualService($conn, $practice, $reg, $config);

// 1. 资格校验：未报名个人账号允许，已报名拒绝，队伍账号（组别不符）拒绝
$tOfficial = $makeTeam(101, 'OfficialOne', $catSolo);
$tFresh = $makeTeam(106, 'FreshSolo', $catSolo);
$tWrongGroup = $makeTeam(107, 'TeamAccount', $catTeam);

assertOk($virtual->eligibilityError($contest, $tFresh, $now) === null, '未报名且无正式赛进行时应允许虚拟参赛');
assertOk(str_contains((string)$virtual->eligibilityError($contest, $tOfficial, $now), '已报名'), '已报名正式赛的账号不能再虚拟参赛');
assertOk(str_contains((string)$virtual->eligibilityError($contest, $tWrongGroup, $now), '个人赛'), '组别不符的账号不能虚拟参赛');

// 存在正在进行的正式比赛时禁止发起虚拟参赛
$conn->insert('contest', [
    'cid' => 99, 'externalid' => 'c99', 'shortname' => 'live-99', 'name' => '进行中正式赛',
    'activatetime' => $now - 600, 'starttime' => $now - 60, 'endtime' => $now + 3600,
    'activatetime_string' => '-1:00:00', 'starttime_string' => '2026-01-01', 'endtime_string' => '+1:00:00',
    'enabled' => 1, 'starttime_enabled' => 1, 'public' => 1, 'open_to_all_teams' => 0,
]);
assertOk(str_contains((string)$virtual->eligibilityError($contest, $tFresh, $now), '正式比赛正在进行'), '正式比赛期间不能发起虚拟参赛');
$conn->executeStatement('DELETE FROM contest WHERE cid = 99');

// 预约未来虚拟赛并测试取消功能
$uFresh = $makeUser(206, $tFresh);
$vpFutureBooked = $virtual->create($contest, $uFresh, $now + 600, $now);
assertOk($vpFutureBooked['starttime'] > $now, '应支持预约未来时间开始虚拟参赛');
assertOk($virtual->eligibilityError($contest, $tFresh, $now) !== null, '重复预约应被拒绝');
assertOk($virtual->cancel(50, 106, $now) === true, '开赛前应允许取消预约');
assertOk($virtual->eligibilityError($contest, $tFresh, $now) === null, '取消预约后应可重新选择时间');

// 2. 构造正式提交 + 历史虚拟提交 + 并发虚拟提交 + 未开始虚拟参赛
$addSub = static function (int $sid, int $teamId, int $probId, float $subTime, ?string $result, ?int $vpid = null, ?float $rel = null) use ($conn): void {
    $conn->insert('submission', [
        'submitid' => $sid, 'externalid' => "s$sid", 'cid' => 50,
        'teamid' => $teamId, 'probid' => $probId, 'langid' => 'cpp',
        'submittime' => $subTime, 'valid' => 1,
    ]);
    if ($result !== null) {
        $conn->insert('judging', [
            'judgingid' => $sid, 'cid' => 50, 'submitid' => $sid,
            'result' => $result, 'valid' => 1, 'uuid' => sprintf('00000000-0000-0000-0000-%012d', $sid),
        ]);
    }
    if ($vpid !== null) {
        $conn->insert('xmu_upsolve', ['submitid' => $sid]);
        $conn->insert('xmu_virtual_submission', [
            'submitid' => $sid, 'vpid' => $vpid, 'cid' => 50,
            'teamid' => $teamId, 'rel_time' => $rel,
        ]);
    }
};

// 正式队伍 O1：A 题 5m WA + 10m AC (罚时 30)，B 题 40m AC (总罚时 70)
$addSub(1001, 101, 501, $cStart + 300, 'wrong-answer');
$addSub(1002, 101, 501, $cStart + 600, 'correct');
$addSub(1003, 101, 502, $cStart + 2400, 'correct');

// 历史虚拟参赛者 PastVirtual（2 天前开赛）：A 题 8m AC，B 题 30m AC
$pastStart = $now - 172800;
$conn->insert('xmu_virtual_participation', [
    'vpid' => 1, 'cid' => 50, 'teamid' => 102, 'userid' => 202,
    'starttime' => $pastStart, 'endtime' => $pastStart + 18000,
]);
$addSub(1011, 102, 501, $pastStart + 480, 'correct', 1, 480);
$addSub(1012, 102, 502, $pastStart + 1800, 'correct', 1, 1800);

// 同时进行中的虚拟参赛者 CurrVirtualA（20 分钟前开赛，当前已进行 20m）：A 题 12m AC，B 题 18m Pending
$currAStart = $now - 1200;
$conn->insert('xmu_virtual_participation', [
    'vpid' => 2, 'cid' => 50, 'teamid' => 103, 'userid' => 203,
    'starttime' => $currAStart, 'endtime' => $currAStart + 18000,
]);
$addSub(1021, 103, 501, $currAStart + 720, 'correct', 2, 720);
$addSub(1022, 103, 502, $currAStart + 1080, null, 2, 1080);

// 同时进行中的虚拟参赛者 CurrVirtualB（15 分钟前开赛，当前已进行 15m）：A 题 6m AC（墙钟 9m 前已交）
$currBStart = $now - 900;
$conn->insert('xmu_virtual_participation', [
    'vpid' => 3, 'cid' => 50, 'teamid' => 104, 'userid' => 204,
    'starttime' => $currBStart, 'endtime' => $currBStart + 18000,
]);
$addSub(1031, 104, 501, $currBStart + 360, 'correct', 3, 360);

// 未开始的未来虚拟参赛者 FutureVirtual（30 分钟后才开赛）：不应出现在当前榜单上
$conn->insert('xmu_virtual_participation', [
    'vpid' => 4, 'cid' => 50, 'teamid' => 105, 'userid' => 205,
    'starttime' => $now + 1800, 'endtime' => $now + 19800,
]);

// 3. 验证 CurrVirtualA 在 20 分钟时刻看到的实时模拟榜单
$sim20 = $virtual->buildScoreboard($contest, elapsedLimit: 1200.0, officialOnly: false, wallNow: $now, myTeamId: 103);
$order20 = array_column($sim20['rows'], 'teamid');
assertOk($order20 === [104, 102, 103, 101], '20 分钟模拟榜排序应为 CurrVirtualB(6) > PastVirtual(8) > CurrVirtualA(12) > OfficialOne(30)，实际=' . json_encode($order20));
assertOk(!in_array(105, $order20, true), '尚未开赛的 FutureVirtual 不应出现在榜单中');
$byId20 = array_column($sim20['rows'], null, 'teamid');
assertOk($byId20[101]['virtual'] === false && $byId20[101]['solved'] === 1 && $byId20[101]['penalty'] === 30, '20 分钟时刻 OfficialOne 只应看见 A 题（罚时 30），尚未看见 40m 的 B 题');
assertOk($byId20[101]['cells'][501]['first'] === true && $byId20[104]['cells'][501]['first'] === false, 'A 题正式首杀标记应保留在正式队伍 OfficialOne 上');
assertOk($byId20[102]['virtual'] === true && $byId20[102]['solved'] === 1, '20 分钟时刻 PastVirtual 不应剧透 30m 的 B 题');
assertOk($byId20[103]['virtual'] === true && $byId20[103]['isMe'] === true && $byId20[103]['cells'][502]['pending'] === 1, 'CurrVirtualA 应看到自己 B 题处于 Pending');
assertOk($byId20[104]['virtual'] === true && $byId20[104]['solved'] === 1 && $byId20[104]['penalty'] === 6, '同时进行中的 CurrVirtualB 应立即出现在模拟榜上');

// 4. 验证随时间推进至 45 分钟时的模拟榜（PastVirtual 与 OfficialOne 的 B 题均已解锁）
$sim45 = $virtual->buildScoreboard($contest, elapsedLimit: 2700.0, officialOnly: false, wallNow: $now, myTeamId: 103);
$order45 = array_column($sim45['rows'], 'teamid');
assertOk($order45 === [102, 101, 104, 103], '45 分钟模拟榜应为 PastVirtual(2题,38) > OfficialOne(2题,70) > CurrVirtualB(1题,6) > CurrVirtualA(1题,12)，实际=' . json_encode($order45));

// 5. 验证终榜：全部（含虚拟参赛）与「只看赛时队伍」切换
$finalAll = $virtual->buildScoreboard($contest, elapsedLimit: null, officialOnly: false, wallNow: $now);
assertOk($finalAll['officialCount'] === 1 && $finalAll['virtualCount'] === 3 && $finalAll['hasVirtualTeams'] === true, '终榜默认应展示全部赛时与已开始虚拟参赛队伍');

$finalOff = $virtual->buildScoreboard($contest, elapsedLimit: null, officialOnly: true, wallNow: $now);
assertOk(array_column($finalOff['rows'], 'teamid') === [101] && $finalOff['rows'][0]['rank'] === 1 && $finalOff['virtualCount'] === 0, '终榜勾选只看赛时队伍后应只保留正式赛时队伍并重算排名');

// 6. 验证虚拟赛结束后全程无提交：自动清除并视为未参加，不上终榜且可再次参加；有提交的结束后仍保留。
$vpEmpty = $virtual->create($contest, $uFresh, $now - 30, $now - 60);
assertOk($virtual->find(50, 106, $now) !== null, '进行中的 0 提交虚拟赛不应提前清除');
$liveWithEmpty = $virtual->buildScoreboard($contest, elapsedLimit: 1200.0, officialOnly: false, wallNow: $now);
assertOk(in_array(106, array_column($liveWithEmpty['rows'], 'teamid'), true), '进行中的 0 提交虚拟参赛者仍应显示在实时榜上');

$afterEmptyEnd = $vpEmpty['endtime'] + 10;
assertOk($virtual->find(50, 106, $afterEmptyEnd) === null, '虚拟赛结束后若全程无提交，应自动视为未参加');
assertOk($virtual->eligibilityError($contest, $tFresh, $afterEmptyEnd) === null, '0 提交结束后应允许再次发起虚拟参赛');
$boardAfterEmpty = $virtual->buildScoreboard($contest, elapsedLimit: null, officialOnly: false, wallNow: $afterEmptyEnd);
assertOk(!in_array(106, array_column($boardAfterEmpty['rows'], 'teamid'), true), '0 提交结束的虚拟参赛者不应留在终榜中');
assertOk(in_array(102, array_column($boardAfterEmpty['rows'], 'teamid'), true), '已有提交且已结束的虚拟参赛者 PastVirtual 应继续留在终榜中');

$vpRetry = $virtual->create($contest, $uFresh, $afterEmptyEnd + 60, $afterEmptyEnd);
assertOk($vpRetry['vpid'] > $vpEmpty['vpid'], '自动视为未参加后应能成功再次创建虚拟参赛');

echo "虚拟参赛资格、预约取消、并发时间模拟榜单、0 提交结束自动重置与终榜筛选检查全部通过。\n";
