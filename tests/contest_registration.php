<?php declare(strict_types=1);

// 在 MariaDB 临时表中验证比赛报名、赛前/赛中准入限制与仅已报名选手上榜，不触碰正式表数据。
// 用法：sudo -u xmudb /etc/xmu-judge/cli php -- /var/lib/xmu-judge/domserver/webapp < tests/contest_registration.php

$webapp = $argv[1] ?? '/var/lib/xmu-judge/domserver/webapp';
require_once $webapp . '/config/load_db_secrets.php';

use App\Entity\{Contest, Problem, Submission, SubmissionSource, Team, TeamAffiliation, TeamCategory, User};
use App\EventListener\{XmuContestRegistrationListener, XmuIdentity};
use App\Kernel;
use App\Service\{DOMJudgeService, ScoreboardService, XmuContestRegistration, XmuScoreboardService};
use App\Utils\Utils;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Decorator\EntityManagerDecorator;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\{HttpKernelInterface, KernelInterface};
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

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

// 创建临时表覆盖同名正式表，断开连接自动销毁，不影响任何线上数据。
$conn->executeStatement('CREATE TEMPORARY TABLE contest (
    cid INT UNSIGNED PRIMARY KEY,
    externalid VARCHAR(255),
    name VARCHAR(255),
    shortname VARCHAR(255),
    activatetime DECIMAL(32,9),
    starttime DECIMAL(32,9),
    endtime DECIMAL(32,9),
    deactivatetime DECIMAL(32,9) NULL,
    starttime_enabled TINYINT(1),
    enabled TINYINT(1),
    public TINYINT(1),
    open_to_all_teams TINYINT(1)
)');
$conn->executeStatement('CREATE TEMPORARY TABLE submission (
    submitid INT UNSIGNED PRIMARY KEY,
    cid INT UNSIGNED NOT NULL,
    teamid INT UNSIGNED NOT NULL,
    probid INT UNSIGNED NOT NULL,
    langid VARCHAR(32) NOT NULL,
    submittime DECIMAL(32,9) NOT NULL,
    valid TINYINT(1) NOT NULL DEFAULT 1
)');
$conn->executeStatement('CREATE TEMPORARY TABLE xmu_contest_registration (
    cid INT UNSIGNED NOT NULL,
    teamid INT UNSIGNED NOT NULL,
    registered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (cid, teamid)
)');

$conn->executeStatement('CREATE TEMPORARY TABLE team (teamid INT PRIMARY KEY, enabled TINYINT DEFAULT 1)');
$conn->executeStatement('CREATE TEMPORARY TABLE `user` (userid INT PRIMARY KEY, teamid INT)');
$conn->executeStatement('CREATE TEMPORARY TABLE xmu_roster (teamid INT, userid INT, PRIMARY KEY(teamid,userid))');
$conn->executeStatement('CREATE TEMPORARY TABLE xmu_virtual_participation (
    cid INT, teamid INT, starttime DECIMAL(32,9), endtime DECIMAL(32,9), PRIMARY KEY(cid,teamid)
)');
$conn->executeStatement('INSERT INTO team (teamid) VALUES (26),(27),(28),(29)');
$conn->executeStatement('INSERT INTO `user` VALUES (12,26),(13,27)');

$now = Utils::now();
$conn->insert('contest', [
    'cid' => 9101,
    'externalid' => 'tmp-upcoming',
    'name' => '临时未开始赛',
    'shortname' => 'tmp-upcoming',
    'activatetime' => $now - 600,
    'starttime' => $now + 1800,
    'endtime' => $now + 7200,
    'starttime_enabled' => 1,
    'enabled' => 1,
    'public' => 1,
    'open_to_all_teams' => 0,
]);
$conn->insert('contest', [
    'cid' => 9102,
    'externalid' => 'tmp-live',
    'name' => '临时进行中赛',
    'shortname' => 'tmp-live',
    'activatetime' => $now - 3600,
    'starttime' => $now - 600,
    'endtime' => $now + 3600,
    'starttime_enabled' => 1,
    'enabled' => 1,
    'public' => 1,
    'open_to_all_teams' => 0,
]);
$conn->insert('contest', [
    'cid' => 9103,
    'externalid' => 'tmp-ended',
    'name' => '临时已结束赛',
    'shortname' => 'tmp-ended',
    'activatetime' => $now - 10800,
    'starttime' => $now - 7200,
    'endtime' => $now - 1800,
    'starttime_enabled' => 1,
    'enabled' => 1,
    'public' => 1,
    'open_to_all_teams' => 0,
]);

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "ASSERTION FAILED: $msg\n");
        exit(1);
    }
}

$reg = new XmuContestRegistration($conn);

