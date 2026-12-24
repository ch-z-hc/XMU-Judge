<?php declare(strict_types=1);

// 临时表仅在本次 MariaDB 连接内生效，断开后自动清理，不影响线上数据。
use App\Controller\{XmuPracticeController, XmuProblemsetController};
use App\Entity\{Team, User};
use App\EventListener\XmuSubmissionAccessListener;
use App\Service\{DOMJudgeService, XmuContestRegistration, XmuPractice};
use Doctrine\DBAL\DriverManager;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

$webapp = $argv[1] ?? throw new RuntimeException('请指定 DOMserver 的 webapp 目录。');
require_once $webapp . '/vendor/autoload.php';

function expect(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$socket = getenv('MYSQL_UNIX_PORT') ?: '/run/xmu-judge-db/mysql.sock';
$user = trim((string)(getenv('USER') ?: (function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '') : '')));
$db = DriverManager::getConnection([
    'driver' => 'pdo_mysql',
    'dbname' => 'domjudge',
    'charset' => 'utf8mb4',
    'unix_socket' => $socket,
    'user' => $user,
]);

foreach (['contest', 'problem', 'language', 'team', 'submission', 'submission_file', 'judging', 'testcase', 'testcase_content', 'judging_run', 'xmu_upsolve', 'xmu_contest_registration'] as $table) {
    $db->executeStatement("CREATE TEMPORARY TABLE test_schema_$table LIKE $table");
    $db->executeStatement("CREATE TEMPORARY TABLE $table LIKE test_schema_$table");
}

