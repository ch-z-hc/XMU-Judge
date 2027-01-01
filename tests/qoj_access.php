<?php declare(strict_types=1);

// 临时表仅在本次 MariaDB 连接内生效，断开后自动清理，不影响线上数据。
// 用法：sudo -u xmudb /etc/xmu-judge/cli php -- /var/lib/xmu-judge/domserver/webapp < tests/qoj_access.php
use App\Command\XmuQojCommand;
use App\Controller\XmuQojController;
use App\Entity\User;
use App\Service\{XmuBuildJobs, XmuContestCheck, XmuPractice, XmuProblemArchive, XmuQojDesktop, XmuQojJobs};
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\{Request, Response, Session\Session, Session\Storage\MockArraySessionStorage};
use Symfony\Component\Security\Core\Authentication\Token\{Storage\TokenStorage, UsernamePasswordToken};
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};

$webapp = $argv[1] ?? throw new RuntimeException('请指定 DOMserver 的 webapp 目录。');
require_once $webapp . '/vendor/autoload.php';

function expect(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$socket = getenv('MYSQL_UNIX_PORT') ?: '/run/xmu-judge-db/mysql.sock';
$dbUser = trim((string)(getenv('USER') ?: (function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '') : '')));
$db = DriverManager::getConnection([
    'driver' => 'pdo_mysql',
    'dbname' => 'domjudge',
    'charset' => 'utf8mb4',
    'unix_socket' => $socket,
    'user' => $dbUser,
]);

foreach (['role', 'team_category', 'team', 'user', 'userrole', 'contest', 'problem', 'contestproblem', 'xmu_problem_author',
          'xmu_problem_deleted', 'xmu_qoj_job', 'xmu_qoj_worker', 'xmu_qoj_web'] as $table) {
    $db->executeStatement("CREATE TEMPORARY TABLE test_qoj_schema_$table LIKE $table");
    $db->executeStatement("CREATE TEMPORARY TABLE $table LIKE test_qoj_schema_$table");
}