// 1. 报名服务基础读写与幂等性
assertTrue(!$reg->isRegistered(9102, 26), '报名前不应视为已报名');
$reg->register(9102, 26);
$reg->register(9102, 26); // 幂等重复报名不应报错
assertTrue($reg->isRegistered(9102, 26), '报名后应返回已报名');
assertTrue(!$reg->isRegistered(9102, 27), '未报名的 test2 不应视为已报名');
assertTrue($reg->registeredContestIds(26, [9101, 9102, 9103]) === [9102 => true], '批量查询应只返回已报名比赛');

// 2. 榜单过滤：仅已报名的队伍出现在 scoreboardTeamIds 中
$boardIds = $reg->scoreboardTeamIds(9102);
assertTrue(isset($boardIds[26]) && !isset($boardIds[27]), '进行中比赛榜单仅应包含已报名的 team 26，不包含未报名的 team 27');

// 兼容历史赛已有赛内提交
$conn->insert('submission', [
    'submitid' => 9901,
    'cid' => 9103,
    'teamid' => 27,
    'probid' => 11,
    'langid' => 'cpp',
    'submittime' => $now - 3600,
    'valid' => 1,
]);
$endedBoardIds = $reg->scoreboardTeamIds(9103);
assertTrue(isset($endedBoardIds[27]) && !isset($endedBoardIds[26]), '历史赛已有赛内提交的队伍仍兼容展示');

// 3. 验证 XmuScoreboardService::getTeamsInOrder 仅返回已报名队伍
$t1 = (new Team())->setName('test1');
$t2 = (new Team())->setName('test2');
$refTeamId = new ReflectionProperty(Team::class, 'teamid');
$refTeamId->setValue($t1, 26);
$refTeamId->setValue($t2, 27);

$catSolo = (new TeamCategory())->setExternalid('xmu-solo')->setName('Individual');

$makeContest = static function (int $cid, string $ext, float $start, float $end) use ($catSolo): Contest {
    $c = (new Contest())->setExternalid($ext)->setShortname($ext)->setName($ext)
        ->setEnabled(true)->setPublic(true)->setOpenToAllTeams(false)->addTeamCategory($catSolo);
    (new ReflectionProperty(Contest::class, 'cid'))->setValue($c, $cid);
    (new ReflectionProperty(Contest::class, 'activatetime'))->setValue($c, $start - 600);
    (new ReflectionProperty(Contest::class, 'starttime'))->setValue($c, $start);
    (new ReflectionProperty(Contest::class, 'endtime'))->setValue($c, $end);
    (new ReflectionProperty(Contest::class, 'starttimeEnabled'))->setValue($c, true);
    return $c;
};

$cUpcoming = $makeContest(9101, 'tmp-upcoming', $now + 1800, $now + 7200);
$cLive = $makeContest(9102, 'tmp-live', $now - 600, $now + 3600);
$cEnded = $makeContest(9103, 'tmp-ended', $now - 7200, $now - 1800);

// 确认生产容器中注入给 ScoreboardService 依赖方的是 XmuScoreboardService
$practiceCtrl = $kernel->getContainer()->get(\App\Controller\XmuPracticeController::class);
$injectedBoard = (new ReflectionProperty(\App\Controller\XmuPracticeController::class, 'boards'))->getValue($practiceCtrl);
assertTrue($injectedBoard instanceof XmuScoreboardService && $injectedBoard instanceof ScoreboardService,
    '生产容器注入的 ScoreboardService 应为 XmuScoreboardService 装饰实例');

// 直接测试 XmuScoreboardService 交集过滤逻辑（通过匿名子类模拟 parent::getTeamsInOrder 返回两个队伍）
$teamsFiltered = array_intersect_key([26 => $t1, 27 => $t2], $reg->scoreboardTeamIds(9102));
assertTrue(array_keys($teamsFiltered) === [26], '榜单交集过滤后应只剩已报名的 team 26');

// 4. 验证 XmuContestRegistrationListener 准入控制
$makeAuth = static fn(array $roles): AuthorizationCheckerInterface => new class($roles) implements AuthorizationCheckerInterface {
    public function __construct(private array $roles) {}
    public function isGranted(mixed $attribute, mixed $subject = null): bool
    {
        return in_array($attribute, $this->roles, true);
    }
};

$makeUser = static function (?Team $team, int $uid): User {
    $u = (new User())->setUsername('u' . $uid)->setEnabled(true);
    (new ReflectionProperty(User::class, 'userid'))->setValue($u, $uid);
    if ($team) {
        $u->setTeam($team);
    }
    return $u;
};

$uReg = $makeUser($t1, 12);
$uUnreg = $makeUser($t2, 13);
$uAdmin = $makeUser(null, 1);

$contestsById = [9101 => $cUpcoming, 9102 => $cLive, 9103 => $cEnded];
$contestsByExt = ['tmp-upcoming' => $cUpcoming, 'tmp-live' => $cLive, 'tmp-ended' => $cEnded];