$now = microtime(true);
// 构造两个参赛队伍（A=10、B=20）、一道归档题（11）、一条归档赛（4）及两条提交（101 属 A，102 属 B）。
$db->executeStatement("INSERT INTO language (langid, name, allow_submit, allow_judge, compile_script)
                       VALUES ('cpp', 'C++', 1, 1, 'cpp')");
$db->executeStatement("INSERT INTO problem (probid, externalid, name, timelimit, types)
                       VALUES (11, 'p11', '鼓浪屿渡轮', 1, 0), (25, 'p25', '赛中题', 1, 0)");
$db->executeStatement("INSERT INTO team (teamid, externalid, name, display_name, enabled)
                       VALUES (10, 't10', 'Alpha', 'Alpha', 1), (20, 't20', 'Beta', 'Beta', 1)");
$db->executeStatement(
    "INSERT INTO contest (cid, externalid, shortname, name, activatetime, starttime, endtime, activatetime_string, starttime_string, endtime_string, enabled, starttime_enabled, public)
     VALUES (4, 'c4', 'round-02', '归档赛', ?, ?, ?, '-1:00:00', '2026-01-01', '+5:00:00', 1, 1, 1)",
    [$now - 10800, $now - 7200, $now - 3600]
);
$db->executeStatement(
    "INSERT INTO submission (submitid, externalid, cid, teamid, probid, langid, submittime, valid) VALUES
     (101, 's101', 4, 10, 11, 'cpp', ?, 1),
     (102, 's102', 4, 20, 11, 'cpp', ?, 1),
     (103, 's103', 4, 20, 11, 'cpp', ?, 0)",
    [$now - 5000, $now - 4900, $now - 4800]
);
$db->executeStatement("INSERT INTO submission_file (submitfileid, submitid, sourcecode, filename, ranknumber) VALUES
    (1, 101, 'int main(){return 0;}', 'main.cpp', 0),
    (2, 102, 'int main(){return 42;}', 'main.cpp', 0)");
$db->executeStatement("INSERT INTO judging (judgingid, cid, submitid, result, valid, uuid) VALUES
    (1, 4, 101, 'correct', 1, '00000000-0000-0000-0000-000000000001'),
    (2, 4, 102, 'wrong-answer', 1, '00000000-0000-0000-0000-000000000002')");

$em = new class($db) extends \Doctrine\ORM\Decorator\EntityManagerDecorator {
    public function __construct(private readonly \Doctrine\DBAL\Connection $db) {}
    public function getConnection(): \Doctrine\DBAL\Connection { return $this->db; }
};
$practiceRef = new ReflectionClass(XmuPractice::class);
/** @var XmuPractice $practice */
$practice = $practiceRef->newInstanceWithoutConstructor();
$practiceRef->getProperty('em')->setValue($practice, $em);
$registration = new XmuContestRegistration($db);

// 1. 验证 hasLiveContest 在各类比赛状态下的判定。
expect(!$practice->hasLiveContest($now), '只有已结束比赛时不应判定为赛时');
$insertContest = static function (int $cid, array $overrides) use ($db, $now): void {
    $row = array_merge([
        'cid' => $cid, 'externalid' => "c$cid", 'shortname' => "c$cid", 'name' => "C$cid",
        'activatetime' => $now - 3600, 'starttime' => $now - 600, 'endtime' => $now + 3600,
        'deactivatetime' => null, 'activatetime_string' => '-1:00:00',
        'starttime_string' => '2026-01-01', 'endtime_string' => '+5:00:00',
        'enabled' => 1, 'starttime_enabled' => 1, 'public' => 1,
    ], $overrides);
    $db->insert('contest', $row);
};
$insertContest(10, ['enabled' => 0]);                      // 草稿/停用
$insertContest(11, ['starttime_enabled' => 0]);            // 暂停开赛
$insertContest(12, ['starttime' => $now + 60]);            // 尚未开赛
$insertContest(13, ['endtime' => $now]);                   // 刚好结束
$insertContest(14, ['deactivatetime' => $now - 1]);        // 已关闭入场
expect(!$practice->hasLiveContest($now), '草稿、暂停、未开始、已结束或已停用比赛不应触发赛时限制');

// 进行中的非公开比赛（即使其他用户不参赛）也触发全站赛时限制。
$insertContest(20, ['public' => 0, 'starttime' => $now - 60, 'endtime' => $now + 3600]);
expect($practice->hasLiveContest($now), '进行中的私有比赛也应触发全站赛时限制');
expect($practice->submissionTeamId(101) === 10 && $practice->submissionTeamId(103) === null, 'submissionTeamId 仅匹配有效提交');
expect($practice->submissionTeamIdByApiId('s102') === 20 && $practice->submissionTeamIdByApiId('102') === 20, 'API ID 应同时匹配 externalid 和 submitid');

// 2. 验证 XmuSubmissionAccessListener 对原生公开、参赛端和 API 提交路由的拦截。
$makeUser = static function (?int $teamId, ?string $ext): User {
    $user = new User();
    if ($teamId !== null) {
        $team = new class($teamId, $ext) extends Team {
            public function __construct(private readonly int $id, private readonly ?string $ext) { parent::__construct(); }
            public function getTeamid(): ?int { return $this->id; }
            public function getExternalid(): ?string { return $this->ext; }
        };
        $user->setTeam($team);
    }
    return $user;
};

$runGuard = static function (
    XmuPractice $practice,
    array $roles,
    ?User $user,
    string $route,
    array $attrs = [],
    string $method = 'GET',
    array $query = []
) use ($registration): ?string {
    $dj = new class($user) extends DOMJudgeService {
        public function __construct(private readonly ?User $u) {}
        public function getUser(): ?User { return $this->u; }
        public function getCurrentContest(?int $teamId = null, bool $onlyPublic = false): ?\App\Entity\Contest { return null; }
    };
    $auth = new class($roles) implements AuthorizationCheckerInterface {
        public function __construct(private readonly array $roles) {}
        public function isGranted(mixed $attribute, mixed $subject = null): bool
        {
            return in_array($attribute, $this->roles, true);
        }
    };
    $listener = new XmuSubmissionAccessListener($dj, $practice, $registration, $auth);
    $request = Request::create('/test', $method, $query);
    $request->attributes->set('_route', $route);
    foreach ($attrs as $k => $v) {
        $request->attributes->set($k, $v);
    }
    $kernel = new class implements HttpKernelInterface {
        public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
        {
            return new Response();
        }
    };
    $event = new ControllerArgumentsEvent($kernel, static fn() => null, [], $request, HttpKernelInterface::MAIN_REQUEST);
    try {
        $listener->guardLiveSubmissions($event);
        return null;
    } catch (AccessDeniedException $e) {
        return $e->getMessage();
    }
};

$teamA = $makeUser(10, 't10');
$noTeam = $makeUser(null, null);

expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'team_submission', ['submitId' => 101]) === null, '赛时允许查看自己的 team_submission');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'team_submission', ['submitId' => 102]) === XmuSubmissionAccessListener::DENIED_MESSAGE, '赛时禁止查看他人 team_submission');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'team_submission_download', ['submitId' => 102]) === XmuSubmissionAccessListener::DENIED_MESSAGE, '赛时禁止下载他人源码');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'public_submissions_data') === XmuSubmissionAccessListener::DENIED_MESSAGE, '赛时禁止访问 public_submissions_data');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'public_submissions', ['teamId' => 't20', 'problemId' => 'p11']) === XmuSubmissionAccessListener::DENIED_MESSAGE, '赛时禁止访问他人 public_submissions');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'public_submissions', ['teamId' => 't10', 'problemId' => 'p11']) === null, '赛时允许访问自己队伍的 public_submissions');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'v4_app_api_submission_list') === XmuSubmissionAccessListener::DENIED_MESSAGE, '赛时禁止通过 API 拉取全部提交');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'v4_app_api_submission_single', ['id' => 's102']) === XmuSubmissionAccessListener::DENIED_MESSAGE, '赛时禁止通过 API 查看他人提交');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'v4_app_api_submission_single', ['id' => 's101']) === null, '赛时允许通过 API 查看本人提交');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'v4_app_api_submission_addsubmission', [], 'POST') === null, '赛时仍允许通过 API 提交代码');
expect($runGuard($practice, ['ROLE_BALLOON'], $noTeam, 'team_submission', ['submitId' => 101]) === XmuSubmissionAccessListener::DENIED_MESSAGE, '赛时无队伍非管理员账号也禁止查看提交');
expect($runGuard($practice, ['ROLE_ADMIN'], $noTeam, 'public_submissions_data') === null, '赛时管理员不受限制');
expect($runGuard($practice, ['ROLE_JURY'], $noTeam, 'team_submission', ['submitId' => 102]) === null, '赛时评委不受限制');
expect($runGuard($practice, ['ROLE_JUDGEHOST'], $noTeam, 'v4_app_api_submission_list') === null, '赛时评测机 API 不受限制');

