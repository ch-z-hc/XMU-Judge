<?php declare(strict_types=1);

// 在 MariaDB 临时表中验证虚拟参赛资格、时间模拟榜单、打星队与正式队的排名。
// 用法：sudo -u xmudb /etc/xmu-judge/cli php -- /var/lib/xmu-judge/domserver/webapp < tests/virtual_participation.php

use App\Doctrine\XmuParticipationGuard;
use App\Entity\{Contest, ContestProblem, Problem, RemovedInterval, Team, TeamCategory, User};
use App\Kernel;
use App\Service\{ConfigurationService, DOMJudgeService, XmuContestRegistration, XmuPractice, XmuScoreboardService, XmuVirtualService};
use App\Utils\Scoreboard\Filter;
use App\Utils\Utils;
use Doctrine\DBAL\{Connection, DriverManager};
use Doctrine\ORM\{EntityManager, Events};
use Psr\Log\NullLogger;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\{Request, RequestStack};
use Symfony\Component\HttpKernel\Exception\{BadRequestHttpException, ConflictHttpException};

$webapp = $argv[1] ?? '/var/lib/xmu-judge/domserver/webapp';
// php tests/virtual_participation.php <webapp> --offline 只加载类库，使用内存中的赛初提交。
if (($argv[2] ?? null) === '--offline') {
    require_once $webapp . '/vendor/autoload.php';
    foreach (['XmuContestRegistration', 'XmuPractice', 'XmuVirtualService'] as $service) {
        require_once __DIR__ . "/../extension/src/Service/$service.php";
    }
    $conn = new class extends Connection {
        public function __construct() {}
        public function iterateAssociative($query, $params = [], $types = []): Generator
        {
            yield ['teamid' => 101, 'probid' => 501, 'rel_time' => 0, 'result' => 'correct', 'starred' => 0, 'verified' => 1];
        }
    };
    $config = new class extends ConfigurationService {
        public function __construct() {}
        public function get(string $name, bool $onlyIfPublic = false): mixed { return false; }
    };
    $practice = (new ReflectionClass(XmuPractice::class))->newInstanceWithoutConstructor();
    $virtual = new XmuVirtualService($conn, $practice, new XmuContestRegistration($conn), $config);
    $start = time() - 3600;
    $contest = (new Contest())->setEnabled(true)->setPublic(true)->setOpenToAllTeams(false)->setStarttimeEnabled(true)
        ->setActivatetime((string)($start - 60))->setStarttime($start)
        ->addTeamCategory((new TeamCategory())->setExternalid('xmu-solo'));
    (new ReflectionProperty(Contest::class, 'cid'))->setValue($contest, 50);
    $contest->addProblem((new ContestProblem())->setProblem((new Problem())->setProbid(501))
        ->setShortname('A')->setAllowSubmit(true));
    foreach ([60 => 60, 0 => 1, -1 => 1] as $duration => $expected) {
        $contest->setEndtime((string)($start + $duration));
        assertOk($practice->available($contest) === ($duration > 0), '只应开放时长为正的训练赛');
        $stats = $virtual->replayProblemStats($contest, [101 => new Team()], [], 0.0, time(), false);
        $buckets = $stats['problems'][501]['correct'];
        assertOk($buckets[0]['count'] === 1 && end($buckets)['end']['timestamp'] === $start + $expected,
            '赛初提交应落在第一个时间段，异常时长按 1 秒统计');
    }
    echo "比赛时长和回放统计测试通过。\n";
    exit(0);
}

require_once $webapp . '/config/load_db_secrets.php';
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
    'team_category', 'team', 'team_affiliation', 'contest', 'removed_interval', 'problem', 'contestproblem',
    'contestteam', 'contestteamcategory', 'contestlanguage', 'problemlanguage', 'rankcache', 'scorecache',
    'submission', 'judging', 'language', 'clarification', 'xmu_upsolve', 'xmu_contest_registration', 'xmu_contest_author',
    'xmu_virtual_participation', 'xmu_virtual_submission',
    'xmu_history_player', 'xmu_history_submission', 'xmu_history_detail', 'xmu_person', 'user', 'xmu_roster',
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

// 取整秒作为基准时刻，避免 PHP float(precision=14) 写库截断微秒后与内存 RemovedInterval 产生微秒误差。
$now = (float)floor(Utils::now());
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
    [108, 'o2', 'OfficialTwo', 6],
    [109, 'o3', 'OfficialThree', 6],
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

$conn->insert('contestteamcategory', ['cid' => 50, 'categoryid' => 6]);
$conn->insert('language', ['langid' => 'cpp', 'name' => 'C++', 'extensions' => '["cpp"]']);
$conn->insert('language', ['langid' => 'cpp23', 'name' => 'GNU C++23', 'extensions' => '["cpp"]']);
foreach ([501 => 'A', 502 => 'B'] as $id => $letter) {
    $conn->insert('problem', ['probid' => $id, 'name' => "Problem $letter", 'types' => 1]);
    $conn->insert('contestproblem', [
        'cid' => 50, 'probid' => $id, 'shortname' => $letter, 'lazy_eval_results' => 0,
    ]);
}

$em = new EntityManager($conn, $realEm->getConfiguration());
$contest = $em->find(Contest::class, 50);
$catSolo = $em->find(TeamCategory::class, 6);
$catTeam = $em->find(TeamCategory::class, 7);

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

$practiceRef = new ReflectionClass(XmuPractice::class);
/** @var XmuPractice $practice */
$practice = $practiceRef->newInstanceWithoutConstructor();
$practiceRef->getProperty('em')->setValue($practice, $em);

$config = new class extends ConfigurationService {
    public bool $showPending = false;
    public bool $verificationRequired = false;
    public function __construct() {}
    public function get(string $name, bool $onlyIfPublic = false): mixed
    {
        return match ($name) {
            'penalty_time' => 20,
            'compile_penalty' => false,
            'score_in_seconds' => false,
            'show_public_stats' => true,
            'allow_team_submission_download' => true,
            'show_pending' => $this->showPending,
            'verification_required' => $this->verificationRequired,
            default => null,
        };
    }
};

$practiceRef->getProperty('config')->setValue($practice, $config);
$reg = new XmuContestRegistration($conn);
$virtual = new XmuVirtualService($conn, $practice, $reg, $config);
$dj = (new ReflectionClass(DOMJudgeService::class))->newInstanceWithoutConstructor();
$boards = new XmuScoreboardService($em, $dj, $config, new NullLogger(), $reg);
$empty = $boards->getPracticeScoreboard($contest, $virtual, now: $now);
assertOk(!$empty['scoreboard']->getScores() && !$empty['xmuStars'], '空榜不显示未报名的账号');
$conn->insert('xmu_contest_registration', ['cid' => 50, 'teamid' => 101]);

// 1. 资格校验：未报名个人账号允许，已报名拒绝，队伍账号（组别不符）拒绝
$tOfficial = $makeTeam(101, 'OfficialOne', $catSolo);
// 比赛与账号通过不同的实体管理器加载同一组别。
$another = new EntityManager($conn, $realEm->getConfiguration());
$tFresh = $makeTeam(106, 'FreshSolo', $another->find(TeamCategory::class, 6));
$tWrongGroup = $makeTeam(107, 'TeamAccount', $catTeam);
$uFresh = $makeUser(206, $tFresh);