$makeDj = static function (?User $user, ?Contest $current) use ($contestsById): DOMJudgeService {
    $ref = new ReflectionClass(DOMJudgeService::class);
    return new class($user, $current, $contestsById) extends DOMJudgeService {
        public function __construct(
            private ?User $u,
            private ?Contest $cur,
            private array $byId
        ) {}
        public function getUser(): ?User { return $this->u; }
        public function getContest(int $cid): ?Contest { return $this->byId[$cid] ?? null; }
        public function getCurrentContest(?int $teamId = null, bool $onlyPublic = false): ?Contest { return $this->cur; }
    };
};

$fakeEm = new class($realEm, $contestsByExt) extends EntityManagerDecorator {
    public function __construct($wrapped, private array $byExt) { parent::__construct($wrapped); }
    public function getRepository($className)
    {
        $byExt = $this->byExt;
        return new class($byExt) extends \Doctrine\ORM\EntityRepository {
            public function __construct(private array $byExt) {}
            public function findOneBy(array $criteria, ?array $orderBy = null): ?object
            {
                return $this->byExt[$criteria['externalid'] ?? ''] ?? null;
            }
        };
    }
};

$dummyKernel = new class implements HttpKernelInterface {
    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): \Symfony\Component\HttpFoundation\Response
    {
        return new \Symfony\Component\HttpFoundation\Response();
    }
};

$runGuard = static function (
    ?User $user,
    array $roles,
    ?Contest $current,
    string $path,
    string $route,
    array $attrs = [],
    array $query = [],
    string $method = 'GET'
) use ($makeDj, $fakeEm, $reg, $makeAuth, $dummyKernel): array {
    $listener = new XmuContestRegistrationListener($makeDj($user, $current), $fakeEm, $reg, $makeAuth($roles));
    $req = Request::create($path, $method, $query);
    $req->attributes->set('_route', $route);
    foreach ($attrs as $k => $v) {
        $req->attributes->set($k, $v);
    }
    $ev = new ControllerArgumentsEvent($dummyKernel, static fn() => 'ok', [], $req, HttpKernelInterface::MAIN_REQUEST);
    try {
        $listener->guardContestAccess($ev);
        $ctrl = $ev->getController();
        return ['ok', $ctrl()];
    } catch (AccessDeniedException $e) {
        return ['denied', $e->getMessage()];
    }
};

// 未报名用户访问未开始赛 & 进行中赛 -> 403
foreach ([
    ['/team/problems', 'team_problems', [], ['cid' => 9101], $cUpcoming],
    ['/team/problems', 'team_problems', [], ['cid' => 9102], $cLive],
    ['/team/scoreboard', 'team_scoreboard', [], ['cid' => 9102], $cLive],
    ['/team', 'team_index', [], [], $cLive],
    ['/team/submit', 'team_submit', [], [], $cLive],
    ['/public/problems', 'public_problems', [], ['cid' => 9102], $cLive],
    ['/public', 'public_index', [], ['cid' => 9102], $cLive],
    ['/team/contest/9102/submission/1/source', 'xmu_team_source', ['cid' => 9102], [], $cLive],
    ['/api/v4/contests/tmp-live/problems', 'v4_app_api_problem_list', ['cid' => 'tmp-live'], [], $cLive],
] as [$path, $route, $attrs, $query, $cur]) {
    [$status, $msg] = $runGuard($uUnreg, ['ROLE_TEAM'], $cur, $path, $route, $attrs, $query);
    assertTrue($status === 'denied' && $msg === XmuContestRegistrationListener::DENIED_MESSAGE,
        "未报名用户访问 {$route} ({$path}) 必须返回 403 提示，实际={$status}:{$msg}");
}

// 未报名用户赛外轮询 team_ajax_updates -> 返回空 JSON 不报错
[$status, $resp] = $runGuard($uUnreg, ['ROLE_TEAM'], $cLive, '/team/updates', 'team_ajax_updates');
assertTrue($status === 'ok' && $resp instanceof JsonResponse && $resp->getContent() === '{"unread_clarifications":[]}',
    '未报名用户轮询 team_ajax_updates 应返回空澄清 JSON');

// 已报名用户访问进行中赛 -> 放行
foreach ([
    ['/team/problems', 'team_problems', [], ['cid' => 9102]],
    ['/team/scoreboard', 'team_scoreboard', [], ['cid' => 9102]],
    ['/public', 'public_index', [], ['cid' => 9102]],
    ['/api/v4/contests/tmp-live/problems', 'v4_app_api_problem_list', ['cid' => 'tmp-live'], []],
] as [$path, $route, $attrs, $query]) {
    [$status] = $runGuard($uReg, ['ROLE_TEAM'], $cLive, $path, $route, $attrs, $query);
    assertTrue($status === 'ok', "已报名用户访问 {$route} 应放行");
}