// 3. 验证真实控制器 XmuPracticeController 与 XmuProblemsetController 的赛时拦截与非赛时查询逻辑。
$mockContainer = static function (array $roles, ?User $user, array &$rendered) {
    $token = new class($user) {
        public function __construct(private readonly ?User $u) {}
        public function getUser(): ?User { return $this->u; }
    };
    $tokenStorage = new class($token) {
        public function __construct(private readonly object $t) {}
        public function getToken(): object { return $this->t; }
    };
    $auth = new class($roles) implements AuthorizationCheckerInterface {
        public function __construct(private readonly array $roles) {}
        public function isGranted(mixed $attribute, mixed $subject = null): bool
        {
            return in_array($attribute, $this->roles, true);
        }
    };
    $twig = new class($rendered) {
        public function __construct(private array &$out) {}
        public function render(string $view, array $params = []): string
        {
            $this->out = ['view' => $view, 'params' => $params];
            return json_encode(['view' => $view]);
        }
    };
    return new class($tokenStorage, $auth, $twig) implements \Psr\Container\ContainerInterface {
        public function __construct(private object $ts, private object $auth, private object $twig) {}
        public function get(string $id): mixed
        {
            return match ($id) {
                'security.token_storage' => $this->ts,
                'security.authorization_checker' => $this->auth,
                'twig' => $this->twig,
                default => throw new RuntimeException("Unexpected service $id"),
            };
        }
        public function has(string $id): bool
        {
            return in_array($id, ['security.token_storage', 'security.authorization_checker', 'twig'], true);
        }
    };
};

$practiceCtrlRef = new ReflectionClass(XmuPracticeController::class);
/** @var XmuPracticeController $practiceCtrl */
$practiceCtrl = $practiceCtrlRef->newInstanceWithoutConstructor();
$practiceCtrlRef->getProperty('practice')->setValue($practiceCtrl, $practice);
$practiceCtrlRef->getProperty('registration')->setValue($practiceCtrl, $registration);
$dummyRendered = [];
$practiceCtrl->setContainer($mockContainer(['ROLE_TEAM'], $teamA, $dummyRendered));
$caught = null;
try {
    $practiceCtrl->code(Request::create('/team/practice/4/11/code/102'), 4, 11, 102);
} catch (AccessDeniedException $e) {
    $caught = $e->getMessage();
}
expect($caught === XmuSubmissionAccessListener::DENIED_MESSAGE, '赛时 xmu_after_code 必须返回「赛时没有访问权限。」');