assertOk($virtual->eligibilityError($contest, $tFresh, $now) === null, '未报名且无正式赛进行时应允许虚拟参赛');
$officialError = $virtual->eligibilityError($contest, $tOfficial, $now);
assertOk($virtual->officialContestIds(101, [50]) === [50 => true] && str_contains((string)$officialError, '已报名'),
    '已报名正式赛的账号即使没有提交也不能再虚拟参赛');
assertOk(str_contains((string)$virtual->eligibilityError($contest, $tWrongGroup, $now), '个人赛'), '组别不符的账号不能虚拟参赛');

// 选手打开确认框后，评委可能暂停提交。即使原实体未刷新，创建事务也不能开启空场。
$checkClosed = static function (string $case) use ($practice, $virtual, $contest, $tFresh, $uFresh, $now): void {
    assertOk($practice->available($contest) && !$practice->submittableProblems([50]), "$case 时保留题面但没有开赛入口");
    $error = $virtual->eligibilityError($contest, $tFresh, $now);
    assertOk(str_contains((string)$error, '暂无可提交'), "$case 时应说明无法提交");
    try {
        $virtual->create($contest, $uFresh, null, $now);
        assertOk(false, "$case 时不能开赛");
    } catch (DomainException $e) {
        assertOk($e->getMessage() === $error && !$virtual->find(50, 106, $now), "$case 时不能占用赛程");
    }
};
foreach ([
    ['contest', 'allow_submit', '比赛暂停提交'],
    ['contestproblem', 'allow_submit', '全部题目关闭提交'],
    ['contestproblem', 'allow_judge', '全部题目暂停评测'],
    ['language', 'allow_submit', '语言关闭提交'],
    ['language', 'allow_judge', '语言暂停评测'],
] as [$table, $field, $reason]) {
    $conn->executeStatement("UPDATE $table SET $field = 0");
    $checkClosed($reason);
    $conn->executeStatement("UPDATE $table SET $field = 1");
}
$conn->insert('language', ['langid' => 'disabled', 'name' => 'Disabled', 'allow_judge' => 0, 'extensions' => '["txt"]']);
$conn->insert('contestlanguage', ['cid' => 50, 'langid' => 'disabled']);
$checkClosed('比赛指定的语言均不可用');
$conn->insert('problemlanguage', ['probid' => 501, 'langid' => 'cpp']);
$checkClosed('只开放旧版 C++，提交框没有可选语言');
$conn->update('problemlanguage', ['langid' => 'cpp23'], ['probid' => 501]);
assertOk($practice->submittableProblems([50]) === [50 => [501 => true]]
    && !$practice->submittableProblems([50], 502)
    && $virtual->eligibilityError($contest, $tFresh, $now) === null,
    '题目指定的可用语言优先于比赛设置，只要一题可提交即可开赛');
$conn->delete('contestlanguage', ['cid' => 50]);
$conn->update('problemlanguage', ['langid' => 'disabled'], ['probid' => 501]);
$conn->update('contestproblem', ['allow_judge' => 0], ['probid' => 502]);
$checkClosed('题目指定的语言不可用且另一题停止评测');
$conn->delete('problemlanguage', ['probid' => 501]);
$conn->delete('language', ['langid' => 'disabled']);
$conn->update('contestproblem', ['allow_judge' => 1], ['probid' => 502]);

// 存在正在进行的正式比赛时禁止发起虚拟参赛
$conn->insert('contest', [
    'cid' => 99, 'externalid' => 'c99', 'shortname' => 'live-99', 'name' => '进行中正式赛',
    'activatetime' => $now - 600, 'starttime' => $now - 60, 'endtime' => $now + 3600,
    'activatetime_string' => '-1:00:00', 'starttime_string' => '2026-01-01', 'endtime_string' => '+1:00:00',
    'enabled' => 1, 'starttime_enabled' => 1, 'public' => 1, 'open_to_all_teams' => 0,
]);
assertOk(str_contains((string)$virtual->eligibilityError($contest, $tFresh, $now), '正式比赛正在进行'), '正式比赛期间不能发起虚拟参赛');
$conn->executeStatement('DELETE FROM contest WHERE cid = 99');

// 预约确认时，原赛可能只更改开赛时间、暂停倒计时或撤回解冻，结束时间不变。
foreach ([['starttime' => $cStart + 600], ['starttime_enabled' => 0], ['freezetime' => $cEnd - 60]] as $change) {
    $conn->beginTransaction();
    $conn->update('contest', $change, ['cid' => 50]);
    try {
        $virtual->create($contest, $uFresh, null, $now);
        assertOk(false, '不能按过期的原赛时间或状态创建虚拟参赛');
    } catch (DomainException $e) {
        assertOk(str_contains($e->getMessage(), '比赛时间已调整') && !$virtual->find(50, 106, $now),
            '原赛状态变化后应提示刷新，并且不保留预约');
    }
    $conn->rollBack();
}

// 预约未来虚拟赛并测试取消功能
$vpFutureBooked = $virtual->create($contest, $uFresh, $now + 600, $now);
assertOk($vpFutureBooked['starttime'] > $now, '应支持预约未来时间开始虚拟参赛');
assertOk($virtual->eligibilityError($contest, $tFresh, $now) !== null, '重复预约应被拒绝');
$teamEvent = (new Contest())->addTeamCategory($another->find(TeamCategory::class, 7));
assertOk($virtual->categoryError($teamEvent, $tWrongGroup) === null
    && $virtual->categoryError($teamEvent, $tFresh) !== null, '团队赛仅队伍账号组别匹配');
assertOk($virtual->categoryError($contest, $tFresh) === null, '已预约的同组个人仍匹配本场组别');
$tFresh->setCategory($catTeam);
assertOk($virtual->categoryError($contest, $tFresh) !== null && $virtual->find(50, 106, $now) !== null,
    '预约后改组不能参赛，已有预约仍可查到');
assertOk(!$virtual->cancel(50, 107, $now) && $virtual->cancel(50, 106, $now), '只有原队伍可在开赛前取消预约');
$tFresh->setCategory($catSolo);
assertOk($virtual->eligibilityError($contest, $tFresh, $now) === null, '取消预约后应可重新选择时间');

// 同一人使用个人账号预约，队伍账号报名。恢复倒计时、改期和提前开赛都要复查原报名。
$start = (float)(floor($now / 60) * 60 + 60);
$conn->insert('user', ['userid' => 206, 'username' => 'solo206', 'name' => 'Solo', 'teamid' => 106]);
$conn->insert('xmu_roster', ['teamid' => 107, 'seat' => 1, 'userid' => 206]);
$conn->insert('contest', [
    'cid' => 98, 'externalid' => 'c98', 'shortname' => 'paused', 'name' => '推迟开赛',
    'activatetime' => $start - 3600, 'starttime' => $start, 'endtime' => $start + 3600,
    'activatetime_string' => '-1:00:00', 'starttime_string' => date(DATE_ATOM, (int)$start), 'endtime_string' => '+1:00:00',
    'enabled' => 1, 'starttime_enabled' => 0, 'public' => 1, 'open_to_all_teams' => 0,
]);
$reg->register(98, 107);
assertOk($virtual->categoryError($contest, $tFresh) === null && $virtual->categoryError($teamEvent, $tFresh) !== null,
    '加入队伍不改变个人参赛账号的组别');