// 构造各类账号角色与组别。
$db->executeStatement("INSERT INTO role (roleid, role, description) VALUES
    (1, 'admin', 'Admin'),
    (2, 'jury', 'Jury'),
    (3, 'team', 'Team'),
    (4, 'judgehost', 'Judgehost'),
    (5, 'balloon', 'Balloon')");

$db->executeStatement("INSERT INTO team_category (categoryid, externalid, name, sortorder, visible) VALUES
    (1, 'xmu-solo', 'Individual', 1, 1),
    (2, 'xmu-team', 'Team', 2, 1)");

$db->executeStatement("INSERT INTO team (teamid, externalid, name, categoryid, enabled) VALUES
    (10, 'solo-a', 'SoloA', 1, 1),
    (11, 'solo-b', 'SoloB', 1, 1),
    (12, 'solo-dis', 'SoloDisTeam', 1, 0),
    (13, 'team-shared', 'TeamShared', 2, 1)");

$db->executeStatement("INSERT INTO user (userid, username, name, enabled, teamid) VALUES
    (1, 'admin', 'Admin', 1, NULL),
    (2, 'jury', 'Jury', 1, NULL),
    (3, 'alice', 'Alice', 1, 10),
    (4, 'bob', 'Bob', 1, 11),
    (5, 'disabled_user', 'Disabled', 0, 10),
    (6, 'disabled_team_user', 'DisabledTeam', 1, 12),
    (7, 'shared_team', 'SharedTeam', 1, 13),
    (8, 'judgehost_svc', 'Judgehost', 1, NULL),
    (9, 'balloon_staff', 'Balloon', 1, NULL),
    (10, 'no_role', 'NoRole', 1, 10),
    (11, 'disabled_admin', 'DisabledAdmin', 0, NULL)");

$db->executeStatement("INSERT INTO userrole (userid, roleid) VALUES
    (1, 1),
    (2, 2),
    (3, 3),
    (4, 3),
    (5, 3),
    (6, 3),
    (7, 3),
    (8, 4),
    (9, 5),
    (11, 1)");

$db->executeStatement("INSERT INTO xmu_qoj_worker (id, heartbeat, status) VALUES (1, NOW(), '造题服务在线')");

// 使用不存在的桌面套接字，避免触碰线上 desktop 服务。
putenv('XMU_QOJ_DESKTOP_SOCKET=/tmp/xmu-qoj-test-nonexistent-' . getmypid() . '.sock');

$desktop = new XmuQojDesktop($db);
$jobs = new XmuQojJobs($db, $desktop);

// 1. 权限矩阵检查（XmuQojJobs::authorized）
expect($jobs->authorized(1) === true, '启用的管理员应允许使用 QOJ 导入');
expect($jobs->authorized(2) === true, '启用的评委应允许使用 QOJ 导入');
expect($jobs->authorized(3) === true, '启用的个人用户 Alice 应允许使用 QOJ 导入');
expect($jobs->authorized(4) === true, '启用的个人用户 Bob 应允许使用 QOJ 导入');
expect($jobs->authorized(5) === false, '禁用用户不得使用 QOJ 导入');
expect($jobs->authorized(6) === false, '队伍被禁用的用户不得使用 QOJ 导入');
expect($jobs->authorized(7) === false, '团队赛共享账号 (xmu-team) 不得使用 QOJ 导入');
expect($jobs->authorized(8) === false, 'judgehost 账号不得使用 QOJ 导入');
expect($jobs->authorized(9) === false, '仅气球/非题库权限账号不得使用 QOJ 导入');
expect($jobs->authorized(10) === false, '无角色账号不得使用 QOJ 导入');
expect($jobs->authorized(11) === false, '禁用的管理员不得使用 QOJ 导入');
expect($jobs->authorized(99999) === false, '不存在的账号不得使用 QOJ 导入');
$db->executeStatement('INSERT INTO userrole (userid, roleid) VALUES (7, 1), (8, 2)');
expect(!$jobs->authorized(7) && !$jobs->authorized(8), '有额外角色的共享队伍、评测机也不能代为导入');

// 2. 跨用户任务隔离与操作保护
$addedA = $jobs->enqueue(3, ['problem/101', 'problem/102']);
expect($addedA === 2, 'Alice 应成功入队 2 项任务');
$listA = $jobs->listing(3, 1);
$listB = $jobs->listing(4, 1);
expect(count($listA['jobs']) === 2 && $listA['active'] === 2, 'Alice 应看到自己的 2 项任务');
expect(count($listB['jobs']) === 0 && $listB['active'] === 0, 'Bob 不得看到 Alice 的任何任务');
expect($listB['workerState'] === 'online', '导入服务应为在线状态');
$db->executeStatement('UPDATE xmu_qoj_worker SET status = ? WHERE id = 1', [XmuQojJobs::PAUSED_STATUS]);
expect($jobs->listing(4, 1)['workerState'] === 'paused', '无任务时也要提示赛中暂停');
$db->executeStatement('UPDATE xmu_qoj_worker SET heartbeat = NOW() - INTERVAL 1 MINUTE WHERE id = 1');
expect($jobs->listing(3, 1)['workerState'] === 'offline', '心跳过期时不能继续显示赛中暂停');
$db->executeStatement("UPDATE xmu_qoj_worker SET heartbeat = NOW(), status = '造题服务在线' WHERE id = 1");

$aliceJob1 = (int)$listA['jobs'][0]['id'];
$aliceJob2 = (int)$listA['jobs'][1]['id'];

// Bob 尝试取消 Alice 的任务：必须被拒绝且不影响 Alice 的任务状态
$deniedCancel = false;
try {
    $jobs->change(4, $aliceJob1, true);
} catch (DomainException) {
    $deniedCancel = true;
}
expect($deniedCancel, 'Bob 取消 Alice 的任务必须抛出异常');
expect($db->fetchOne('SELECT state FROM xmu_qoj_job WHERE id=?', [$aliceJob1]) === 'queued', 'Alice 的任务状态不得被 Bob 修改');

// Alice 取消自己的任务：应成功
$jobs->change(3, $aliceJob1, true);
expect($db->fetchOne('SELECT state FROM xmu_qoj_job WHERE id=?', [$aliceJob1]) === 'cancelled', 'Alice 应能取消自己的任务');

// Bob 尝试重试 Alice 已取消的任务：必须被拒绝且不影响 Alice
$deniedRetry = false;
try {
    $jobs->change(4, $aliceJob1, false);
} catch (DomainException) {
    $deniedRetry = true;
}
expect($deniedRetry, 'Bob 重试 Alice 的任务必须抛出异常');
expect($db->fetchOne('SELECT state FROM xmu_qoj_job WHERE id=?', [$aliceJob1]) === 'cancelled', 'Alice 已取消任务不得被 Bob 重试');

// Alice 重试自己的任务：应成功回到 queued
$jobs->change(3, $aliceJob1, false);
expect($db->fetchOne('SELECT state FROM xmu_qoj_job WHERE id=?', [$aliceJob1]) === 'queued', 'Alice 应能重试自己的任务');

// 禁用用户无法入队或重试
$deniedDisabled = false;
try {
    $jobs->enqueue(5, ['problem/103']);
} catch (DomainException) {
    $deniedDisabled = true;
}
expect($deniedDisabled, '禁用用户调用 enqueue 必须被拒绝');

// 跨用户借用他人 account_version 必须失败
$db->insert('xmu_qoj_web', [
    'userid' => 3,
    'version' => 'w' . str_repeat('a', 31),
    'tag' => str_repeat('b', 64),
    'hint' => 'a***z',
    'expires_at' => date('Y-m-d H:i:s', time() + 3600),
]);
$deniedForeignVersion = false;
try {
    $jobs->enqueue(4, ['problem/104'], null, null, 'w' . str_repeat('a', 31));
} catch (DomainException) {
    $deniedForeignVersion = true;
}
expect($deniedForeignVersion, 'Bob 不得使用 Alice 的 QOJ 网页绑定版本');

// 3. 来源校验（防 SSRF & 限额）
foreach ([
    'http://qoj.ac/problem/1',
    'https://evil.example/problem/1',
    'https://qoj.ac/problem/1?foo=bar',
    'file:///etc/passwd',
    '',
    implode("\n", range(1, 31)),
] as $badSource) {
    $rejected = false;
    try {
        XmuQojJobs::sources($badSource);
    } catch (DomainException) {
        $rejected = true;
    }
    expect($rejected, '非法来源必须被拒绝: ' . $badSource);
}
expect(
    XmuQojJobs::sources("123\nhttps://qoj.ac/problem/456\nhttps://qoj.ac/contest/78/") === ['problem/123', 'problem/456', 'contest/78'],
    '合法 QOJ 来源解析结果不正确'
);

// 4. 控制器鉴权与赛中隔离验证保护（XmuQojController）
$makeController = static function (?int $uid, array $roles): XmuQojController {
    $user = null;
    if ($uid !== null) {
        $user = new User();
        (new ReflectionProperty(User::class, 'userid'))->setValue($user, $uid);
        $user->setUsername('u' . $uid);
    }
    $storage = new TokenStorage();
    if ($user !== null) {
        $storage->setToken(new UsernamePasswordToken($user, 'main', $roles));
    }
    $auth = new class($roles, $user !== null) implements AuthorizationCheckerInterface {
        public function __construct(private readonly array $roles, private readonly bool $loggedIn) {}
        public function isGranted(mixed $attribute, mixed $subject = null): bool
        {
            if ($attribute === 'IS_AUTHENTICATED_FULLY') {
                return $this->loggedIn;
            }
            return in_array($attribute, $this->roles, true);
        }
    };
    $csrf = new class implements CsrfTokenManagerInterface {
        public function getToken(string $tokenId): CsrfToken { return new CsrfToken($tokenId, 'ok'); }
        public function refreshToken(string $tokenId): CsrfToken { return new CsrfToken($tokenId, 'ok'); }
        public function removeToken(string $tokenId): ?string { return null; }
        public function isTokenValid(CsrfToken $token): bool { return $token->getValue() === 'ok'; }
    };
    $twig = new class {
        public function render(string $view, array $params = []): string
        {
            return json_encode(['view' => $view, 'jobs' => count($params['jobs'] ?? [])], JSON_THROW_ON_ERROR);
        }
    };
    $container = new Container();
    $container->set('security.token_storage', $storage);
    $container->set('security.authorization_checker', $auth);
    $container->set('security.csrf.token_manager', $csrf);
    $container->set('twig', $twig);
    $request = Request::create('/p/qoj');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $stack = new \Symfony\Component\HttpFoundation\RequestStack();
    $stack->push($request);
    $container->set('request_stack', $stack);
    $container->set('router', new class {
        public function generate(string $route): string { return '/p/qoj'; }
    });
    $controller = new XmuQojController();
    $controller->setContainer($container);
    return $controller;
};

// 未登录访客访问 index 与 session 必须抛出 AccessDeniedException
$guestCtrl = $makeController(null, []);
foreach (['index', 'session'] as $method) {
    $denied = false;
    try {
        if ($method === 'index') {
            $guestCtrl->index(Request::create('https://xmuxcpc.cn/p/qoj', 'GET'), $jobs);
        } else {
            $req = Request::create('https://xmuxcpc.cn/p/qoj/session', 'POST', ['_token' => 'ok', 'action' => 'start']);
            $req->setSession(new Session(new MockArraySessionStorage()));
            $practice = (new ReflectionClass(XmuPractice::class))->newInstanceWithoutConstructor();
            $guestCtrl->session($req, $jobs, $desktop, $practice);
        }
    } catch (AccessDeniedException) {
        $denied = true;
    }
    expect($denied, "未登录访客调用 $method 必须被拒绝");
}

// 禁用用户 / 队伍账号访问 index 必须被拒绝
foreach ([5, 6, 7, 8, 9] as $blockedUid) {
    $ctrl = $makeController($blockedUid, ['ROLE_TEAM']);
    $denied = false;
    try {
        $ctrl->index(Request::create('https://xmuxcpc.cn/p/qoj', 'GET'), $jobs);
    } catch (AccessDeniedException) {
        $denied = true;
    }
    expect($denied, "无权限账号 #$blockedUid 访问 QOJ 导入页必须被拒绝");
}

// 启用个人用户 Alice / Bob 可正常访问 index 与 progress 局部刷新，且数据严格隔离
$aliceCtrl = $makeController(3, ['ROLE_TEAM']);
$bobCtrl = $makeController(4, ['ROLE_TEAM']);
try {
    $makeController(3, ['ROLE_TEAM', 'IS_IMPERSONATOR'])->index(Request::create('/p/qoj'), $jobs);
    throw new RuntimeException('代登录期间不应访问个人 QOJ 任务');
} catch (AccessDeniedException) {
}
$resA = $aliceCtrl->index(Request::create('https://xmuxcpc.cn/p/qoj?progress=1', 'GET'), $jobs);
$resB = $bobCtrl->index(Request::create('https://xmuxcpc.cn/p/qoj?progress=1', 'GET'), $jobs);
expect($resA->getStatusCode() === 200 && json_decode((string)$resA->getContent(), true)['jobs'] === 2, 'Alice 进度接口应返回自己的 2 项任务');
expect($resB->getStatusCode() === 200 && json_decode((string)$resB->getContent(), true)['jobs'] === 0, 'Bob 进度接口应返回 0 项任务');

// 单次匿名导入只影响新任务。无法连接验证服务时仍应成功，保留已有的绑定与排队任务。
$version = 'w' . str_repeat('a', 31);
$db->update('xmu_qoj_job', ['account_version' => $version], ['id' => $aliceJob1]);
$aliceCtrl->index(Request::create('/p/qoj', 'POST', ['_token' => 'ok', 'sources' => '301']), $jobs);
expect(!$db->fetchOne("SELECT 1 FROM xmu_qoj_job WHERE source='problem/301'"), '未确认时不得添加任务');
$res = $aliceCtrl->index(Request::create('/p/qoj', 'POST', [
    '_token' => 'ok', 'sources' => '301', 'account_version' => '', 'confirm_ai' => '1',
]), $jobs);
expect($res->getStatusCode() === 303 &&
    $db->fetchOne("SELECT account_version FROM xmu_qoj_job WHERE userid=3 AND source='problem/301'") === null,
    '匿名导入不得使用已绑定账号');
expect($db->fetchOne('SELECT version FROM xmu_qoj_web WHERE userid=3') === $version &&
    $db->fetchOne("SELECT account_version FROM xmu_qoj_job WHERE id=? AND state='queued'", [$aliceJob1]) === $version,
    '切换到匿名导入不得解绑或修改已有任务');
$jobs->enqueue(3, ['problem/302'], '{"sample":1}', version: $version);
expect($db->fetchOne("SELECT account_version FROM xmu_qoj_job WHERE userid=3 AND source='problem/302'") === null,
    '本地文件应优先使用上传内容');
$retryId = (int)$db->fetchOne("SELECT id FROM xmu_qoj_job WHERE userid=3 AND source='problem/302'");
$request = ['_token' => 'ok', 'action' => 'cancel', 'id' => $retryId];
expect($aliceCtrl->index(Request::create('/p/qoj', 'POST', $request), $jobs)->isRedirect(), '取消任务不应要求发送确认');
$request['action'] = 'retry';
$aliceCtrl->index(Request::create('/p/qoj', 'POST', $request), $jobs);
expect($db->fetchOne('SELECT state FROM xmu_qoj_job WHERE id=?', [$retryId]) === 'cancelled', '重试必须重新确认');
expect($aliceCtrl->index(Request::create('/p/qoj', 'POST', $request + ['confirm_ai' => '1']), $jobs)->isRedirect()
    && $db->fetchOne('SELECT state FROM xmu_qoj_job WHERE id=?', [$retryId]) === 'queued', '本人确认后应能正常重试');

// 赛中限制：存在正在进行的启用比赛时，普通用户不得开启隔离浏览器，评委不受限制
$now = microtime(true);
$db->executeStatement(
    "INSERT INTO contest (cid, externalid, shortname, name, activatetime, starttime, endtime, activatetime_string, starttime_string, endtime_string, enabled, starttime_enabled, public)
     VALUES (50, 'live50', 'live50', '进行中比赛', ?, ?, ?, '-1:00:00', '2026-01-01', '+5:00:00', 1, 1, 1)",
    [$now - 3600, $now - 600, $now + 3600]
);
$emStub = new class($db) extends \Doctrine\ORM\Decorator\EntityManagerDecorator {
    public function __construct(private readonly \Doctrine\DBAL\Connection $conn) {}
    public function getConnection(): \Doctrine\DBAL\Connection { return $this->conn; }
};
$practice = (new ReflectionClass(XmuPractice::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(XmuPractice::class, 'em'))->setValue($practice, $emStub);

$liveReq = Request::create('https://xmuxcpc.cn/p/qoj/session', 'POST', ['_token' => 'ok', 'action' => 'start']);
$liveReq->setSession(new Session(new MockArraySessionStorage()));
$liveResp = $aliceCtrl->session($liveReq, $jobs, $desktop, $practice);
$liveBody = json_decode((string)$liveResp->getContent(), true);
expect($liveResp->getStatusCode() === 422 && str_contains((string)($liveBody['error'] ?? ''), '比赛进行期间'), '赛中普通用户启动隔离浏览器必须被拒绝');

$adminCtrl = $makeController(1, ['ROLE_ADMIN', 'ROLE_JURY']);
$adminResp = $adminCtrl->session($liveReq, $jobs, $desktop, $practice);
$adminBody = json_decode((string)$adminResp->getContent(), true);
expect(!str_contains((string)($adminBody['error'] ?? ''), '比赛进行期间'), '赛中评委/管理员不应被普通用户赛中提示拦截');

// 5. 赛时暂停与按发起人轮转调度。
$jobs->enqueue(4, ['problem/201']);
$cmd = new XmuQojCommand(
    $db,
    $emStub,
    (new ReflectionClass(XmuProblemArchive::class))->newInstanceWithoutConstructor(),
    $jobs,
    $desktop,
    (new ReflectionClass(XmuBuildJobs::class))->newInstanceWithoutConstructor(),
);
expect(XmuContestCheck::shouldPauseProblemJobs($db), '正式赛进行中应暂停造题');
$db->executeStatement('UPDATE contest SET starttime_enabled = 0 WHERE cid = 50');
expect(!XmuContestCheck::shouldPauseProblemJobs($db), '推迟开赛时不应按原定时间暂停造题');
$db->executeStatement('UPDATE contest SET starttime_enabled = 1, enabled = 0 WHERE cid = 50');
expect(!XmuContestCheck::shouldPauseProblemJobs($db), '停用比赛不应暂停造题');
$db->executeStatement('UPDATE contest SET enabled = 1, endtime = UNIX_TIMESTAMP() WHERE cid = 50');
expect(!XmuContestCheck::shouldPauseProblemJobs($db), '比赛结束后应立即恢复造题');
$db->executeStatement('UPDATE contest SET starttime = UNIX_TIMESTAMP()+60, endtime = UNIX_TIMESTAMP()+120 WHERE cid = 50');
expect(!XmuContestCheck::shouldPauseProblemJobs($db), '比赛开始前不应暂停造题');

$nextJob = new ReflectionMethod(XmuQojCommand::class, 'nextJob');
$first = $nextJob->invoke($cmd, 0);
expect($first !== false && (int)$first['userid'] === 3, '首次领取应按最早任务选中 Alice');
$second = $nextJob->invoke($cmd, 3);
expect($second !== false && (int)$second['userid'] === 4, 'Alice 执行后应轮转到 Bob，避免长队列饥饿');
$third = $nextJob->invoke($cmd, 4);
expect($third !== false && (int)$third['userid'] === 3, 'Bob 执行后应回到 Alice');

// 完成记录保留原结果。题库状态变化时任务的 updated_at 不会变，轮询也必须更新入口。
$db->insert('problem', ['probid' => 27, 'name' => '导入题', 'timelimit' => 1, 'types' => 1]);
$db->insert('xmu_problem_author', ['probid' => 27, 'userid' => 3]);
$db->insert('xmu_qoj_job', ['userid' => 3, 'source' => 'problem/402', 'probid' => 27, 'state' => 'done',
    'stage' => '已在题库', 'percent' => 100, 'detail' => '本地统计', 'title' => '导入题',
    'history' => '[{"time":"10:00","stage":"已验证","detail":"共 20 组"}]']);
$done = (int)$db->lastInsertId();
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader($webapp . '/templates'), ['strict_variables' => true]);
$twig->addFunction(new Twig\TwigFunction('path', static fn($route, $params = []) => '/p/' . ($params['pid'] ?? 'qoj')));
$twig->addFunction(new Twig\TwigFunction('csrf_token', static fn() => 'ok'));
$result = static function () use ($jobs, $twig, $done): array {
    $params = $jobs->listing(3, 1);
    $html = $twig->render('xmu/problemset/_qoj_jobs.html.twig', $params + ['partial' => true]);
    expect((bool)preg_match('~<tr id="job-' . $done . '" data-revision="([^"]+)"[^>]*>(.*?)</tr>~s', $html, $row),
        '任务列表缺少已完成的导入记录');
    return [$row[1], $row[2], array_column($params['jobs'], 'probid', 'id')[$done]];
};
[$before, $linked, $visible] = $result();
$db->insert('contestproblem', ['cid' => 33, 'probid' => 27, 'shortname' => 'K', 'lazy_eval_results' => 0]);
[$assigned, $bound, $number] = $result();
expect($number === null && $assigned !== $before && str_contains($bound, '已加入比赛') && !str_contains($bound, '/p/27'),
    '组题后导入记录应保留状态，停止提供私题编号和链接');
$db->delete('contestproblem', ['probid' => 27]);
expect($result() === [$before, $linked, $visible], '退出最后一场比赛后导入记录应恢复私题入口');
$db->insert('xmu_problem_deleted', ['probid' => 27]);
[$after, $deleted, $hidden] = $result();
expect($visible === 27 && str_contains($linked, '查看 #27'), '已导入的私有题缺少查看入口');
expect($hidden === null && $before !== $after && str_contains($deleted, '已删除') && !str_contains($deleted, '/p/27')
    && !str_contains($deleted, '<form') && str_contains($deleted, '共 20 组') && str_contains($deleted, '本地统计'),
    '从题库移除后，轮询应收起失效链接并保留过程和统计');
expect($db->fetchOne('SELECT probid FROM xmu_qoj_job WHERE id=?', [$done]) === 27, '读取记录不应删除原关联');
expect($jobs->enqueue(3, ['problem/402', 'problem/402']) === 1 && $jobs->enqueue(3, ['problem/402']) === 0
    && $jobs->enqueue(4, ['problem/402']) === 1, '同一来源应能新建任务，按发起人和未完成状态去重');
try {
    $jobs->change(3, $done, false);
    throw new RuntimeException('不应将已完成的旧任务重置为新任务');
} catch (DomainException) {
}
expect($db->fetchOne('SELECT state FROM xmu_qoj_job WHERE id=?', [$done]) === 'done', '重新导入覆盖了旧记录');
// 临时表不复制外键，显式模拟 ON DELETE SET NULL。
$db->delete('xmu_problem_deleted', ['probid' => 27]);
$db->update('xmu_problem_author', ['userid' => 4], ['probid' => 27]);
expect($result()[2] === null, '旧记录不应链接到其他用户的私有题');
$db->delete('xmu_problem_author', ['probid' => 27]);
$db->delete('problem', ['probid' => 27]);
$db->update('xmu_qoj_job', ['probid' => null], ['id' => $done]);
[$removed, $former, $formerId] = $result();
expect($removed !== $before && $formerId === null && str_contains($former, '已删除') && !str_contains($former, '/p/27'),
    '物理删除后轮询仍指向已删除题目');

// 验题草稿从同一发起人的私有构建记录取得，只沿用最终打包的生成参数。
$store = sys_get_temp_dir() . '/xmu-qoj-draft-' . bin2hex(random_bytes(8));
$oldStore = getenv('XMU_QOJ_STORE');
mkdir("$store/3", 0700, true);
putenv("XMU_QOJ_STORE=$store");
$version = hash('sha256', 'example');
$path = "$store/3/$version.json";
$readDraft = new ReflectionMethod(XmuQojCommand::class, 'draft');
try {
    $programs = ['solution' => 'sol', 'generator' => 'gen', 'validator' => 'val',
        'reference' => 'ref', 'wrong' => 'wa', 'brute' => 'tiny'];
    foreach ([true, false] as $compatible) {
        $report = ['count' => 2, 'seeds' => ['small 2', 'max 1'], 'digest' => hash('sha256', 'package'),
            'validatorCompatible' => $compatible];
        file_put_contents($path, json_encode(compact('programs', 'report'), JSON_THROW_ON_ERROR));
        $report['version'] = $version;
        $draft = XmuBuildJobs::draft($readDraft->invoke($cmd, 3, $report));
        expect($draft['keep'] === 'all' && $draft['seeds'] === "small 2\nmax 1" && !$draft['manual']
            && $draft['solution'] === ['lang' => 'cpp', 'code' => 'sol'] && $draft['generator']['code'] === 'gen'
            && $draft['validator']['code'] === ($compatible ? 'val' : '')
            && array_column($draft['trials'], 'code', 'expected') === ['ac' => 'ref', 'wa' => 'wa'],
            '必须保留正式点、区分复核解与暴力解，并隔离旧式校验器');
    }
    foreach ([[4, $report], [3, ['digest' => 'changed'] + $report], [3, ['version' => '../3/' . $version] + $report]] as [$uid, $input]) {
        try {
            $readDraft->invoke($cmd, $uid, $input);
            throw new RuntimeException('读取了不属于本次导入的程序');
        } catch (DomainException) {
        }
    }
} finally {
    putenv($oldStore === false ? 'XMU_QOJ_STORE' : "XMU_QOJ_STORE=$oldStore");
    unlink($path);
    rmdir("$store/3");
    rmdir($store);
}

echo "QOJ 权限、确认、草稿交接、删除与重新导入、来源校验、赛中保护与轮转调度检查全部通过。\n";