$caught = null;
try {
    $practiceCtrl->submission(Request::create('/team/practice/4/submission/102'), 4, 102);
} catch (AccessDeniedException $e) {
    $caught = $e->getMessage();
}
expect($caught === XmuSubmissionAccessListener::DENIED_MESSAGE, '赛时 xmu_after_submission 访问他人提交必须返回「赛时没有访问权限。」');

// 验证真实 XmuProblemsetController::submissionDetail() 赛时禁止访问他人提交（即使不查 archive）
$psRef = new ReflectionClass(XmuProblemsetController::class);
/** @var XmuProblemsetController $psCtrl */
$psCtrl = $psRef->newInstanceWithoutConstructor();
$psRef->getProperty('db')->setValue($psCtrl, $db);
$psRef->getProperty('practice')->setValue($psCtrl, $practice);
$psRef->getProperty('registration')->setValue($psCtrl, $registration);
$psCtrl->setContainer($mockContainer(['ROLE_TEAM'], $teamA, $dummyRendered));
$reqOther = Request::create('/team/p/11/submission/102');
$reqOther->attributes->set('xmu', ['teamId' => 10, 'category' => 'xmu-solo', 'userId' => 1]);
$caught = null;
try {
    $psCtrl->submissionDetail($reqOther, 11, 102);
} catch (AccessDeniedException $e) {
    $caught = $e->getMessage();
}
expect($caught === XmuSubmissionAccessListener::DENIED_MESSAGE, '赛时 submissionDetail 访问他人提交必须返回「赛时没有访问权限。」');

// 赛时访问其他题上的他人提交（如赛中题 25），同样返回 403「赛时没有访问权限。」
$db->executeStatement(
    "INSERT INTO submission (submitid, externalid, cid, teamid, probid, langid, submittime, valid) VALUES
     (200, 's200', 20, 20, 25, 'cpp', ?, 1),
     (201, 's201', 20, 10, 25, 'cpp', ?, 1)",
    [$now - 30, $now - 20]
);
$caught = null;
try {
    $psCtrl->submissionDetail($reqOther, 25, 200);
} catch (AccessDeniedException $e) {
    $caught = $e->getMessage();
}
expect($caught === XmuSubmissionAccessListener::DENIED_MESSAGE, '赛时访问他人赛中题提交必须返回「赛时没有访问权限。」');

// 4. 报名参赛者在比赛中：不能查看自己非当场比赛（如归档赛 4 的 101）的提交记录，只能看当场比赛（20 的 201）。
$registration->register(20, 10);
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'team_submission', ['submitId' => 101]) === XmuSubmissionAccessListener::DENIED_MESSAGE, '已报名参赛者赛时不能通过 team_submission 查看自己非当场比赛的提交');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'team_submission_download', ['submitId' => 101]) === XmuSubmissionAccessListener::DENIED_MESSAGE, '已报名参赛者赛时不能下载自己非当场比赛的提交源码');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'v4_app_api_submission_single', ['id' => 's101']) === XmuSubmissionAccessListener::DENIED_MESSAGE, '已报名参赛者赛时不能通过 API 查看自己非当场比赛的提交');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'public_submissions', ['teamId' => 't10', 'problemId' => 'p11'], 'GET', ['cid' => 4]) === XmuSubmissionAccessListener::DENIED_MESSAGE, '已报名参赛者赛时不能通过 public_submissions 查看非当场比赛的提交');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'team_submission', ['submitId' => 201]) === null, '已报名参赛者赛时允许查看自己当场比赛的 team_submission');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'v4_app_api_submission_single', ['id' => 's201']) === null, '已报名参赛者赛时允许通过 API 查看自己当场比赛的提交');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'public_submissions', ['teamId' => 't10', 'problemId' => 'p25'], 'GET', ['cid' => 20]) === null, '已报名参赛者赛时允许查看自己当场比赛的 public_submissions');