foreach ([$now - 1, $now] as $expired) {
    try {
        $virtual->create($contest, $uFresh, $expired, $now);
        assertOk(false, '过期预约不能转成立即开始');
    } catch (DomainException $e) {
        assertOk(str_contains($e->getMessage(), '预约时间已过'), '应提示重新选择时间');
    }
}
$vp = $virtual->create($contest, $uFresh, $start, $now);
assertOk($vp['starttime'] === $start && $vp['endtime'] === $start + 18000, '未来一分钟内按选定时间开赛');
$requests = new RequestStack();
$requests->push(Request::create('/jury/contests/98/resume_start/doNow'));
$guard = new XmuParticipationGuard($requests);
$adjust = static function (float $at, ?string $error = null) use ($conn, $realEm, $guard): void {
    $manager = new EntityManager($conn, $realEm->getConfiguration());
    $events = $manager->getEventManager();
    $events->addEventListener([Events::onFlush, Events::postUpdate], $guard);
    $before = $conn->fetchAssociative('SELECT * FROM contest WHERE cid = 98');
    try {
        $event = $manager->find(Contest::class, 98);
        $event->setStarttimeString(date(DATE_ATOM, (int)$at))->setStarttimeEnabled(true);
        $manager->flush();
        assertOk($error === null, "改期应因 $error 被拒绝");
    } catch (ConflictHttpException|BadRequestHttpException $e) {
        assertOk($error !== null && str_contains($e->getMessage(), $error), '改期应提示对应的冲突原因');
        assertOk(!$conn->isTransactionActive() && $before === $conn->fetchAssociative('SELECT * FROM contest WHERE cid = 98'),
            '改期失败时必须完整回滚');
    } finally {
        $events->removeEventListener([Events::onFlush, Events::postUpdate], $guard);
    }
};
$adjust($start, '重叠');
$adjust($vp['endtime']);
$adjust($vp['endtime'] - 1, '重叠');
$adjust($now, '重叠');
assertOk($reg->isCurrent(106, 'vp', 50, $vp['endtime'] - 1)
    && $reg->isCurrent(107, 'contest', 98, $vp['endtime']), '首尾相接时各自只有一场可提交的比赛');
$conn->delete('xmu_contest_registration', ['cid' => 98]);
// 赛长为 1 小时，改开赛时间会在 preUpdate 中重算结束时间。截止时刻恰好有补题仍可改期。
$past = (int)$now - 7200;
$adjust($past);
$conn->insert('submission', ['submitid' => 9876, 'cid' => 98, 'teamid' => 107, 'probid' => 501,
    'langid' => 'cpp', 'submittime' => $past + 3601, 'valid' => 1]);
$conn->insert('xmu_upsolve', ['submitid' => 9876]);
$adjust($past + 1);
$adjust($past + 2, '补题');
$conn->delete('xmu_upsolve', ['submitid' => 9876]);
// 只能推迟到现有第一条有效正式提交的时刻。已在赛前、无效及原截止点的提交不限制调整。
$conn->update('submission', ['submittime' => $past + 10], ['submitid' => 9876]);
$adjust($past + 10);
$adjust($past + 11, '正式提交');
$adjust($past + 5);
$conn->update('submission', ['valid' => 0], ['submitid' => 9876]);
$adjust($past + 11);
$conn->update('submission', ['valid' => 1], ['submitid' => 9876]);
$adjust($past + 12);
$conn->update('submission', ['submittime' => $past + 3612], ['submitid' => 9876]);
$adjust($past + 3613);
$conn->delete('submission', ['submitid' => 9876]);
$conn->delete('contest', ['cid' => 98]);
$conn->delete('xmu_roster', ['teamid' => 107]);
$conn->delete('user', ['userid' => 206]);
assertOk($virtual->cancel(50, 106, $now), '未开始的预约应保留且可取消');
$immediate = $virtual->create($contest, $uFresh, null, $now);
assertOk($immediate['starttime'] === $now && !$virtual->cancel(50, 106, $now), '只有立即开始按当前时刻开赛');
$conn->delete('xmu_virtual_participation', ['vpid' => $immediate['vpid']]);

// 两支队伍共用一名普通队员。队长和队员的个人账号与队伍共用赛程，队员之间不互相占用。
$actors = [];
foreach ([120, 121, 122, 123, 124] as $tid) {
    $category = $tid < 123 ? $catSolo : $catTeam;
    $conn->insert('team', ['teamid' => $tid, 'name' => "T$tid", 'categoryid' => $category->getCategoryid(), 'enabled' => 1]);
    $conn->insert('user', ['userid' => $tid + 100, 'username' => "u$tid", 'name' => "U$tid", 'teamid' => $tid]);
    $actors[$tid] = $makeUser($tid + 100, $makeTeam($tid, "T$tid", $category));
}
foreach ([123 => [220, 221], 124 => [222, 221]] as $tid => $members) {
    foreach ($members as $index => $uid) {
        $conn->insert('xmu_roster', ['teamid' => $tid, 'seat' => $index + 1, 'userid' => $uid]);
    }
}
foreach ([51 => $cStart, 52 => $now + 1800] as $cid => $at) {
    $conn->insert('contest', [
        'cid' => $cid, 'shortname' => "c$cid", 'name' => "团队赛 $cid",
        'activatetime' => $at - 3600, 'starttime' => $at, 'endtime' => $at + 3600,
        'activatetime_string' => '-1:00:00', 'starttime_string' => date(DATE_ATOM, (int)$at), 'endtime_string' => '+1:00:00',
        'enabled' => 1, 'starttime_enabled' => 1, 'public' => 1, 'open_to_all_teams' => 0,
    ]);
    $conn->insert('contestteamcategory', ['cid' => $cid, 'categoryid' => 7]);
}
$conn->insert('contestproblem', ['cid' => 51, 'probid' => 501, 'shortname' => 'A', 'lazy_eval_results' => 0]);
$teamRace = $em->find(Contest::class, 51);
assertOk(count($practice->submittableProblems([50, 51, 52], 501)) === 2,
    '按题号批量检查比赛，空题单不开放虚拟参赛');
$book = static fn(int $tid, ?float $at = null) =>
    $virtual->create($tid < 123 ? $contest : $teamRace, $actors[$tid], $at, $now);