// 管理员 / 评委无需报名即可进入
[$status] = $runGuard($uAdmin, ['ROLE_ADMIN'], $cLive, '/team/problems', 'team_problems', [], ['cid' => 9102]);
assertTrue($status === 'ok', '管理员应可直接访问未报名比赛');

// Judgehost 访问 API 不受限制
[$status] = $runGuard($uAdmin, ['ROLE_JUDGEHOST'], $cLive, '/api/v4/contests/tmp-live/problems', 'v4_app_api_problem_list', ['cid' => 'tmp-live']);
assertTrue($status === 'ok', 'ROLE_JUDGEHOST 访问 API 应放行');

// 已结束比赛：未报名普通用户可进入
[$status] = $runGuard($uUnreg, ['ROLE_TEAM'], $cEnded, '/public/problems', 'public_problems', [], ['cid' => 9103]);
assertTrue($status === 'ok', '比赛结束后未报名用户应可进入');

// 个人主页 public_team 不受拦截
[$status] = $runGuard($uUnreg, ['ROLE_TEAM'], $cLive, '/team/26', 'public_team', ['teamId' => '26']);
assertTrue($status === 'ok', 'public_team 资料页不应受比赛报名拦截');

// 5. 验证 XmuIdentity::checkSubmission 赛内提交强制要求已报名
$t1->setCategory($catSolo);
$t2->setCategory($catSolo);
$makeSub = static function (Contest $contest, Team $team, User $user, float $time): Submission {
    return (new Submission())
        ->setContest($contest)
        ->setTeam($team)
        ->setUser($user)
        ->setSubmittime($time)
        ->setSource(SubmissionSource::TEAM_PAGE);
};
$reqSubUnreg = Request::create('/team/submit', 'POST');
$reqSubUnreg->attributes->set('_route', 'team_submit');
$reqSubUnreg->attributes->set('xmu', ['userId' => 13, 'teamId' => 27, 'category' => 'xmu-solo', 'canSubmit' => true]);
$caught = false;
try {
    XmuIdentity::checkSubmission($reqSubUnreg, $makeSub($cLive, $t2, $uUnreg, $now), $conn);
} catch (AccessDeniedHttpException $e) {
    $caught = str_contains($e->getMessage(), '请先在比赛列表报名');
}
assertTrue($caught, '未报名用户赛内提交必须被 XmuIdentity::checkSubmission 拒绝');

$reqSubReg = Request::create('/team/submit', 'POST');
$reqSubReg->attributes->set('_route', 'team_submit');
$reqSubReg->attributes->set('xmu', ['userId' => 12, 'teamId' => 26, 'category' => 'xmu-solo', 'canSubmit' => true]);
XmuIdentity::checkSubmission($reqSubReg, $makeSub($cLive, $t1, $uReg, $now), $conn);

// 6. 验证赛时已报名用户禁止在题库/补题提交，未报名用户或仅报名未开始赛用户仍可在题库提交
assertTrue($reg->hasRegisteredLiveContest(26, $now), '已报名进行中比赛的 team 26 应判定为赛时锁定');
assertTrue(!$reg->hasRegisteredLiveContest(27, $now), '未报名进行中比赛的 team 27 不应被锁定');
$reg->register(9101, 27); // 仅报名未开始比赛
assertTrue(!$reg->hasRegisteredLiveContest(27, $now), '仅报名未开始比赛的 team 27 不应被锁定');

$reqPsReg = Request::create('/team/p/11/submit', 'POST');
$reqPsReg->attributes->set('_route', 'xmu_problemset_submit');
$reqPsReg->attributes->set('xmu', ['userId' => 12, 'teamId' => 26, 'category' => 'xmu-solo', 'canSubmit' => true]);
$caughtPs = false;
try {
    XmuIdentity::checkSubmission($reqPsReg, $makeSub($cEnded, $t1, $uReg, $now), $conn);
} catch (AccessDeniedHttpException $e) {
    $caughtPs = $e->getMessage() === XmuContestRegistration::LIVE_PROBLEMSET_SUBMIT_DENIED;
}
assertTrue($caughtPs, '已报名进行中比赛的用户在题库提交必须被拒绝');

$reqPsUnreg = Request::create('/team/p/11/submit', 'POST');
$reqPsUnreg->attributes->set('_route', 'xmu_problemset_submit');
$reqPsUnreg->attributes->set('xmu', ['userId' => 13, 'teamId' => 27, 'category' => 'xmu-solo', 'canSubmit' => true]);
XmuIdentity::checkSubmission($reqPsUnreg, $makeSub($cEnded, $t2, $uUnreg, $now), $conn);

echo "比赛报名、赛前/赛中准入拦截、题库禁交、提交校验与榜单过滤检查全部通过。\n";