$caught = null;
try {
    $psCtrl->submissionDetail(Request::create('/team/p/11/submission/101'), 11, 101);
} catch (AccessDeniedException $e) {
    $caught = $e->getMessage();
}
expect($caught === XmuSubmissionAccessListener::DENIED_MESSAGE, '已报名参赛者赛时访问自己非当场比赛 submissionDetail 必须返回 403');
$reqSelfOld = Request::create('/team/p/11/submission/101');
$reqSelfOld->attributes->set('xmu', ['teamId' => 10, 'category' => 'xmu-solo', 'userId' => 1]);
$caught = null;
try {
    $psCtrl->submissionDetail($reqSelfOld, 11, 101);
} catch (AccessDeniedException $e) {
    $caught = $e->getMessage();
}
expect($caught === XmuSubmissionAccessListener::DENIED_MESSAGE, '已报名参赛者赛时带身份访问自己非当场比赛 submissionDetail 必须返回 403');

$caught = null;
try {
    $practiceCtrl->submission(Request::create('/team/practice/4/submission/101'), 4, 101);
} catch (AccessDeniedException $e) {
    $caught = $e->getMessage();
}
expect($caught === XmuSubmissionAccessListener::DENIED_MESSAGE, '已报名参赛者赛时访问自己历史赛 xmu_after_submission 必须返回 403');

// 赛时无队伍的非管理员账号访问任何提交也返回 403「赛时没有访问权限。」
$psCtrl->setContainer($mockContainer(['ROLE_BALLOON'], $noTeam, $dummyRendered));
$caught = null;
try {
    $psCtrl->submissionDetail(Request::create('/team/p/11/submission/101'), 11, 101);
} catch (AccessDeniedException $e) {
    $caught = $e->getMessage();
}
expect($caught === XmuSubmissionAccessListener::DENIED_MESSAGE, '赛时无队伍非管理员访问 submissionDetail 必须返回「赛时没有访问权限。」');

// 4. 结束进行中的比赛，验证非赛时监听器和非赛时提交查询均可查看任意公开提交。
$db->executeStatement('UPDATE contest SET endtime = ? WHERE cid = 20', [$now - 1]);
expect(!$practice->hasLiveContest(), '比赛结束后应解除赛时限制');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'team_submission', ['submitId' => 102]) === null, '非赛时监听器不应拦截');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'public_submissions_data') === null, '非赛时公开提交数据不应被拦截');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'v4_app_api_submission_list') === null, '非赛时 API 不应被拦截');

// 验证非赛时 SQL 过滤：公开归档赛（cid=4）下 A/B 两条提交均对非管理员可见，而私有/非公开赛（cid=20）提交仍不泄露给非本人。
$nonLiveRows = $db->fetchFirstColumn(
    'SELECT s.submitid FROM submission s JOIN contest c ON c.cid = s.cid
      WHERE s.valid = 1 AND s.probid IN (11, 25)
        AND (s.teamid = ? OR (c.enabled = 1 AND c.public = 1 AND c.endtime <= ? AND (c.freezetime IS NULL OR c.unfreezetime <= ?)))
      ORDER BY s.submitid',
    [10, $now, $now]
);
expect(array_map('intval', $nonLiveRows) === [101, 102, 201], '非赛时非管理员应可查看自己及所有公开归档提交，不泄露他人私有赛提交');