$conflict = static function (callable $action): void {
    try {
        $action();
        assertOk(false, '跨账号时间冲突应被拒绝');
    } catch (DomainException $e) {
        assertOk($e->getMessage() === XmuContestRegistration::CONFLICT, '应明确提示比赛时间冲突');
    }
};
$solo = $book(120);
$conflict(fn() => $book(123));
$conflict(fn() => $reg->register(52, 123));
$peer = $book(121);
assertOk($reg->isCurrent(121, 'vp', 50, $now), '同一队伍的两人仍可各自参加个人赛');
$conflict(fn() => $book(124));
foreach ([$solo, $peer] as $slot) {
    $conn->delete('xmu_virtual_participation', ['vpid' => $slot['vpid']]);
}
$reserved = $book(123, $now + 600);
$conflict(fn() => $book(121, $reserved['endtime'] - 1));
$book(121, $reserved['endtime']);
assertOk($virtual->cancel(50, 121, $now) && $virtual->cancel(51, 123, $now), '首尾相邻的两场预约均可独立取消');
$active = $book(123);
foreach ([120, 121, 124] as $tid) {
    $conflict(fn() => $book($tid));
}
assertOk($book(122)['teamid'] === 122, '不在参赛队伍中的人不受共同队友影响');
$conflict(fn() => $conn->transactional(fn() => $reg->checkJoining(123, [222])));
$book(120, $active['endtime']);
assertOk($reg->isCurrent(120, 'vp', 50, $active['endtime']), '队伍虚拟赛结束即解除个人限制');
$leaving = static function (int $tid, bool $blocked) use ($reg, $conn): void {
    try {
        $conn->transactional(fn() => $reg->checkLeaving($tid));
        assertOk(!$blocked, '正在参赛的队伍不能移除成员');
    } catch (DomainException $e) {
        assertOk($blocked && str_contains($e->getMessage(), '移除'), '仅参赛队伍自身的正在进行场次阻止移除');
    }
};
$leaving(123, true);
$leaving(124, false);
$conn->executeStatement('DELETE FROM xmu_virtual_participation WHERE teamid BETWEEN 120 AND 124');
$reg->register(52, 123);
$conflict(fn() => $book(121));
$leaving(123, false);
$conn->update('contest', ['starttime' => $now - 1], ['cid' => 52]);
$leaving(123, true);
$conn->update('contest', ['endtime' => $now - 1], ['cid' => 52]);
$leaving(123, false);
$conn->delete('xmu_contest_registration', ['cid' => 52, 'teamid' => 123]);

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

// 归档 Home 和回放榜单使用同一个左闭右开的赛时区间。
$conn->beginTransaction();
$addSub(1101, 101, 501, $cStart - 1, 'wrong-answer');
$addSub(1102, 101, 501, $cStart, 'wrong-answer');
$addSub(1103, 101, 501, $cEnd, 'wrong-answer');
$records = $practice->submissionData($contest, 101)['submissions'];
assertOk(array_map(static fn($s) => $s->getSubmitid(), $records) === [1003, 1002, 1001, 1102],
    '归档提交记录应包含开赛时刻，排除赛前和截止时刻的提交');
$conn->rollBack();

// 改期前的误交触发重放时，个人办赛的滚榜仍需要原封榜快照。
$conn->beginTransaction();
$published = (clone $contest)->setFreezetime(sprintf('%.9f', $contest->getStarttime() + 720))
    ->setUnfreezetime((string)$cEnd)->setDeactivatetime((string)($now + 600));
$conn->insert('xmu_contest_author', ['cid' => 50, 'userid' => 206, 'published_at' => '2026-01-01 00:00:00']);
$addSub(1101, 101, 501, $cStart - 1, 'wrong-answer');
$addSub(1102, 108, 501, $cStart + 120, null);
$addSub(1103, 101, 502, $cStart + 720, 'compiler-error');
$addSub(1104, 101, 502, $cStart + 2500, 'wrong-answer');
$board = $boards->getPracticeScoreboard($published, $virtual, now: $now)['scoreboard'];
$snapshot = $practice->resolution($published, $board);
assertOk(($snapshot[101]['pending'] ?? null) === [1] && $snapshot[101]['solved'] === 1
    && $snapshot[101]['penalty'] === 30 && $snapshot[101]['before'] === XmuScoreboardService::getICPCScoreKey(1, 30, 10)
    && $board->getScores()[101]->totalTime === 70 && $board->getMatrix()[101][502]->numSubmissionsInFreeze === 3,
    '封榜快照保留已通过的 A 题，B 题封榜后的编译错误、通过和后续尝试均显示待定');
assertOk(!$board->getMatrix()[101][501]->isFirst, '正式队更早的待评测提交应暂缓授予首解');
$conn->update('submission', ['valid' => 0], ['submitid' => 1102]);
$addSub(1105, 108, 502, $cStart + 60, 'correct');
$oldInterval = (new RemovedInterval())->setStarttime($cStart - 360)->setEndtime($cStart - 60);
$published->addRemovedInterval($oldInterval);
$board = $boards->getPracticeScoreboard($published, $virtual, now: $now)['scoreboard'];
assertOk($board->getScores()[108]->totalTime === 1 && $board->getMatrix()[101][501]->isFirst,
    '改期前的暂停不扣减本场用时，撤销更早的待评测提交后应恢复首解');
$published->removeRemovedInterval($oldInterval);
$crossing = (new RemovedInterval())->setStarttime($cStart - 30)->setEndtime($cStart + 30);
$published->addRemovedInterval($crossing);
foreach ([[30, 0], [89.5, 59.5], [90, 60]] as [$at, $seconds]) {
    $conn->update('submission', ['submittime' => $cStart + $at], ['submitid' => 1105]);
    $board = $boards->getPracticeScoreboard($published, $virtual, now: $now)['scoreboard'];
    assertOk(abs($board->getMatrix()[108][502]->time - $seconds) < 0.001
        && $board->getScores()[108]->totalTime === (int)($seconds / 60), '跨过开赛时刻的暂停只扣除赛内部分');
}
$published->removeRemovedInterval($crossing);
$conn->rollBack();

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

// Home 使用正式赛的提交列表，但只能载入本队、本次虚拟参赛的提交和已公开公告。
$home = $practice->submissionData($contest, 103, vpid: 2);
assertOk(array_map(static fn($submission) => $submission->getSubmitid(), $home['submissions']) === [1022, 1021]
    && (int)$home['relativeTimes'][1021] === 720, '虚拟提交应倒序排列且保留相对时间');
assertOk(!$practice->submissionData($contest, 103, vpid: 1)['submissions']
    && !$practice->submissionData($contest, 103)['submissions'], '不能跨队或在赛后记录中读取虚拟参赛提交');
assertOk($practice->submissionData($contest, 103, 1022, vpid: 2)['judging'] === null, '待评测时不显示判定');
$config->verificationRequired = true;
assertOk($practice->submissionData($contest, 103, 1021, vpid: 2)['judging'] === null,
    '开启审核时，虚拟赛详情不得提前显示判定');
$config->verificationRequired = false;
$poll = $practice->submissionData($contest, 103, 1021, vpid: 2, markSeen: false);
assertOk($poll['judging']->getResult() === 'correct' && !$poll['judging']->getSeen(), '命令行轮询不能清除未读状态');
assertOk($practice->submissionData($contest, 103, 1021, vpid: 2)['judging']->getResult() === 'correct',
    '本队可以从虚拟赛详情查看可见判定');
assertOk($poll['judging']->getSeen(), '网页查看详情时应标记已读');

foreach ([[1, 50, null, null, null], [2, 50, null, null, 501], [3, 50, 103, null, null],
          [4, 50, null, 103, null], [5, 52, null, null, null], [6, 50, null, null, 599]] as [$id, $cid, $from, $to, $pid]) {
    $conn->insert('clarification', [
        'clarid' => $id, 'cid' => $cid, 'submittime' => $cStart + 10 * $id, 'body' => 'Test',
        'sender' => $from, 'recipient' => $to, 'probid' => $pid,
    ]);
}
assertOk(array_keys($practice->publicClarifications($contest, 19.9)) === [1]
    && array_keys($practice->publicClarifications($contest, 100)) === [2, 1],
    '回放仅展示当前时刻前的本场公开答疑，不显示私信、请求或不可见题目的公告');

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

// 3. 只回放已发生的事件，打星队不挤占正式名次和首解。
$sim20 = $boards->getPracticeScoreboard($contest, $virtual, 1200.0, $now);
$scores = $sim20['scoreboard']->getScores();
$cells = $sim20['scoreboard']->getMatrix();
assertOk(array_keys($scores) === [104, 102, 103, 101], '20 分钟榜应按成绩混排并排除未开始的预约');
assertOk(!isset($sim20['xmuStars'][101]) && count($sim20['xmuStars']) === 3, '仅已开始的虚拟参赛队伍打星');
assertOk($scores[101]->rank === 1 && $scores[101]->numPoints === 1 && $scores[101]->totalTime === 30, '正式队保留第一名和罚时');
assertOk($cells[101][501]->isFirst && !$cells[104][501]->isFirst, '更快的打星队不获得正式首解');
assertOk($scores[102]->numPoints === 1 && $cells[103][502]->numSubmissionsPending === 1, '不提前显示后续通过，保留等待评测的提交');
assertOk($scores[104]->totalTime === 6 && $scores[103]->rank === 1, '每支打星队单独与正式成绩比较');

$sim45 = $boards->getPracticeScoreboard($contest, $virtual, 2700.0, $now);
$scores = $sim45['scoreboard']->getScores();
assertOk(array_keys($scores) === [102, 101, 104, 103], '45 分钟时应已看到两队的 B 题');
assertOk([$scores[102]->rank, $scores[101]->rank, $scores[104]->rank, $scores[103]->rank] === [1, 1, 2, 2],
    '两支打星队排在同一支正式队之后时，参考名次应相同');

// 本站赛回放在第 12 分钟封榜，提示与提交可见性同步切换，不改变原赛状态。
$conn->beginTransaction();
$contest->setFreezetime(sprintf('%.9f', $contest->getStarttime() + 720))->setUnfreezetime((string)$cEnd);
$addSub(1032, 104, 502, $currBStart + 765, 'compiler-error', 3, 765);
$addSub(1033, 104, 502, $currBStart + 800, 'correct', 3, 800);
$replayData = static fn(float $limit, int $viewer = 103) =>
    $boards->getPracticeTwigData($contest, $virtual, $viewer, $limit, $now);
assertOk(!$replayData(719.99)['scoreboard']->getFreezeData()->showFrozen(), '封榜前不应提前显示提示');
$edge = $replayData(720, 104);
assertOk($edge['scoreboard']->getFreezeData()->showFrozen() && !$edge['showPending']
    && $edge['scoreboard']->getMatrix()[103][501]->numSubmissionsPending === 1
    && !$contest->getFreezeData()->showFrozen(), '封榜点即隐藏他人结果，待定显示遵循本站配置，原赛保持解冻');
$config->showPending = true;
$live = $replayData(2700);
$cells = $live['scoreboard']->getMatrix();
assertOk($live['showPending'] && $cells[103][501]->isCorrect && $cells[101][501]->isFirst
    && $cells[101][502]->numSubmissionsPending === 1 && !$cells[101][502]->isFirst
    && $cells[102][502]->numSubmissionsPending === 1 && $cells[104][502]->numSubmissionsPending === 2
    && !$cells[104][502]->isCorrect, '本人即时更新，其他正式队与打星队的封榜提交均待定，编译错误也计次');
$config->verificationRequired = true;
$review = $replayData(900, 104)['scoreboard'];
assertOk($review->getScores()[104]->numPoints === 0 && $review->getMatrix()[104][502]->numSubmissionsPending === 2
    && $review->getMatrix()[101][501]->numSubmissionsPending === 2, '本人及封榜前的未审核提交都不显示判定');
$conn->executeStatement('UPDATE judging SET verified = 1 WHERE submitid IN (1032, 1033)');
$approved = $replayData(900, 104)['scoreboard']->getMatrix()[104][502];
assertOk($approved->isCorrect && $approved->numSubmissions === 1, '审核后本人可见判定，免罚编译错误不计次');
$config->verificationRequired = $config->showPending = false;
$unfrozen = $replayData(18000)['scoreboard'];
assertOk(!$unfrozen->getFreezeData()->showFrozen() && $unfrozen->getMatrix()[101][502]->isFirst
    && $unfrozen->getMatrix()[104][502]->isCorrect, '结束时恢复正式首解和打星判定');
$conn->rollBack();

// 原赛缩短至 15 分钟，早先开赛的虚拟参赛仍按各自的 5 小时计时。
$conn->beginTransaction();
$short = (clone $contest)->setEndtime(sprintf('%.9f', $contest->getStarttime() + 900));
$conn->update('contest', ['endtime' => $short->getEndtime()], ['cid' => 50]);
$shortVp = $virtual->create($short, $uFresh, null, $now - 3600);
$addSub(1107, 106, 501, $shortVp['starttime'] + 810, 'correct', $shortVp['vpid'], 810);
$brief = $boards->getPracticeTwigData($short, $virtual, 106, 810, $now, vpDuration: 900)['scoreboard'];
assertOk($shortVp['endtime'] - $shortVp['starttime'] === 900.0 && $brief->getScores()[106]->numPoints === 1
    && $brief->getScores()[102]->numPoints === 1, '短场能看到自己的封榜提交，不能提前看到长场的后续提交');
$shortLive = static fn(float $elapsed) =>
    $boards->getPracticeTwigData($short, $virtual, 102, $elapsed, $now, vpDuration: 18000)['scoreboard'];
$atSolve = $shortLive(1800);
assertOk($shortLive(1799)->getScores()[102]->numPoints === 1 && $atSolve->getScores()[102]->numPoints === 2
    && $atSolve->getScores()[101]->numPoints === 1 && $atSolve->getFreezeData()->showFrozen()
    && $atSolve->getMatrix()[103][501]->numSubmissionsPending === 1
    && $atSolve->getMatrix()[106][501]->numSubmissionsPending === 1,
    '仅正式队受新截止时间约束，虚拟赛到达提交时刻才计分，封榜持续至本次虚拟赛结束');