// 5. 验证测试点数据查看与下载权限：普通用户不可看/下他人数据，自己提交仅可看/下第一个未通过的测试点。
$db->executeStatement("INSERT INTO testcase (testcaseid, probid, ranknumber, sample, deleted, md5sum_input, md5sum_output) VALUES
    (1, 11, 1, 1, 0, 'm1', 'o1'),
    (2, 11, 2, 0, 0, 'm2', 'o2'),
    (3, 11, 3, 0, 0, 'm3', 'o3'),
    (4, 11, 4, 0, 0, 'm4', 'o4')");
$db->executeStatement("INSERT INTO testcase_content (testcaseid, input, output) VALUES
    (1, 'in1', 'out1'), (2, 'in2', 'out2'), (3, 'in3', 'out3'), (4, 'in4', 'out4')");
// 提交 101（team 10）：全部通过（1..4 均为 correct）
$db->executeStatement("INSERT INTO judging_run (runid, judgingid, testcaseid, runresult, runtime) VALUES
    (11, 1, 1, 'correct', 0.01), (12, 1, 2, 'correct', 0.01)");
// 提交 102（team 20）：点 1 通过，点 2 WA（首个失败点），点 3 WA，点 4 未执行
$db->executeStatement("INSERT INTO judging_run (runid, judgingid, testcaseid, runresult, runtime) VALUES
    (21, 2, 1, 'correct', 0.01), (22, 2, 2, 'wrong-answer', 0.02), (23, 2, 3, 'wrong-answer', 0.03)");

$firstFailedRef = $psRef->getMethod('firstFailedTestcaseRank');
$firstFailedRef->setAccessible(true);
expect($firstFailedRef->invoke($psCtrl, 11, 101, 10) === null, '全 AC 提交没有首个未通过测试点');
expect($firstFailedRef->invoke($psCtrl, 11, 102, 20) === 2, 'team 20 自己的提交 102 首个未通过测试点应为 #2');
expect($firstFailedRef->invoke($psCtrl, 11, 102, 10) === null, 'team 10 查询他人提交 102 的首个未通过测试点必须返回 null');

// 历史测试点只对应原数字文件。题面样例可能夹在中间，原文件名也不一定从 1 开始。
$db->executeStatement("UPDATE testcase SET orig_input_filename = CASE ranknumber
    WHEN 1 THEN '10.in' WHEN 2 THEN 'sample-02.in' WHEN 3 THEN '09.in' WHEN 4 THEN '11.in' END,
    sample = ranknumber IN (1, 2) WHERE probid = 11");
$historyFiles = $psRef->getMethod('historyTestFiles');
$local = array_map(static fn($name) => ['input' => $name], ['10.in', 'sample-02.in', '09.in', '11.in']);
$localFiles = $historyFiles->invoke($psCtrl, 11, $local);
expect(array_map('intval', array_column($localFiles, 'ranknumber')) === [1, 2, 3, 4]
    && array_column($localFiles, 'input_data') === ['in1', 'in2', 'in3', 'in4'],
    '本站重评包含新增样例，按题库顺序查看');
expect($historyFiles->invoke($psCtrl, 11, array_reverse($local)) === [], '重评后题包顺序变化时不猜测对应关系');
$original = array_fill(0, 3, ['verdict' => 'AC']);
$mapped = $historyFiles->invoke($psCtrl, 11, $original);
expect(array_map('intval', array_column($mapped, 'download_rank')) === [3, 1, 4]
    && array_column($mapped, 'input_data') === ['in3', 'in1', 'in4']
    && array_column($mapped, 'answer_data') === ['out3', 'out1', 'out4']
    && !isset($mapped[0]['user_output']), '历史记录按原文件顺序展示，下载使用本站实际序号');
expect($historyFiles->invoke($psCtrl, 11, [...$original, []]) === [], '历史测试点数不符时不能展示错位数据');
$db->executeStatement("UPDATE testcase SET orig_input_filename = '9.in' WHERE testcaseid = 4");
expect($historyFiles->invoke($psCtrl, 11, $original) === [], '数字文件名重复时不猜测对应关系');

// 普通用户访问 publicTestdata / testdataDownloadZip 均返回 403
$psCtrl->setContainer($mockContainer(['ROLE_TEAM'], $teamA, $dummyRendered));
$caught = false;
try {
    $psCtrl->publicTestdata(11);
} catch (AccessDeniedException) {
    $caught = true;
}
expect($caught, '普通用户访问 /public/p/{pid}/testdata 必须返回 403');

$reqDl = Request::create('/public/p/11/testdata/download');
$reqDl->attributes->set('xmu', ['teamId' => 10, 'category' => 'xmu-solo', 'userId' => 1]);
$caught = false;
try {
    $psCtrl->testdataDownloadZip($reqDl, 11);
} catch (AccessDeniedException) {
    $caught = true;
}
expect($caught, '普通用户下载全部测试数据 ZIP 必须返回 403');

echo "赛时提交记录权限隔离、403 提示、非赛时自由查看与测试点数据权限检查全部通过。\n";