$bins = $boards->getVirtualProblemStats($short, $virtual, 1800, $now, vpDuration: 18000)['problems'][502];
assertOk(array_sum(array_column($bins['correct'], 'count')) === 1
    && array_sum(array_column($bins['incorrect'], 'count')) === 1, '虚拟赛题卡与榜单沿用同一个封榜区间');
$shortBoard = static fn() => $boards->getPracticeScoreboard($short, $virtual, now: $now);
assertOk($shortBoard()['scoreboard']->getScores()[102]->numPoints === 2, '虚拟参赛结束后保留完整的有效提交');
$addSub(1106, 101, 501, $cStart - 1, 'wrong-answer');
$shortFinal = $shortBoard();
assertOk(isset($shortFinal['xmuStars'][102]) && $shortFinal['scoreboard']->getScores()[102]->numPoints === 2
    && $shortFinal['scoreboard']->getScores()[101]->numPoints === 1
    && $shortFinal['scoreboard']->getScores()[106]->numPoints === 1, '重放异常正式成绩时仍保留打星队原有成绩');
$conn->rollBack();

// 4. 终榜从 DOMjudge 缓存读取正式成绩。两支正式队与一支打星队同分，下一支正式队排第三。
$conn->insert('xmu_contest_registration', ['cid' => 50, 'teamid' => 108]);
foreach ([101, 108] as $id) {
    $conn->insert('rankcache', [
        'cid' => 50, 'teamid' => $id, 'points_restricted' => 1, 'totaltime_restricted' => 6,
        'sort_key_restricted' => XmuScoreboardService::getICPCScoreKey(1, 6, 6),
    ]);
    $conn->insert('scorecache', [
        'cid' => 50, 'teamid' => $id, 'probid' => 501, 'submissions_restricted' => 1,
        'solvetime_restricted' => 360, 'is_correct_restricted' => 1, 'is_first_to_solve' => (int)($id === 101),
    ]);
}
$conn->insert('xmu_contest_registration', ['cid' => 50, 'teamid' => 109]);
$final = $boards->getPracticeScoreboard($contest, $virtual, now: $now);
$scores = $final['scoreboard']->getScores();
assertOk(count($scores) === 6 && isset($final['xmuStars'][102], $final['xmuStars'][103], $final['xmuStars'][104]),
    '终榜同时展示三支正式队和三支打星队');
assertOk($scores[101]->rank === 1 && $scores[108]->rank === 1 && $scores[109]->rank === 3, '打星队不影响正式并列和跳号');
assertOk($scores[104]->rank === 1 && $scores[103]->rank === 3, '打星队与正式队同分时共享参考名次');
assertOk($final['scoreboard']->getMatrix()[101][501]->isFirst, '终榜保留正式缓存中的首解');
assertOk((int)$conn->fetchOne('SELECT COUNT(*) FROM rankcache') === 2, '回放不写入正式排名缓存');

// 旧数据中，改期可能使同题的正式错误提交和补题通过都落进赛时。此时原生缓存会误记为通过。
$conn->beginTransaction();
$addSub(1104, 108, 501, $cStart + 300, 'wrong-answer');
$addSub(1105, 108, 501, $cEnd - 1, 'correct');
$conn->insert('xmu_upsolve', ['submitid' => 1105]);
$mixed = $boards->getPracticeScoreboard($contest, $virtual, now: $now)['scoreboard'];
assertOk(!$mixed->getMatrix()[108][501]->isCorrect && $mixed->getScores()[108]->numPoints === 0
    && $mixed->getScores()[101]->numPoints === 2, '旧改期记录不能让补题通过覆盖正式错误提交');
$official = $boards->getPracticeScoreboard($contest, $virtual, now: $now, officialOnly: true);
assertOk(!$official['xmuStars'] && count($official['scoreboard']->getScores()) === 3
    && $official['scoreboard']->getScores()[108]->numPoints === 0, '积分榜只重放正式参赛成绩');
$conn->delete('xmu_upsolve', ['submitid' => 1105]);
$conn->update('submission', ['submittime' => $cStart - 1], ['submitid' => 1105]);
$interval = (new RemovedInterval())->setStarttime($cStart + 120)->setEndtime($cStart + 180);
$contest->addRemovedInterval($interval);
$replayed = $boards->getPracticeScoreboard($contest, $virtual, now: $now)['scoreboard']->getScores();
assertOk($replayed[108]->numPoints === 0, '改期后的赛前通过不能覆盖赛时错误提交');
assertOk($replayed[101]->totalTime === 68 && $replayed[102]->totalTime === 38,
    '正式队伍两次通过各扣除暂停的 1 分钟，虚拟参赛用时不变');
$contest->removeRemovedInterval($interval);
$conn->rollBack();

// 5. 没有正式队时所有队伍打星，按 DOMjudge 本身的顺序排名。
$conn->beginTransaction();
$conn->executeStatement('DELETE FROM xmu_contest_registration WHERE cid = 50');
assertOk($virtual->officialContestIds(101, [50, 51]) === [50 => true]
    && $virtual->eligibilityError($contest, $tOfficial, $now) === $officialError,
    '没有报名记录时，本站有效赛时提交仍算正式参赛');
$conn->executeStatement('UPDATE submission SET valid = 0 WHERE cid = 50 AND teamid = 101');
assertOk($virtual->eligibilityError($contest, $tOfficial, $now) === null, '无效提交不算正式参赛');
$addSub(1004, 106, 501, $cEnd + 60, 'correct');
$conn->insert('xmu_upsolve', ['submitid' => 1004]);
assertOk(!$virtual->officialContestIds(106, [50]) && $virtual->eligibilityError($contest, $tFresh, $now) === null,
    '仅有赛后补题时仍可虚拟参赛');
// 兼容旧数据里改期后落在赛时的补题，榜单与参赛资格都应排除这条记录。
$conn->update('submission', ['submittime' => $cEnd - 1], ['submitid' => 1004]);
assertOk(!$virtual->officialContestIds(106, [50]) && !isset($reg->scoreboardTeamIds(50)[106]),
    '补题不能作为正式参赛记录上榜');
$onlyStars = $boards->getPracticeScoreboard($contest, $virtual, now: $now);
$scores = $onlyStars['scoreboard']->getScores();
assertOk(array_keys($scores) === [102, 104, 103] && array_column($scores, 'rank') === [1, 2, 3],
    '只有打星队时不能全部显示为第一名');
$conn->rollBack();

// 6. 结束后仅清除全程无提交的虚拟参赛。
$vpEmpty = $virtual->create($contest, $uFresh, $now - 30, $now - 60);
assertOk($virtual->find(50, 106, $now) !== null, '进行中的 0 提交虚拟赛不应提前清除');
$liveWithEmpty = $boards->getPracticeScoreboard($contest, $virtual, 1200.0, $now);
assertOk(isset($liveWithEmpty['xmuStars'][106]), '进行中的 0 提交虚拟参赛者仍应显示在实时榜上');

$afterEmptyEnd = $vpEmpty['endtime'] + 10;
assertOk($virtual->find(50, 106, $afterEmptyEnd) === null, '虚拟赛结束后若全程无提交，应自动视为未参加');
assertOk($virtual->eligibilityError($contest, $tFresh, $afterEmptyEnd) === null, '0 提交结束后应允许再次发起虚拟参赛');
$boardAfterEmpty = $boards->getPracticeScoreboard($contest, $virtual, now: $afterEmptyEnd);
assertOk(!isset($boardAfterEmpty['xmuStars'][106]), '0 提交结束的虚拟参赛者不应留在终榜中');
assertOk(isset($boardAfterEmpty['xmuStars'][102]), '已有提交且已结束的虚拟参赛者 PastVirtual 应继续留在终榜中');

$vpRetry = $virtual->create($contest, $uFresh, $afterEmptyEnd + 60, $afterEmptyEnd);
assertOk($vpRetry['vpid'] > $vpEmpty['vpid'], '自动视为未参加后应能成功再次创建虚拟参赛');

// 7. 历史参赛资格按完整学号匹配，成绩仍按原站的独立时间轴回放。
$conn->executeStatement('DELETE FROM xmu_contest_registration WHERE cid = 50');
$conn->executeStatement('UPDATE submission SET valid = 0 WHERE cid = 50 AND teamid = 101');
$contest->setFreezetime(sprintf('%.9f', $contest->getStarttime() + 14400))->setUnfreezetime((string)$cEnd);
$conn->insert('xmu_history_player', ['cid' => 50, 'slot' => 1, 'student_number' => 'test0071', 'display_order' => 1]);
foreach ([220 => 'test0071', 221 => 'other0071'] as $uid => $number) {
    $conn->insert('xmu_person', ['userid' => $uid, 'student_number' => $number,
        'college' => '测试学院', 'full_name' => '测试选手', 'gender' => '其他']);
}
assertOk($virtual->officialContestIds(120, [50, 51]) === [50 => true] && !$virtual->officialContestIds(120, [51]),
    '历史名单按场次匹配，不依赖历史提交或详情');
assertOk($virtual->eligibilityError($contest, $actors[120]->getTeam(), $now) === $officialError,
    '已参加过历史赛的个人账号不能再虚拟参赛');
assertOk(!$virtual->officialContestIds(121, [50]) && $virtual->eligibilityError($contest, $actors[121]->getTeam(), $now) === null,
    '同名且学号末 4 位相同的其他选手仍可虚拟参赛');
foreach ([null, $now + 600] as $at) {
    try {
        $book(120, $at);
        assertOk(false, '不能绕过比赛列表直接发起或预约已参加过的历史赛');
    } catch (DomainException $e) {
        assertOk($e->getMessage() === $officialError && $virtual->find(50, 120, $now) === null,
            '创建时应复查历史参赛资格并拒绝写入');
    }
}
$conn->update('user', ['enabled' => 0], ['userid' => 220]);
assertOk(!$virtual->officialContestIds(120, [50]), '停用账号不参与历史名单匹配');
$conn->update('user', ['enabled' => 1], ['userid' => 220]);
// 已预约后才补录历史身份。保留这条记录，但不再占用本人和队友的赛程，也不重复上榜。
$conn->insert('xmu_virtual_participation', [
    'cid' => 50, 'teamid' => 120, 'userid' => 220, 'starttime' => $now - 30, 'endtime' => $now + 17970,
]);
assertOk($virtual->find(50, 120, $now) !== null && !$reg->running(120, $now) && !$reg->running(123, $now)
    && !isset($virtual->starredTeams(50, $now)[120]), '补录历史参赛者后，旧场次不能提交、占用赛程或重复上榜');
$conn->delete('xmu_virtual_participation', ['cid' => 50, 'teamid' => 120]);
$conn->executeStatement('DELETE FROM xmu_person WHERE userid IN (220, 221)');
foreach ([
    [501, 301, 'compiler-error'], [501, 461, 'correct'], [501, 462, 'wrong-answer'],
    [502, 14400, 'wrong-answer'], [502, 14450, 'correct'],
] as $index => [$pid, $t, $res]) {
    $conn->insert('xmu_history_submission', [
        'cid' => 50, 'slot' => 1, 'source_id' => $index + 1,
        'probid' => $pid, 'rel_time' => $t, 'result' => $res,
    ]);
}
$replay = static fn(?float $limit) =>
    $boards->getPracticeScoreboard($contest, $virtual, $limit, $now, 103)['scoreboard'];
$stats = static fn(float $limit) => $boards->getVirtualProblemStats($contest, $virtual, $limit, $now)['problems'];
assertOk($stats(300.99)[501]['incorrect'][0]['count'] === 0 && $stats(301)[501]['incorrect'][0]['count'] === 1,
    '题卡统计不能包含同一时间段内尚未发生的历史提交');
assertOk($stats(360)[501]['correct'][0]['count'] === 1 && $stats(461)[501]['correct'][0]['count'] === 2,
    '打星队和历史选手的提交按同一条虚拟时间轴统计');
$hidden = $stats(14450)[502];
assertOk($hidden['correct'][16]['frozen'] && $hidden['correct'][16]['count'] === 2
    && $hidden['correct'][16] === $hidden['incorrect'][16], '封榜后的分时统计只显示总次数');
$shown = $stats(18000)[502];
assertOk(!$shown['correct'][16]['frozen'] && $shown['correct'][16]['count'] === 1
    && $shown['incorrect'][16]['count'] === 1, '结束后恢复分时统计的判定结果');
$early = $replay(300.99);
assertOk($early->getScores()[-1]->team->getName() === '0071' &&
    !$early->getMatrix()[-1][501]->numSubmissions, '未注册的选手只显示学号末 4 位，禁止显示未来提交');
$conn->insert('user', ['userid' => 207, 'username' => 'registered', 'name' => 'Alias']);
$conn->insert('xmu_person', ['userid' => 207, 'student_number' => 'test0071',
    'college' => '测试学院', 'full_name' => '测试选手', 'gender' => '其他']);
$wrong = $replay(301)->getMatrix()[-1][501];
assertOk($wrong->numSubmissions === 1 && !$wrong->isCorrect, '历史赛的编译错误计入尝试');
$ac = $replay(461);
assertOk($ac->getScores()[-1]->team->getName() === 'registered' &&
    $ac->getScores()[-1]->totalTime === 1661 && $ac->getMatrix()[-1][501]->isFirst,
    '动态匹配用户名，精确到秒计分，打星队不抢首解');
assertOk($ac->getScores()[104]->totalTime === 360 && $ac->getScores()[-1]->rank === 1,
    '同场打星选手按秒计分且不影响原排名');
$historyEdge = $replayData(14400);
assertOk($boards->getPracticeScoreboard($contest, $virtual, 14400, $now, 103, new Filter(categories: [7]))['xmuHistory'],
    '历史赛筛选后即使榜单为空也保留历史赛的时间单位');
assertOk(!$replay(14399.99)->getFreezeData()->showFrozen() && $historyEdge['scoreboard']->getFreezeData()->showFrozen()
    && $historyEdge['showPending'], '历史赛到点显示封榜提示和待定次数');
$frozen = $replay(14450);
assertOk($frozen->getMatrix()[-1][502]->numSubmissionsPending === 2 &&
    $frozen->getScores()[-1]->numPoints === 1, '封榜后对他人只显示待定次数');
$end = $replay(null);
assertOk(!$end->getFreezeData()->showFrozen() && $end->getScores()[-1]->numPoints === 2 && $end->getScores()[-1]->totalTime === 17311 &&
    $end->getMatrix()[-1][501]->numSubmissions === 2 && $end->getMatrix()[-1][502]->isFirst,
    '终榜解冻，忽略通过后的重复提交');
assertOk((int)$conn->fetchOne('SELECT COUNT(*) FROM rankcache') === 2, '历史回放不写正式排名缓存');

// 8. 历史源码与本地提交编号隔离。仅对已开放赛后训练的场次提供逐次记录。
$security = new class extends \Symfony\Bundle\SecurityBundle\Security {
    public ?User $user = null;
    public function __construct() {}
    public function getUser(): ?User { return $this->user; }
    public function isGranted(mixed $attributes, mixed $subject = null): bool
    {
        return $this->user !== null && $attributes === 'IS_AUTHENTICATED_FULLY';
    }
};
$history = new \App\Service\XmuHistory($conn, $security, $practice);
foreach ([1, 2, 3, 4] as $id) {
    $conn->insert('xmu_history_detail', [
        'cid' => 50, 'source_id' => $id, 'language' => 'C++', 'sourcecode' => $id === 3 ? '' : "<demo> $id",
        'score' => $id === 2 ? 100 : 0, 'tests' => $id === 2 ? '[{"verdict":"AC","time":1,"memory":320}]' : '[]',
    ]);
}
$blocked = static function () use ($history, $contest): bool {
    try {
        $history->homeSubmission($contest, 501, 2, true);
        return false;
    } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) {
    }
    try {
        $history->submission($contest, 501, 2);
    } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) {
        return $history->links($contest) === [] && $history->recordsSql([$contest]) === null;
    }
    return false;
};
assertOk($blocked(), '访客不能查看历史源码');
$security->user = $makeUser(203, $makeTeam(103, 'CurrVirtualA', $catSolo));
assertOk($blocked(), '同场虚拟参赛期间不能从赛后页面或直链查看源码');
$security->user = $makeUser(202, $makeTeam(102, 'PastVirtual', $catSolo));
assertOk($history->links($contest) === [-1 => [501 => 2, 502 => 4]], '跳转至首次通过或最后一次有详情的尝试');
$conn->update('user', ['teamid' => 102], ['userid' => 207]);
$records = $history->recordsSql([$contest]);
assertOk($records !== null && $history->recordsSql([]) === null, '只能列出开放场次的历史评测');
$rows = $conn->fetchAllAssociative("SELECT * FROM ($records) r WHERE teamid = 102 ORDER BY submittime DESC, submitid DESC");
assertOk(array_map('intval', array_column($rows, 'submitid')) === [4, 3, 2, 1]
    && (int)$rows[2]['history_cid'] === 50 && (int)$rows[2]['probid'] === 501
    && abs((float)$rows[2]['submittime'] - $cStart - 461) < 0.01
    && $rows[2]['result'] === 'correct' && $rows[2]['langid'] === 'cpp' && $rows[2]['lang_name'] === 'C++'
    && $rows[2]['team_name'] === 'registered' && !array_key_exists('student_number', $rows[2])
    && !array_key_exists('sourcecode', $rows[2]), '我的提交按原时间列出每次评测，保留语言、判定和用户名');
$conn->update('user', ['enabled' => 0], ['userid' => 207]);
$masked = $conn->fetchAssociative("SELECT * FROM ($records) r WHERE submitid = 2");
assertOk($masked['team_name'] === '0071' && $masked['teamid'] === null && $masked['login_name'] === null,
    '无匹配账号时仅展示末 4 位，不能通过末 4 位认领记录');
$hidden = $history->submission($contest, 501, 2);
assertOk($hidden['name'] === '0071' && $hidden['selected']['teamid'] === null
    && !array_key_exists('student_number', $hidden['selected']), '历史详情不能为未匹配选手生成主页链接');
$conn->update('user', ['enabled' => 1], ['userid' => 207]);
assertOk($history->userSubmissions($contest, $security->user) === [], 'Home 不列出同队其他账号的历史提交');
foreach ([false, true] as $download) {
    try {
        $history->homeSubmission($contest, 501, 2, $download);
        assertOk(false, '同队其他账号不能从 Home 打开或下载本人的历史提交');
    } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
    }
}
$security->user = $makeUser(207, $makeTeam(102, 'PastVirtual', $catSolo));
$homeRows = $history->userSubmissions($contest, $security->user);
assertOk(array_column($homeRows, 'has_source', 'source_id') === [4 => true, 3 => false, 2 => true, 1 => true]
    && array_column($homeRows, 'sourcecode') === [], 'Home 历史列表标记每次提交是否有源码，保留空源码记录且不返回源码');
$home = $history->homeSubmission($contest, 501, 2, false);
assertOk($home['language'] === 'C++' && $home['result'] === 'correct' && (int)$home['rel_time'] === 461
    && (int)$home['source_size'] === strlen('<demo> 2') && !array_key_exists('sourcecode', $home)
    && !array_key_exists('tests', $home), 'Home 弹窗保留原语言、赛时和判定，按需加载源码');
$file = $history->homeSubmission($contest, 501, 2, true);
assertOk($file['langid'] === 'cpp' && $file['sourcecode'] === '<demo> 2', '下载只读取本人指定的历史提交');
$security->user = $makeUser(202, $makeTeam(102, 'PastVirtual', $catSolo));
$detail = $history->submission($contest, 501, 2);
assertOk($detail['name'] === 'registered' && (int)$detail['selected']['teamid'] === 102
    && $detail['selected']['sourcecode'] === '<demo> 2'
    && $detail['selected']['tests'][0]['verdict'] === 'AC'
    && array_map('intval', array_column($detail['versions'], 'source_id')) === [1, 2, 3],
    '按同一选手和题目返回版本，保留通过后的提交');
$profile = static fn() => $practice->submitterProfiles([$hidden['selected']['teamid'], $detail['selected']['teamid']]);
assertOk(array_map('intval', $profile()) === [102], '只为已匹配的参赛者提供主页链接');
$conn->update('team_category', ['visible' => 0], ['categoryid' => 6]);
assertOk(!$profile(), '隐藏组别的提交者不链接主页');
$conn->update('team_category', ['visible' => 1], ['categoryid' => 6]);
$conn->update('team', ['enabled' => 0], ['teamid' => 102]);
assertOk(!$profile(), '停用队伍的提交者不链接主页');
$conn->update('team', ['enabled' => 1], ['teamid' => 102]);
try {
    $history->submission($contest, 502, 2);
    assertOk(false, '不能从其他题目读取提交');
} catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
}
$conn->executeStatement('UPDATE contest SET endtime = ? WHERE cid = 50', [$now + 60]);
assertOk($blocked(), '存在进行中的正式比赛时，普通用户不能查看历史源码');

echo "虚拟参赛、报名、时间轴、打星、封榜、终榜、历史源码及空场重置检查全部通过。\n";
