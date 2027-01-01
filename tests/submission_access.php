<?php declare(strict_types=1);

// 使用隔离实例的 MariaDB 临时表。纯离线回归使用 php tests/contest_access_guards.php。
use App\Controller\{XmuManageContestController, XmuPracticeController, XmuProblemsetController};
use App\Controller\API\{ProblemController, SubmissionController};
use App\DataTransferObject\AddSubmission;
use App\Entity\{Contest, Problem, Team, User};
use App\EventListener\{XmuContestProblemApi, XmuSubmissionAccessListener};
use App\Service\{DOMJudgeService, XmuContestRegistration, XmuPractice, XmuProblemAccess};
use App\Twig\XmuJuryExtension;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\HttpFoundation\{JsonResponse, Request, RequestStack, Response};
use Symfony\Component\HttpKernel\Event\{ControllerArgumentsEvent, RequestEvent, ResponseEvent};
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\{Storage\TokenStorage, UsernamePasswordToken};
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

foreach (['contest', 'contestteamcategory', 'contestproblem', 'problem', 'language', 'contestlanguage', 'problemlanguage', 'team', 'team_category', 'user', 'submission', 'submission_file', 'judging', 'testcase', 'testcase_content', 'judging_run', 'judging_run_output', 'xmu_upsolve', 'xmu_contest_registration', 'xmu_virtual_participation', 'xmu_virtual_submission', 'xmu_roster', 'xmu_problem_author', 'xmu_problem_deleted', 'xmu_contest_author', 'xmu_history_player', 'xmu_history_submission', 'xmu_history_detail', 'xmu_person'] as $table) {
    $db->executeStatement("CREATE TEMPORARY TABLE test_schema_$table LIKE $table");
    $db->executeStatement("CREATE TEMPORARY TABLE $table LIKE test_schema_$table");
}

$now = microtime(true);
// 构造两个参赛队伍（A=10、B=20）、一道归档题（11）、一条归档赛（4）及两条提交（101 属 A，102 属 B）。
$db->executeStatement("INSERT INTO language (langid, name, allow_submit, allow_judge, compile_script)
                       VALUES ('cpp', 'C++', 1, 1, 'cpp'), ('cpp23', 'GNU C++23', 1, 1, 'cpp23')");
$db->executeStatement("INSERT INTO problem (probid, externalid, name, timelimit, types)
                       VALUES (11, 'p11', '鼓浪屿渡轮', 1, 0), (25, 'p25', '赛中题', 1, 0)");
$db->executeStatement("INSERT INTO team (teamid, externalid, name, display_name, enabled)
                       VALUES (10, 't10', 'Alpha', 'Alpha', 1), (20, 't20', 'Beta', 'Beta', 1)");
$db->executeStatement(
    "INSERT INTO contest (cid, externalid, shortname, name, activatetime, starttime, endtime, activatetime_string, starttime_string, endtime_string, enabled, starttime_enabled, public)
     VALUES (4, 'c4', 'round-02', '归档赛', ?, ?, ?, '-1:00:00', '2026-01-01', '+5:00:00', 1, 1, 1)",
    [$now - 10800, $now - 7200, $now - 3600]
);
$db->executeStatement("INSERT INTO contestproblem (cid, probid, shortname, allow_submit, allow_judge, lazy_eval_results)
                       VALUES (4, 11, 'A', 1, 1, 0)");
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

$hydrateContest = static function (array $row): \App\Entity\Contest {
    $cat = (new \App\Entity\TeamCategory())->setExternalid('xmu-solo');
    $c = (new \App\Entity\Contest())
        ->setPublic((bool)$row['public'])
        ->setEnabled((bool)$row['enabled'])
        ->setOpenToAllTeams(false)
        ->setStarttimeEnabled((bool)$row['starttime_enabled'])
        ->setActivatetime((string)$row['activatetime'])
        ->setStarttime((float)$row['starttime'])
        ->setEndtime((string)$row['endtime'])
        ->addTeamCategory($cat);
    (new ReflectionProperty(\App\Entity\Contest::class, 'cid'))->setValue($c, (int)$row['cid']);
    return $c;
};
$em = new class($db, $hydrateContest) extends \Doctrine\ORM\Decorator\EntityManagerDecorator {
    public function __construct(
        private readonly \Doctrine\DBAL\Connection $db,
        private readonly \Closure $hydrate,
    ) {}
    public function getConnection(): \Doctrine\DBAL\Connection { return $this->db; }
    public function find($className, $id, $lockMode = null, $lockVersion = null)
    {
        $row = $this->db->fetchAssociative('SELECT * FROM contest WHERE cid = ?', [$id]);
        if ($className !== \App\Entity\Contest::class || !$row) return null;
        $contest = ($this->hydrate)($row);
        foreach ($this->db->fetchAllAssociative('SELECT * FROM contestproblem WHERE cid = ?', [$id]) as $cp) {
            $problem = (new \App\Entity\Problem())->setProbid((int)$cp['probid'])->setName('测试题');
            $contest->addProblem((new \App\Entity\ContestProblem())->setProblem($problem)
                ->setShortname($cp['shortname'])->setAllowSubmit((bool)$cp['allow_submit']));
        }
        return $contest;
    }
    public function createQueryBuilder(): \Doctrine\ORM\QueryBuilder
    {
        return new class($this->db, $this->hydrate) extends \Doctrine\ORM\QueryBuilder {
            private array $params = [];
            private bool $withCategories = false;
            public function __construct(
                private readonly \Doctrine\DBAL\Connection $db,
                private readonly \Closure $hydrate,
            ) {}
            public function select($select = null): static { return $this; }
            public function from($from, $alias, $indexBy = null): static { return $this; }
            public function join($join, $alias, $conditionType = null, $condition = null, $indexBy = null): static
            {
                if ($join === 'c.team_categories') {
                    $this->withCategories = true;
                }
                return $this;
            }
            public function where($predicates): static { return $this; }
            public function setParameter($key, $value, $type = null): static { $this->params[(string)$key] = $value; return $this; }
            public function orderBy($sort, $order = null): static { return $this; }
            public function addOrderBy($sort, $order = null): static { return $this; }
            public function getQuery(): \Doctrine\ORM\Query
            {
                return new class($this->db, $this->hydrate, $this->params, $this->withCategories) extends \Doctrine\ORM\Query {
                    public function __construct(
                        private readonly \Doctrine\DBAL\Connection $db,
                        private readonly \Closure $hydrate,
                        private readonly array $params,
                        private readonly bool $archiveMode,
                    ) {}
                    public function getResult($hydrationMode = self::HYDRATE_OBJECT): mixed
                    {
                        $pid = isset($this->params['pid']) ? (int)$this->params['pid'] : null;
                        $sql = 'SELECT DISTINCT c.* FROM contest c';
                        $bind = [];
                        if ($pid !== null) {
                            $sql .= ' JOIN contestproblem cp ON cp.cid = c.cid AND cp.probid = ?';
                            $bind[] = $pid;
                            if ($this->archiveMode) {
                                $sql .= ' AND cp.allow_submit = 1';
                            }
                        }
                        $conds = ['c.enabled = 1'];
                        if ($this->archiveMode) {
                            $conds[] = 'c.public = 1';
                            $conds[] = 'c.endtime <= ?';
                            $bind[] = $this->params['now'];
                        }
                        $sql .= ' WHERE ' . implode(' AND ', $conds) . ' ORDER BY c.starttime DESC, c.cid DESC';
                        $result = [];
                        foreach ($this->db->fetchAllAssociative($sql, $bind) as $row) {
                            $entity = ($this->hydrate)($row);
                            if ($this->archiveMode) {
                                $result[(int)$row['cid']] = $entity;
                            } else {
                                $result[] = $entity;
                            }
                        }
                        return $result;
                    }
                };
            }
        };
    }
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
$db->executeStatement("INSERT INTO contestproblem (cid, probid, shortname, allow_submit, allow_judge, lazy_eval_results)
                       VALUES (20, 25, 'A', 1, 1, 0)");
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
    array $query = [],
    ?Request $request = null
) use ($registration, $em): ?string {
    $request ??= Request::create('/test', $method, $query);
    $dj = new class($user, $request, $em) extends DOMJudgeService {
        public function __construct(
            private readonly ?User $u,
            private readonly Request $request,
            private readonly \Doctrine\ORM\EntityManagerInterface $fixtures
        ) {}
        public function getUser(): ?User { return $this->u; }
        public function getCurrentContest(?int $teamId = null, bool $onlyPublic = false): ?Contest
        {
            // 未选场时默认归档赛 4。与原生控制器一致，查询串不能修改 Cookie 选择。
            $cid = $this->request->cookies->getInt('domjudge_cid', 4);
            $contest = $this->fixtures->find(Contest::class, $cid);
            return $onlyPublic && !$contest?->getPublic() ? null : $contest;
        }
        public function getCurrentContests(?int $onlyOfTeam = null, bool $alsofuture = false, bool $onlyPublic = false, bool $honorCookie = false): array
        {
            return $onlyOfTeam === 10 ? [20 => new \App\Entity\Contest()] : [];
        }
    };
    $auth = new class($roles) implements AuthorizationCheckerInterface {
        public function __construct(private readonly array $roles) {}
        public function isGranted(mixed $attribute, mixed $subject = null): bool
        {
            return in_array($attribute, $this->roles, true);
        }
    };
    $listener = new XmuSubmissionAccessListener($dj, $practice, $registration, $auth);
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
    $listener->selectSubmissionView(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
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

// 只按本次请求定位参赛者自己的比赛，待判时同样可直接访问或打开原生弹窗。
$db->executeStatement("INSERT INTO submission (submitid, externalid, cid, teamid, probid, langid, submittime, valid)
                       VALUES (201, 's201', 20, 10, 25, 'cpp', ?, 1), (202, 's202', 20, 20, 25, 'cpp', ?, 1)", [$now, $now]);
foreach (['-1', '21'] as $selected) {
    foreach ([false, true] as $xhr) {
        foreach ([201, 202] as $id) {
            $request = Request::create("/submission/$id", cookies: ['domjudge_cid' => $selected]);
            if ($xhr) $request->headers->set('X-Requested-With', 'XMLHttpRequest');
            $runGuard($practice, ['ROLE_TEAM', 'IS_AUTHENTICATED_FULLY'], $teamA, 'xmu_submission', ['submitId' => $id], request: $request);
            expect($request->attributes->get('_route') === ($id === 201 ? 'team_submission' : 'xmu_submission'),
                '仅本人提交可以切换到原生比赛视图');
            expect($request->cookies->get('domjudge_cid') === ($id === 201 ? '20' : $selected), '必须按队伍可参加的场次匹配提交');
        }
    }
}
$db->executeStatement('DELETE FROM submission WHERE submitid IN (201, 202)');

expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'team_submission', ['submitId' => 101]) === null, '赛时允许查看自己的 team_submission');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'team_submission', ['submitId' => 102]) === XmuSubmissionAccessListener::DENIED_MESSAGE, '赛时禁止查看他人 team_submission');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'team_submission_download', ['submitId' => 102]) === XmuSubmissionAccessListener::DENIED_MESSAGE, '赛时禁止下载他人源码');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'public_submissions_data') === XmuSubmissionAccessListener::DENIED_MESSAGE, '赛时禁止访问 public_submissions_data');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'public_submissions', ['teamId' => 't20', 'problemId' => 'p11']) === XmuSubmissionAccessListener::DENIED_MESSAGE, '赛时禁止访问他人 public_submissions');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'public_submissions', ['teamId' => 't10', 'problemId' => 'p11'])
    === XmuSubmissionAccessListener::DENIED_MESSAGE, '赛时公开提交页只允许查看本队已报名的进行中场次');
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
    $tokenStorage = new TokenStorage();
    if ($user) {
        $tokenStorage->setToken(new UsernamePasswordToken($user, 'main', $roles));
    }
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
    $practiceCtrl->code(Request::create('/team/practice/4/A/code/102'), 4, 'A', 102);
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
$psRef->getProperty('access')->setValue($psCtrl, new XmuProblemAccess($db, random_bytes(32), $practice));
$config = new class extends \App\Service\ConfigurationService {
    public bool $verify = false;
    public bool $download = true;
    public function __construct() {}
    public function get(string $name, bool $onlyIfPublic = false)
    {
        return match ($name) {
            'verification_required' => $this->verify,
            'allow_team_submission_download' => $this->download,
            default => false,
        };
    }
};
$practiceRef->getProperty('config')->setValue($practice, $config);
$psRef->getProperty('config')->setValue($psCtrl, $config);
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
$virtualHome = ['cid' => 4, 'tab' => 'records'];
$virtualSubmission = ['cid' => 4, 'submitId' => 101];
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'xmu_virtual_view', $virtualHome) === null,
    '未报名当场正式赛时可查看自己的虚拟参赛记录');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'xmu_virtual_submission', $virtualSubmission) === null,
    '未报名当场正式赛时可查看自己的虚拟参赛详情');
// 这组用例模拟已公开的进行中比赛，稍后恢复私有状态，继续检查赛后隔离。
$db->update('contest', ['public' => 1], ['cid' => 20]);
$registration->register(20, 10);
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'xmu_virtual_view', $virtualHome) === XmuSubmissionAccessListener::DENIED_MESSAGE,
    '已报名参赛者赛时不能通过虚拟赛 Home 查看旧提交');
foreach ([$virtualSubmission, $virtualSubmission + ['_xmu_login_required' => true]] as $attrs) {
    expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'xmu_virtual_submission', $attrs) === XmuSubmissionAccessListener::DENIED_MESSAGE,
        '已报名参赛者赛时不能通过直达或短链接查看旧虚拟赛提交');
}
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'team_submission', ['submitId' => 101]) === XmuSubmissionAccessListener::DENIED_MESSAGE, '已报名参赛者赛时不能通过 team_submission 查看自己非当场比赛的提交');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'team_submission_download', ['submitId' => 101]) === XmuSubmissionAccessListener::DENIED_MESSAGE, '已报名参赛者赛时不能下载自己非当场比赛的提交源码');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'v4_app_api_submission_single', ['id' => 's101']) === XmuSubmissionAccessListener::DENIED_MESSAGE, '已报名参赛者赛时不能通过 API 查看自己非当场比赛的提交');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'team_submission', ['submitId' => 201]) === null, '已报名参赛者赛时允许查看自己当场比赛的 team_submission');
expect($runGuard($practice, ['ROLE_TEAM'], $teamA, 'v4_app_api_submission_single', ['id' => 's201']) === null, '已报名参赛者赛时允许通过 API 查看自己当场比赛的提交');
foreach (['public_submissions', 'public_submissions_data_cell'] as $route) {
    foreach (['GET', 'HEAD', 'POST'] as $method) {
        foreach ([['4', '4'], ['4', '20'], ['-1', '20'], ['20', '20'], ['20', null]] as [$selected, $cid]) {
            $req = Request::create($cid === null ? '/test' : "/test?cid=$cid", $method, cookies: ['domjudge_cid' => $selected]);
            $attrs = ['teamId' => 't10', 'problemId' => $selected === '20' ? 'p25' : 'p11'];
            $result = $runGuard($practice, ['ROLE_TEAM'], $teamA, $route, $attrs, request: $req);
            expect($result === ($selected === '20' ? null : XmuSubmissionAccessListener::DENIED_MESSAGE),
                "$method $route 不能用查询参数 cid=$cid 代替当前场次 $selected");
        }
    }
}
$db->update('contest', ['public' => 0], ['cid' => 20]);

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

// 5. 验证 Option A 测试点数据查看与单点下载权限：归档已开放题目在非赛时且无进行中 VP 时对已登录用户开放单点预览与下载；
//    未登录、未开放题目、赛时、进行中 VP 一律拒绝；全部测试数据页与整包 ZIP 仍仅管理员/可编辑作者可访问。
$db->executeStatement("INSERT INTO testcase (testcaseid, probid, ranknumber, sample, deleted, md5sum_input, md5sum_output) VALUES
    (1, 11, 1, 1, 0, 'm1', 'o1'),
    (2, 11, 2, 0, 0, 'm2', 'o2'),
    (3, 11, 3, 0, 0, 'm3', 'o3'),
    (4, 11, 4, 0, 0, 'm4', 'o4'),
    (5, 25, 1, 0, 0, 'm5', 'o5')");
$db->executeStatement("INSERT INTO testcase_content (testcaseid, input, output) VALUES
    (1, 'in1', 'out1'), (2, 'in2', 'out2'), (3, 'in3', 'out3'), (4, 'in4', 'out4'), (5, 'secret-in', 'secret-out')");
// 提交 101（team 10）：全部通过
$db->executeStatement("INSERT INTO judging_run (runid, judgingid, testcaseid, runresult, runtime) VALUES
    (11, 1, 1, 'correct', 0.01), (12, 1, 2, 'correct', 0.01)");
$db->executeStatement("INSERT INTO judging_run_output (runid, output_run, output_error, team_message) VALUES
    (11, 'user-out-1', 'user-err-1', 'ok-1'), (12, 'user-out-2', '', 'ok-2')");
// 提交 102（team 20）：点 1 通过，点 2 WA，点 3 WA
$db->executeStatement("INSERT INTO judging_run (runid, judgingid, testcaseid, runresult, runtime) VALUES
    (21, 2, 1, 'correct', 0.01), (22, 2, 2, 'wrong-answer', 0.02), (23, 2, 3, 'wrong-answer', 0.03)");
$db->executeStatement("INSERT INTO judging_run_output (runid, output_run, output_error, team_message) VALUES
    (21, 'beta-out-1', 'beta-err-1', 'beta-msg-1'), (22, 'beta-out-2', 'beta-err-2', 'beta-msg-2')");

// 原生队列在判题前即为所有测试点建立运行记录，包括后续跳过的点。
$db->executeStatement('INSERT INTO judging_run (runid, judgingid, testcaseid) VALUES (13, 1, 3), (14, 1, 4), (24, 2, 4)');

// 历史测试点只对应原数字文件。题面样例可能夹在中间，原文件名也不一定从 1 开始。
$db->executeStatement("UPDATE testcase SET orig_input_filename = CASE ranknumber
    WHEN 1 THEN '10.in' WHEN 2 THEN 'sample-02.in' WHEN 3 THEN '09.in' WHEN 4 THEN '11.in' END,
    sample = ranknumber IN (1, 2) WHERE probid = 11");
$historyFiles = $psRef->getMethod('historyTestFiles');
$local = array_map(static fn($name) => ['input' => $name], ['10.in', 'sample-02.in', '09.in', '11.in']);
$localFiles = $historyFiles->invoke($psCtrl, 11, $local);
expect(array_map('intval', array_column($localFiles, 'ranknumber')) === [1, 2, 3, 4]
    && array_map('intval', array_column($localFiles, 'download_rank')) === [1, 2, 3, 4]
    && array_column($localFiles, 'input_data') === ['in1', 'in2', 'in3', 'in4'],
    '本站重评包含新增样例，按题库顺序查看并保留下载序号');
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

$psRef->getProperty('em')->setValue($psCtrl, $em);
$psRef->getProperty('dj')->setValue($psCtrl, new class($teamA) extends DOMJudgeService {
    public function __construct(private readonly ?User $u) {}
    public function getUser(): ?User { return $this->u; }
});

$setUserId = static function (User $user, int $id): User {
    (new ReflectionProperty(User::class, 'userid'))->setValue($user, $id);
    return $user;
};
$teamA = $setUserId($makeUser(10, 't10'), 101);
$teamSoloRoster = $setUserId($makeUser(40, 't40'), 501);
$disabledUser = $setUserId($makeUser(10, 't10'), 102)->setEnabled(false);
$disabledTeamUser = $setUserId($makeUser(10, 't10'), 103);
$disabledTeamUser->getTeam()->setEnabled(false);

$assertDenied = static function (callable $fn, string $msg): void {
    $caught = false;
    try {
        $fn();
    } catch (AccessDeniedException) {
        $caught = true;
    }
    expect($caught, $msg);
};

$reqFile = Request::create('/public/practice/4/problem/A/testdata/1/in');
$reqFile->attributes->set('xmu', ['teamId' => 10, 'category' => 'xmu-solo', 'userId' => 101]);

// 已登录普通用户：非赛时、无进行中 VP、已开放归档题 #11 可下载单点测试数据。
$psCtrl->setContainer($mockContainer(['ROLE_TEAM', 'IS_AUTHENTICATED_FULLY'], $teamA, $dummyRendered));
try {
    $psCtrl->samples($reqFile, 11);
    throw new RuntimeException('比赛题样例不得按私题编号下载');
} catch (NotFoundHttpException) {
}
$psCtrl->setContainer($mockContainer(['ROLE_JURY', 'IS_AUTHENTICATED_FULLY'], $setUserId($noTeam, 900), $dummyRendered));
expect($psCtrl->samples($reqFile, 11)->headers->get('Content-Type') === 'application/zip', '评委应可从管理页下载样例');
$db->beginTransaction();
try {
    $db->update('problem', ['types' => Problem::TYPE_PASS_FAIL | Problem::TYPE_INTERACTIVE], ['probid' => 11]);
    $psCtrl->samples($reqFile, 11);
    throw new RuntimeException('交互题的样例地址仍可直接下载文件');
} catch (NotFoundHttpException) {
} finally {
    $db->rollBack();
}
$psCtrl->setContainer($mockContainer(['ROLE_TEAM', 'IS_AUTHENTICATED_FULLY'], $teamA, $dummyRendered));
$assertDenied(fn() => $psCtrl->testdataDownloadFile($reqFile, 11, 1, 'in'), '不能用内部主键获取比赛题的测试数据');
$dlResp = $psCtrl->contestTestcase($reqFile, 4, 'A', 1, 'in');
expect($dlResp->getStatusCode() === 200 && $dlResp->getContent() === 'in1', '非赛时已登录用户应可下载已开放归档题的单点输入数据');
$dlOutResp = $psCtrl->contestTestcase($reqFile, 4, 'A', 2, 'out');
expect($dlOutResp->getStatusCode() === 200 && $dlOutResp->getContent() === 'out2', '非赛时已登录用户应可下载已开放归档题的单点答案数据');

// 未登录、缺 IS_AUTHENTICATED_FULLY、停用账号/队伍一律拒绝单点下载。
$psCtrl->setContainer($mockContainer([], null, $dummyRendered));
$assertDenied(fn() => $psCtrl->contestTestcase(Request::create('/public/practice/4/problem/A/testdata/1/in'), 4, 'A', 1, 'in'), '未登录访客禁止下载单点测试数据');
$psCtrl->setContainer($mockContainer(['ROLE_TEAM'], $teamA, $dummyRendered));
$assertDenied(fn() => $psCtrl->contestTestcase($reqFile, 4, 'A', 1, 'in'), '未通过完全认证的用户禁止下载单点测试数据');
$psCtrl->setContainer($mockContainer(['ROLE_TEAM', 'IS_AUTHENTICATED_FULLY'], $disabledUser, $dummyRendered));
$assertDenied(fn() => $psCtrl->contestTestcase($reqFile, 4, 'A', 1, 'in'), '停用账号禁止下载单点测试数据');
$psCtrl->setContainer($mockContainer(['ROLE_TEAM', 'IS_AUTHENTICATED_FULLY'], $disabledTeamUser, $dummyRendered));
$assertDenied(fn() => $psCtrl->contestTestcase($reqFile, 4, 'A', 1, 'in'), '停用队伍禁止下载单点测试数据');

// 未开放题目 #25（仅挂在非公开赛 20）：普通用户禁止下载，管理员允许。
$psCtrl->setContainer($mockContainer(['ROLE_TEAM', 'IS_AUTHENTICATED_FULLY'], $teamA, $dummyRendered));
$assertDenied(fn() => $psCtrl->testdataDownloadFile($reqFile, 25, 1, 'in'), '未开放归档的题目禁止普通用户下载单点测试数据');
$psCtrl->setContainer($mockContainer(['ROLE_ADMIN', 'IS_AUTHENTICATED_FULLY'], $noTeam, $dummyRendered));
$adminSecretResp = $psCtrl->testdataDownloadFile(Request::create('/public/p/25/testdata/download/1/in'), 25, 1, 'in');
expect($adminSecretResp->getStatusCode() === 200 && $adminSecretResp->getContent() === 'secret-in', '管理员仍可下载未开放题目的单点测试数据');

// 原生提交详情：本人提交展示全部测试点 I/O 与运行输出；他人提交展示全部测试点 I/O 但隐藏他人运行输出。
$rendered = [];
$psCtrl->setContainer($mockContainer(['ROLE_TEAM', 'IS_AUTHENTICATED_FULLY'], $teamA, $rendered));
$reqDetail = Request::create('/team/p/11/submission/101');
$reqDetail->attributes->set('xmu', ['teamId' => 10, 'category' => 'xmu-solo', 'userId' => 101]);
$psCtrl->submissionDetail($reqDetail, 11, 101);
$ownCases = $rendered['params']['cases'] ?? [];
expect(count($ownCases) === 4
    && count(array_filter($ownCases, static fn($c) => $c['can_view_data'] === true)) === 4
    && $ownCases[0]['input_data'] === 'in1' && $ownCases[0]['answer_data'] === 'out1'
    && $ownCases[0]['user_output'] === 'user-out-1' && $ownCases[0]['stderr'] === 'user-err-1'
    && $ownCases[0]['message'] === 'ok-1',
    '本人全 AC 提交在非赛时应展开全部测试点 I/O 与本人运行输出');

$rendered = [];
$psCtrl->submissionDetail($reqDetail, 11, 102);
$otherCases = $rendered['params']['cases'] ?? [];
expect(count($otherCases) === 4
    && count(array_filter($otherCases, static fn($c) => $c['can_view_data'] === true)) === 4
    && $otherCases[0]['input_data'] === 'in1' && $otherCases[1]['answer_data'] === 'out2'
    && $otherCases[0]['user_output'] === null && $otherCases[0]['stderr'] === null && $otherCases[0]['message'] === null
    && $otherCases[1]['user_output'] === null,
    '查看他人归档提交时应开放全部测试点输入/答案预览，但不泄露他人运行输出与评测信息');

// 预览按字节限长，不能切开汉字、误标刚好 4 KiB 的文件或改变下载内容。
$db->beginTransaction();
try {
    $input = str_repeat('a', 4095) . '中';
    $limit = str_repeat('b', 4096);
    $db->update('testcase_content', ['input' => $input, 'output' => $limit], ['testcaseid' => 1]);
    foreach ([11, 21] as $runId) {
        $db->update('judging_run_output', ['output_run' => $limit . 'x', 'output_error' => $limit], ['runid' => $runId]);
    }
    $psCtrl->submissionDetail($reqDetail, 11, 101);
    $first = $rendered['params']['cases'][0];
    expect(($first['truncated'] ?? []) === ['input_data' => true, 'user_output' => true]
        && $first['input_data'] === str_repeat('a', 4095) && $first['answer_data'] === $limit
        && $first['user_output'] === $limit && $first['stderr'] === $limit
        && $psCtrl->contestTestcase($reqFile, 4, 'A', 1, 'in')->getContent() === $input,
        '应按各字段实际截断情况标明预览，单点下载仍需保留完整输入');
    $psCtrl->submissionDetail($reqDetail, 11, 102);
    expect($rendered['params']['cases'][0]['truncated'] === ['input_data' => true],
        '不应显示他人运行输出的截断信息');
} finally {
    $db->rollBack();
}

// 把 101 标成补题，让队伍 10 不占正式参赛资格。进行中 VP 也限制同队成员的个人账号。
$db->insert('xmu_upsolve', ['submitid' => 101]);
$db->insert('xmu_virtual_participation', [
    'vpid' => 1, 'cid' => 4, 'teamid' => 10, 'userid' => 101,
    'starttime' => $now - 60, 'endtime' => $now + 3600,
]);
$assertDenied(fn() => $psCtrl->contestTestcase($reqFile, 4, 'A', 1, 'in'), '进行中 VP 期间禁止下载该赛题目的单点测试数据');
$rendered = [];
$psCtrl->submissionDetail($reqDetail, 11, 101);
$vpCases = $rendered['params']['cases'] ?? [];
expect(count($vpCases) === 4
    && count(array_filter($vpCases, static fn($c) => $c['can_view_data'] === false)) === 4
    && $vpCases[0]['input_data'] === null && $vpCases[0]['user_output'] === null,
    '进行中 VP 期间提交详情不得展开测试点数据');

// 同队成员通过个人账号（经 xmu_roster 关联到正在 VP 的队伍 10）同样受限。
$db->insert('xmu_roster', ['teamid' => 10, 'seat' => 1, 'userid' => 501]);
$psCtrl->setContainer($mockContainer(['ROLE_TEAM', 'IS_AUTHENTICATED_FULLY'], $teamSoloRoster, $rendered));
$reqSoloFile = Request::create('/public/practice/4/problem/A/testdata/1/in');
$reqSoloFile->attributes->set('xmu', ['teamId' => 40, 'category' => 'xmu-solo', 'userId' => 501]);
$assertDenied(fn() => $psCtrl->contestTestcase($reqSoloFile, 4, 'A', 1, 'in'), '所属队伍正在 VP 期间，队员个人账号同样禁止下载该题测试数据');

// VP 结束后恢复可预览与单点下载。
$db->executeStatement('UPDATE xmu_virtual_participation SET endtime = ? WHERE vpid = 1', [$now - 1]);
$psCtrl->setContainer($mockContainer(['ROLE_TEAM', 'IS_AUTHENTICATED_FULLY'], $teamA, $rendered));
expect($psCtrl->contestTestcase($reqFile, 4, 'A', 1, 'in')->getStatusCode() === 200, 'VP 结束后应恢复单点测试数据下载');
$db->delete('xmu_upsolve', ['submitid' => 101]);

// 全站存在进行中的比赛时（即使未报名），普通用户禁止单点下载与展开预览，管理员不受限。
$db->executeStatement('UPDATE contest SET endtime = ? WHERE cid = 20', [$now + 3600]);
$db->executeStatement('DELETE FROM xmu_contest_registration');
$assertDenied(fn() => $psCtrl->contestTestcase($reqFile, 4, 'A', 1, 'in'), '全站赛时禁止普通用户下载归档题单点测试数据');
$rendered = [];
$psCtrl->submissionDetail($reqDetail, 11, 101);
$liveCases = $rendered['params']['cases'] ?? [];
expect(count($liveCases) === 4
    && count(array_filter($liveCases, static fn($c) => $c['can_view_data'] === false)) === 4
    && $liveCases[0]['input_data'] === null && $liveCases[0]['user_output'] === null,
    '全站赛时非管理员提交详情不得展开测试点数据');
$psCtrl->setContainer($mockContainer(['ROLE_ADMIN', 'IS_AUTHENTICATED_FULLY'], $noTeam, $rendered));
expect($psCtrl->contestTestcase($reqFile, 4, 'A', 1, 'in')->getStatusCode() === 200, '全站赛时管理员仍可下载单点测试数据');
$db->executeStatement('UPDATE contest SET endtime = ? WHERE cid = 20', [$now - 1]);

// 普通用户访问 publicTestdata / testdataDownloadZip 仍返回 403
$psCtrl->setContainer($mockContainer(['ROLE_TEAM', 'IS_AUTHENTICATED_FULLY'], $teamA, $dummyRendered));
$assertDenied(fn() => $psCtrl->publicTestdata(11), '普通用户访问 /public/p/{pid}/testdata 必须返回 403');
$reqDl = Request::create('/public/p/11/testdata/download');
$reqDl->attributes->set('xmu', ['teamId' => 10, 'category' => 'xmu-solo', 'userId' => 101]);
$assertDenied(fn() => $psCtrl->testdataDownloadZip($reqDl, 11), '普通用户下载全部测试数据 ZIP 必须返回 403');

// 本地和两场历史赛都有题目 11 的提交 #101。由列表和榜单带来的场次必须优先于本地编号。
$insertContest(5, ['starttime' => $now - 1800, 'endtime' => $now - 900]);
$db->executeStatement("INSERT INTO contestproblem (cid, probid, shortname, allow_submit, allow_judge, lazy_eval_results)
                       VALUES (5, 11, 'A', 1, 1, 0)");
foreach ([4, 5] as $cid) {
    $db->insert('xmu_history_player', ['cid' => $cid, 'slot' => 1, 'student_number' => 'test001', 'display_order' => 1]);
    $db->insert('xmu_history_submission', ['cid' => $cid, 'source_id' => 101, 'slot' => 1, 'probid' => 11,
        'rel_time' => 100, 'result' => 'correct']);
    $db->insert('xmu_history_detail', ['cid' => $cid, 'source_id' => 101, 'language' => 'C++',
        'sourcecode' => "test-$cid", 'score' => 100, 'tests' => '[]']);
}
$security = new \Symfony\Bundle\SecurityBundle\Security($mockContainer(['ROLE_TEAM', 'IS_AUTHENTICATED_FULLY'], $teamA, $rendered));
$psRef->getProperty('history')->setValue($psCtrl, new \App\Service\XmuHistory($db, $security, $practice));
$psCtrl->setContainer($mockContainer(['ROLE_TEAM', 'IS_AUTHENTICATED_FULLY'], $teamA, $rendered));
foreach ([4, 5] as $cid) {
    $historical = Request::create("/team/p/11/submission/101?history=$cid");
    $psCtrl->submissionDetail($historical, 11, 101);
    expect($rendered['params']['submission']['practice_id'] === $cid &&
        $rendered['params']['files'][0]['sourcecode'] === "test-$cid", '历史提交必须来自指定场次');
}
$psCtrl->submissionDetail($reqDetail, 11, 101);
expect($rendered['params']['submission']['practice_id'] === null, '同题同号的本地提交仍应可查看');
$history = $psRef->getProperty('history')->getValue($psCtrl);

// 评测详情和赛后历史弹窗沿用本队源码开关，保留提交信息与赛后其他队伍的公开代码。
$db->beginTransaction();
try {
    $db->insert('user', ['userid' => 101, 'username' => 'test-owner', 'name' => 'Owner', 'teamid' => 10, 'enabled' => 1]);
    $db->insert('xmu_person', ['userid' => 101, 'student_number' => 'test001', 'college' => '测试学院',
        'full_name' => '测试选手', 'gender' => '其他']);
    $archive = $practice->archive('xmu-solo');
    $past = $history->progress($archive);
    expect($past[4][11] && $past[5][11], '补题情况应匹配本人两场历史赛的通过记录');
    $progress = $practice->progress($archive, 10, $past);
    expect($progress[5]['problems'][11]['status'] === 'official' && $progress[5]['solved'] === 1,
        '历史赛通过应计入对应场次，和本站同题同号的提交分开');
    $psCtrl->submissionDetail($reqDetail, 11, 101);
    $ownSize = $rendered['params']['sourceSize'];
    expect($ownSize > 0 && count($rendered['params']['files']) === 1, '启用下载时本人应能查看源码');
    $config->download = false;
    $psCtrl->submissionDetail($reqDetail, 11, 101);
    expect(!$rendered['params']['files'] && $rendered['params']['sourceSize'] === $ownSize,
        '禁用本队下载时不应把本队源文件传给详情页');
    $psCtrl->submissionDetail($reqDetail, 11, 102);
    expect(count($rendered['params']['files']) === 1, '本队下载开关不应影响其他队伍的赛后公开源码');
    $psCtrl->submissionDetail($historical, 11, 101);
    expect(!$rendered['params']['files'] && $rendered['params']['sourceSize'] === strlen('test-5')
        && $history->submission($practice->contest(5), 11, 101)['selected']['sourcecode'] === null,
        '禁用本队下载时，本人历史提交的详情和弹窗均应隐藏源码');
    $config->download = true;
    $psCtrl->submissionDetail($historical, 11, 101);
    expect($rendered['params']['files'][0]['sourcecode'] === 'test-5', '重新启用下载后应恢复本人历史源码');
} finally {
    $db->rollBack();
}

// 队名、用户名按输入内容查找，百分号和下划线也是名称的一部分。
$db->update('team', ['display_name' => 'A_%'], ['teamid' => 10]);
foreach (['A_%' => [10], 'Alp' => [10], 'B_ta' => [], '%' => [10]] as $text => $teamIds) {
    $req = Request::create('/public/submissions', 'GET', ['problem' => '鼓浪屿', 'submitter' => $text]);
    $req->attributes->set('xmu', $reqDetail->attributes->get('xmu'));
    $psCtrl->submissions($req);
    expect(array_column($rendered['params']['items'], 'teamid') === $teamIds,
        '评测列表的提交人筛选应当按字面匹配');
}
$db->update('team', ['display_name' => 'Alpha'], ['teamid' => 10]);

// 个人题库只列本人创建的题，精确搜索、翻页和局部刷新均不能扩大范围。
$db->beginTransaction();
try {
    $req = Request::create('/public/p?mine=0');
    $req->attributes->set('xmu', $reqDetail->attributes->get('xmu'));
    $psCtrl->index($req);
    expect($rendered['params']['totalCount'] === 0, '做过公开题不会将它加入个人题库');
    $db->insert('xmu_problem_author', ['probid' => 11, 'userid' => 101]);
    $db->insert('problem', ['probid' => 26, 'externalid' => 'p26', 'name' => '私题', 'timelimit' => 1, 'types' => 0]);
    $db->insert('problem', ['probid' => 27, 'externalid' => 'p27', 'name' => '其他私题', 'timelimit' => 1, 'types' => 0]);
    $db->insert('xmu_problem_author', ['probid' => 26, 'userid' => 101]);
    $db->insert('xmu_problem_author', ['probid' => 27, 'userid' => 102]);
    $psCtrl->index($req);
    $page = $rendered['params'];
    expect($page['totalCount'] === 1 && $page['mineCount'] === 1 && $page['problems'][0]['probid'] === 26,
        '已用于比赛的题目不能留在个人题库');
    foreach ([11, 27] as $pid) {
        try {
            $psCtrl->show($req, $pid);
            throw new RuntimeException('私题地址不能读取比赛题或他人的私题');
        } catch (NotFoundHttpException) {
        }
    }
    $db->insert('contestproblem', ['cid' => 4, 'probid' => 26, 'shortname' => 'Z', 'allow_submit' => 0,
        'allow_judge' => 0, 'lazy_eval_results' => 0]);
    $psCtrl->index($req);
    expect($rendered['params']['totalCount'] === 0, '组题后即使未开放提交也退出私人题库');
    $db->delete('contestproblem', ['cid' => 4, 'probid' => 26]);
    $psCtrl->index($req);
    expect(array_column($rendered['params']['problems'], 'probid') === [26], '解除最后一处组题关联后归还原作者');
    $req->query->replace(['q' => '#27', 'mine' => '0', 'page' => '999']);
    $req->headers->set('X-Requested-With', 'XMLHttpRequest');
    $psCtrl->index($req);
    expect(!$rendered['params']['problems'] && $rendered['params']['filteredCount'] === 0, '不能搜到别人的私有题');
} finally {
    $db->rollBack();
}

// 题目复用、赛程调整或重新评测时，按场次保留有效的赛时结果。
$db->beginTransaction();
try {
    $archive = $practice->archive('xmu-solo');
    expect(!$history->progress($archive), '未关联的历史成绩不能计入当前账号');
    $status = static fn(int $cid, int $team = 10) =>
        $practice->progress($archive, $team, [])[$cid]['problems'][11]['status'];
    expect($status(4) === 'official' && $status(4, 20) === 'tried' && $status(5) === 'untried',
        '不同队伍、不同场次分别统计');
    $db->insert('xmu_upsolve', ['submitid' => 101]);
    expect($status(4) === 'practice', '改期后落在赛时的补题仍应归为赛后通过');
    $config->verify = true;
    $db->update('judging', ['verified' => 0], ['submitid' => 101]);
    expect($status(4) === 'pending', '待审核不能提前显示通过');
    $db->update('judging', ['verified' => 1], ['submitid' => 101]);
    $db->insert('xmu_virtual_submission', ['submitid' => 101, 'vpid' => 1, 'cid' => 4, 'teamid' => 10, 'rel_time' => 30]);
    expect($status(4) === 'virtual', '虚拟赛提交也有补题标记，只计为虚拟赛通过');
    $db->update('submission', ['valid' => 0], ['submitid' => 101]);
    expect($status(4) === 'untried', '无效提交不计入进度');
} finally {
    $config->verify = false;
    $db->rollBack();
}

// 同一道题在多场比赛复用时，按题名检索仍需逐场检查提交可见性。
$checkRecords = static function (int $total, int $accepted) use ($psCtrl, $reqDetail, &$rendered): void {
    $req = Request::create('/public/submissions', 'GET', ['problem' => '鼓浪屿']);
    $req->attributes->set('xmu', $reqDetail->attributes->get('xmu'));
    $psCtrl->submissions($req);
    $items = $rendered['params']['items'];
    expect(count($items) === $total && count(array_filter($items, static fn($r) => $r['result'] === 'correct')) === $accepted,
        '评测列表只应返回当前可见的记录');
    foreach ($items as $item) {
        expect($item['shortname'] === ($item['cid'] === 20 ? 'B' : 'A'), '复用题目必须使用提交所属场次的题号');
    }
};
$checkRecords(4, 3);
$db->executeStatement("INSERT INTO contestproblem (cid, probid, shortname, allow_submit, allow_judge, lazy_eval_results)
                       VALUES (20, 11, 'B', 1, 1, 0)");
$db->executeStatement('UPDATE submission SET probid = 11 WHERE cid = 20');
$db->executeStatement("INSERT INTO judging (judgingid, cid, submitid, result, valid, uuid) VALUES
    (3, 20, 200, 'correct', 1, '00000000-0000-0000-0000-000000000003')");
$checkRecords(5, 3);
$db->update('contest', ['public' => 1, 'freezetime' => $now - 30, 'unfreezetime' => $now + 3600], ['cid' => 20]);
$checkRecords(5, 3);
// 已结束但未解冻的场次仍需提供评委榜单。展示期已结束时不能再给出切换入口。
$juryView = [];
$juryAuth = $mockContainer(['ROLE_JURY'], null, $juryView)->get('security.authorization_checker');
$jury = new XmuJuryExtension($db, $juryAuth);
$schedule = array_column($jury->schedule()['items'], null, 'cid');
expect($schedule[20]['stage'] === 'frozen' && $schedule[20]['active'], '评委列表应保留封榜状态与榜单入口');
expect($schedule[11]['stage'] === 'paused' && !$schedule[14]['active'], '评委列表须区分延期与停止展示');
$db->update('contest', ['freezetime' => null, 'unfreezetime' => null], ['cid' => 20]);
expect(array_column($jury->schedule()['items'], 'stage', 'cid')[20] === 'finished', '解冻后显示比赛结束');
$checkRecords(6, 4);
$db->update('contest', ['endtime' => $now + 3600], ['cid' => 20]);
$checkRecords(2, 1);
$registration->register(20, 10);
$checkRecords(1, 0);
$db->delete('xmu_contest_registration', ['cid' => 20, 'teamid' => 10]);
$db->update('contest', ['public' => 0, 'endtime' => $now - 1], ['cid' => 20]);
$db->delete('judging', ['judgingid' => 3]);
$db->executeStatement('UPDATE submission SET probid = 25 WHERE cid = 20');
$db->delete('contestproblem', ['cid' => 20, 'probid' => 11]);

// 从题库移除后，原场次和历史提交保留，但旧表单也不能把题加进新比赛。
$manageRef = new ReflectionClass(XmuManageContestController::class);
$manage = $manageRef->newInstanceWithoutConstructor();
$manageRef->getProperty('em')->setValue($manage, $em);
$manage->setContainer($mockContainer(['ROLE_ADMIN', 'IS_AUTHENTICATED_FULLY'], $noTeam, $dummyRendered));
$choices = $manageRef->getMethod('selectableProblems')->getClosure($manage);
$pickable = $manageRef->getMethod('pickableProblems')->getClosure($manage);
$blank = new Contest();
$existing = $em->find(Contest::class, 4);
expect(in_array(11, array_column($choices(101, null, $practice), 'probid'), true)
    && in_array(11, array_column($pickable(101, $blank, $practice), 'probid'), true), '归档题应能在新比赛中选择');
$db->insert('xmu_problem_deleted', ['probid' => 11]);
expect(!in_array(11, array_column($choices(101, null, $practice), 'probid'), true)
    && !in_array(11, array_column($pickable(101, $blank, $practice), 'probid'), true)
    && array_column($choices(101, $existing, $practice), 'removed', 'probid')[11] === true,
    '移除题目后仅原场次应保留该题');
try {
    $manageRef->getMethod('syncContestProblems')->invoke($manage, $blank, [11], [], 101, $practice);
    throw new RuntimeException('旧表单仍能添加已移除题目');
} catch (DomainException $error) {
    expect(str_contains($error->getMessage(), '已不可用'), '旧表单选题错误提示不明确');
}
try {
    $psCtrl->samples($reqDetail, 11);
    throw new RuntimeException('旧题库地址仍能读取已移除题目的样例');
} catch (NotFoundHttpException) {
}
$assertDenied(fn() => $psCtrl->contestTestcase($reqFile, 4, 'A', 1, 'in'), '已移除题目仍能下载单点数据');
$psCtrl->submissionDetail($reqDetail, 11, 101);
expect($rendered['params']['submission']['problem_deleted'] && $rendered['params']['submission']['result'] === 'correct'
    && !$rendered['params']['cases'], '保留提交详情时不应恢复题库数据入口');
$psCtrl->submissionDetail($historical, 11, 101);
expect($rendered['params']['submission']['problem_deleted'] && $rendered['params']['files'][0]['sourcecode'] === 'test-5',
    '从题库移除不应影响历史提交和原代码');
$db->delete('xmu_problem_deleted', ['probid' => 11]);

// 只在指定场次解析题号。同一题在别的比赛开放，也不允许回退或串场。
$entries = $practice->problems($practice->contest(4));
expect(XmuPractice::byLabel($entries, 'A')->getProbid() === 11, '按场内题号查题');
foreach (['11', 'B'] as $invalid) {
    try {
        XmuPractice::byLabel($entries, $invalid);
        throw new RuntimeException('全站主键和其他场次的题号均不能选题');
    } catch (NotFoundHttpException) {
    }
}
$db->executeStatement('UPDATE contest SET allow_submit = 0 WHERE cid = 5');
expect(!isset($practice->submittableProblems([4, 5])[5]), '本场暂停提交，不能回退到其他场次');
$db->executeStatement('UPDATE contest SET allow_submit = 1 WHERE cid = 5');
$db->executeStatement("INSERT INTO contestlanguage (cid, langid) VALUES (5, 'unavailable')");
expect(!isset($practice->submittableProblems([4, 5])[5]), '本场没有可用语言时不可提交');
$db->executeStatement("DELETE FROM contestlanguage WHERE cid = 5");

// #106 是跨题、跨赛的历史重号，#200 与私有比赛中另一题的有效本地提交重号。
$db->executeStatement("INSERT INTO problem (probid, externalid, name, timelimit, types) VALUES (12, 'p12', 'B', 1, 0)");
$db->executeStatement("INSERT INTO contestproblem (cid, probid, shortname, allow_submit, allow_judge, lazy_eval_results)
                       VALUES (5, 12, 'B', 1, 1, 0)");
foreach ([[4, 11, [102, 103, 104, 105, 106, 200]], [5, 11, [104]], [5, 12, [106]]] as [$cid, $pid, $ids]) {
    foreach ($ids as $id) {
        $db->insert('xmu_history_submission', ['cid' => $cid, 'source_id' => $id, 'slot' => 1, 'probid' => $pid,
            'rel_time' => 110, 'result' => 'correct']);
        $db->insert('xmu_history_detail', ['cid' => $cid, 'source_id' => $id, 'language' => 'C++',
            'sourcecode' => "test-$cid-$id", 'score' => 100, 'tests' => '[]']);
    }
}
$plain = $history->uniqueSubmissionCids([101, 102, 103, 104, 105, 106, 200]);
expect(!isset($plain[11][106]) && !isset($plain[12][106]) && !isset($plain[11][200]),
    '跨题重号时历史链接仍须保留场次和题号');
expect(!isset($plain[11][101]) && !isset($plain[11][102]) && !isset($plain[11][104]),
    '存在有效本地提交或多场历史同号时须在链接保留场次');
$short = static function (int $id, bool $poll = false) use ($psCtrl, $reqDetail): Response {
    $request = Request::create("/submission/$id", 'GET', $poll ? ['status_only' => '1'] : []);
    $request->attributes->set('xmu', $reqDetail->attributes->get('xmu'));
    return $psCtrl->shortSubmission($request, $id);
};
$missing = static function (int $id) use ($short): void {
    foreach ([false, true] as $poll) {
        try {
            $short($id, $poll);
            throw new RuntimeException("不可见、不存在或多义的提交 #$id 不能返回详情或判定");
        } catch (NotFoundHttpException) {
        }
    }
};
foreach ([103, 105] as $id) {
    expect(($plain[11][$id] ?? null) === 4, '唯一历史提交以及仅与无效本地记录同号的提交应使用无参链接');
    $psCtrl->submissionDetail(Request::create("/team/p/11/submission/$id"), 11, $id);
    expect($rendered['params']['files'][0]['sourcecode'] === "test-4-$id", '无参详情必须命中同一历史记录');
    $legacy = $rendered;
    $rendered = [];
    $short($id);
    expect($rendered === $legacy, '新旧详情应命中同一历史记录并保留原有权限');
}
foreach ([104, 106, 200, 999] as $id) {
    $missing($id);
}
foreach ([4, 5] as $cid) {
    $psCtrl->shortSubmission(Request::create("/submission/106?history=$cid"), 106);
    expect($rendered['params']['files'][0]['sourcecode'] === "test-$cid-106", '历史重号只需原场次与提交号');
}
$psCtrl->shortSubmission(Request::create('/submission/200?history=4'), 200);
expect($rendered['params']['files'][0]['sourcecode'] === 'test-4-200', '显式历史链接不应被另一题的私有提交遮挡');
try {
    $psCtrl->shortSubmission(Request::create('/submission/101?history=20'), 101);
    throw new RuntimeException('场次参数不能指向并无该提交的比赛');
} catch (NotFoundHttpException) {
}
// 替换第 2 点后，旧判定仍来自原运行记录，不能显示新测试点的文件或提供错误下载。
$db->executeStatement('UPDATE testcase SET deleted = 1, probid = NULL WHERE testcaseid = 2');
$db->executeStatement("INSERT INTO testcase (testcaseid, probid, ranknumber, sample, deleted, md5sum_input, md5sum_output)
    VALUES (6, 11, 2, 1, 0, 'm6', 'o6')");
$db->executeStatement("INSERT INTO testcase_content (testcaseid, input, output) VALUES (6, 'in6', 'out6')");
$short(102);
$prior = $rendered['params']['cases'];
expect(count($prior) === 4 && $prior[1]['runresult'] === 'wrong-answer' && (float)$prior[1]['runtime'] === 0.02
    && !$prior[1]['can_view_data'] && $prior[1]['input_data'] === null && $prior[1]['answer_data'] === null
    && $prior[0]['input_data'] === 'in1', '测试数据更新后，旧判定不能丢失或与新答案混用');
$db->executeStatement('DELETE FROM testcase_content WHERE testcaseid = 6');
$db->executeStatement('DELETE FROM testcase WHERE testcaseid = 6');
// 删除中间点会压紧现有序号，但原判定的点序、结果与下载目标不能串位。
$db->executeStatement('UPDATE testcase SET ranknumber = ranknumber - 1 WHERE probid = 11 AND ranknumber > 2 ORDER BY ranknumber');
$short(102);
$prior = $rendered['params']['cases'];
expect(array_map('intval', array_column($prior, 'ranknumber')) === [1, 2, 3, 4]
    && !$prior[1]['can_view_data'] && (float)$prior[1]['runtime'] === 0.02 && (float)$prior[2]['runtime'] === 0.03
    && (int)$prior[2]['download_rank'] === 2 && $prior[2]['input_data'] === 'in3',
    '删除中间点后历史判定编号重复，或下载指向其他测试点');
$db->executeStatement('UPDATE testcase SET ranknumber = ranknumber + 1 WHERE probid = 11 AND ranknumber >= 2 ORDER BY ranknumber DESC');
$db->executeStatement('UPDATE testcase SET deleted = 0, probid = 11 WHERE testcaseid = 2');
$config->verify = true;
$config->download = false;
$db->executeStatement('UPDATE judging SET verified = 0 WHERE submitid = 101');
$short(101);
$pending = $rendered['params'];
expect($pending['submission']['result'] === null && $pending['submission']['judgingid'] === null
    && $pending['submission']['output_compile'] === null && !$pending['cases'] && $pending['totalMs'] === null,
    '未审核的提交详情不得提前暴露结果、输出或运行数据');
expect(json_decode($short(101, true)->getContent(), true) === ['result' => null], '未审核的判定在轮询中保持待判');
expect(!$pending['files'] && $pending['sourceSize'] === $ownSize, '禁用本队下载时待判提交也应隐藏本队源码');
$psCtrl->setContainer($mockContainer(['ROLE_JURY'], $teamA, $rendered));
expect(json_decode($short(101, true)->getContent(), true) === ['result' => 'correct'], '评委可核对待审判定');
$short(101);
expect(count($rendered['params']['files']) === 1, '禁用本队下载时仍应保留评委的查看权限');
$config->download = true;
$psCtrl->setContainer($mockContainer(['ROLE_TEAM', 'IS_AUTHENTICATED_FULLY'], $teamA, $rendered));
$db->executeStatement('UPDATE judging SET verified = 1 WHERE submitid = 101');
expect(json_decode($short(101, true)->getContent(), true) === ['result' => 'correct'], '判定核准后对本人可见');
$config->verify = false;
$short(101);
expect($rendered['params']['cases'] === $ownCases, '本地有效提交优先，保留本人运行输出');
$short(102);
expect($rendered['params']['cases'] === $otherCases, '他人运行输出仍应隐藏');
foreach ([102 => 'wrong-answer', 105 => 'correct'] as $id => $result) {
    $status = $short($id, true);
    expect(json_decode($status->getContent(), true) === ['result' => $result] && !$status->isCacheable(),
        '本地与历史短链接轮询均只返回对应判定，不含源码');
}

$db->executeStatement('UPDATE contest SET freezetime = ? WHERE cid = 4', [$now - 4000]);
$missing(102);
$db->executeStatement('UPDATE contest SET freezetime = NULL WHERE cid = 4');
$db->insert('xmu_upsolve', ['submitid' => 101]);
$db->executeStatement('UPDATE xmu_virtual_participation SET endtime = ? WHERE vpid = 1', [$now + 3600]);
$short(101);
expect($rendered['params']['cases'] === $vpCases, '短链接不得在 VP 期间展开测试点');
foreach ([false, true] as $poll) {
    try {
        $short(105, $poll);
        throw new RuntimeException('同场 VP 期间不可读取历史详情或判定');
    } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) {
    }
}
// 补录正式身份会使旧 VP 失效，仍然保留原有计时记录。
$db->insert('xmu_contest_registration', ['cid' => 4, 'teamid' => 10]);
expect($short(105)->getStatusCode() === 200, '失效的 VP 不再阻止查看已公开的历史提交');
expect($psCtrl->contestTestcase($reqFile, 4, 'A', 1, 'in')->getStatusCode() === 200,
    '失效的 VP 不再阻止下载已公开的测试点');
$db->delete('xmu_contest_registration', ['cid' => 4, 'teamid' => 10]);
$db->delete('xmu_upsolve', ['submitid' => 101]);
$db->executeStatement('UPDATE xmu_virtual_participation SET endtime = ? WHERE vpid = 1', [$now - 1]);
$db->executeStatement('UPDATE contest SET endtime = ? WHERE cid = 20', [$now + 3600]);
$missing(105);
$assertDenied(fn() => $short(102), '赛时短链接不能访问他人提交');
$assertDenied(fn() => $short(102, true), '赛时短链接不能轮询他人提交');
try {
    $psCtrl->submissionDetail($historical, 11, 101);
    throw new RuntimeException('赛时不应通过历史深链查看已归档提交');
} catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) {
}

// 归档题单由真实的用户状态和 Twig 渲染。队伍与比赛可分别加载同一个组别。
$baseView = '{% block content %}{% endblock %}';
$views = new \Twig\Environment(new \Twig\Loader\ChainLoader([
    new \Twig\Loader\ArrayLoader(['team/base.html.twig' => $baseView, 'public/base.html.twig' => $baseView]),
    new \Twig\Loader\FilesystemLoader($webapp . '/templates'),
]));
$views->addFunction(new \Twig\TwigFunction('xmu_submit_label', XmuPractice::submitLabel(...)));
$views->addFunction(new \Twig\TwigFunction('xmu_receipt_language', XmuPractice::receiptLanguage(...)));
$views->addFunction(new \Twig\TwigFunction('xmu_contest_languages', XmuPractice::contestLanguages(...)));
foreach (['path', 'asset', 'csrf_token'] as $fn) {
    $views->addFunction(new \Twig\TwigFunction($fn, static fn($s) => '/' . $s));
}
$views->addFunction(new \Twig\TwigFunction('is_granted', static fn(array $ctx, string $role) =>
    in_array(strtolower(substr($role, 5)), $ctx['app']['user']?->getRoleList() ?? [], true), ['needs_context' => true]));
foreach (['printtime', 'printSize', 'problemBadge', 'xmu_contest_label', 'printTimeRelative', 'printResult'] as $filter) {
    $views->addFilter(new \Twig\TwigFilter($filter, static fn() => 'test'));
}
$historyView = 'xmu/partials/history_submission_list.html.twig';
$historyData = [
    'contest' => $practice->contest(4), 'problems' => $entries, 'allowDownload' => true,
    'historySubmissions' => [[
        'source_id' => 101, 'probid' => 11, 'shortname' => 'A', 'prob_name' => 'A',
        'rel_time' => 120, 'result' => 'correct', 'langid' => 'cpp', 'language' => 'C++', 'has_source' => true,
    ]],
];
$historyList = $views->render($historyView, $historyData);
expect(substr_count($historyList, 'data-ajax-modal href="/xmu_after_history_home"') === 4,
    'Home 历史提交的时间、题号、语言和判定都应打开原生详情，不能转到榜单代码或同号本机提交');
expect(!str_contains($historyList, '<strong>test</strong>'),
    'Home 历史提交的题号徽章应与原生提交表保持一致，不额外包一层 strong');
expect(str_contains($historyList, 'class="btn btn-light" href="/xmu_after_history_home?download=1"')
    && str_contains($historyList, 'fa fa-file-archive'), '有源码的历史记录应提供与本机提交相同的 ZIP 下载按钮');
$historyData['historySubmissions'][0]['has_source'] = false;
$noCode = $views->render($historyView, $historyData);
expect(!str_contains($noCode, 'download=1') && substr_count($noCode, '<td') === substr_count($historyList, '<td'),
    '缺少源码时保留下载列且不显示按钮');
$historyData['historySubmissions'][0]['has_source'] = true;
$historyData['allowDownload'] = false;
$disabled = $views->render($historyView, $historyData);
expect(!str_contains($disabled, 'download=1') && substr_count($disabled, '<td') + 1 === substr_count($historyList, '<td'),
    '关闭下载时与原生列表一起移除下载列');
expect(str_contains($views->render('xmu/partials/browser_tab.html.twig', ['pageTitle' => '编辑题目 ']), '<title>编辑题目</title>'),
    '浏览器标签标题应去掉尾随空格');
$navTemplate = file_get_contents($webapp . '/templates/xmu/navigation.html.twig');
expect(str_contains($navTemplate, "'xmu_after_history_home'"),
    '直接打开历史提交详情页时导航应保持归档赛视图');
$submitListTemplate = file_get_contents($webapp . '/templates/xmu/team/partials/submission_list.html.twig');
expect(str_contains($submitListTemplate, "not is_granted('ROLE_JURY') and not is_granted('ROLE_ADMIN')"),
    '管理员或评委在 Home 打开提交弹窗应沿用原生 team_submission 路由');
$submitDj = new class($teamA, $practice->contest(4)) extends DOMJudgeService {
    public function __construct(private readonly User $u, private readonly Contest $c) {}
    public function getUser(): ?User { return $this->u; }
    public function getCurrentContest(?int $teamId = null, bool $onlyPublic = false): ?Contest { return $this->c; }
};
$submitExt = new \App\Form\Extension\XmuSubmitExtension($submitDj);
$submitOptions = new \Symfony\Component\OptionsResolver\OptionsResolver();
$submitExt->configureOptions($submitOptions);
$submitProblemExt = new \App\Form\Type\XmuSubmitProblemExtension($submitDj, $practice, new RequestStack());
$submitProblemExt->configureOptions($submitOptions);
$resolvedSubmitOptions = $submitOptions->resolve();
expect($resolvedSubmitOptions['csrf_token_id'] === 'xmu_submit_101_10_4',
    'XmuSubmitProblemExtension 不应覆盖 XmuSubmitExtension 绑定用户、队伍和场次的 csrf_token_id');
$kernel = new class implements HttpKernelInterface {
    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        return new Response();
    }
};

// API 在相同题号下只解析当前比赛的题目。内部事件和评测机仍使用 DOMjudge 原始标识。
$api = new XmuContestProblemApi($db, new RequestStack(),
    $mockContainer(['ROLE_TEAM'], $teamA, $dummyRendered)->get('security.authorization_checker'));
$problemApi = (new ReflectionClass(ProblemController::class))->newInstanceWithoutConstructor();
$submitApi = (new ReflectionClass(SubmissionController::class))->newInstanceWithoutConstructor();
$apiRequest = Request::create('/api/contests/c4/problems/A');
$apiRequest->attributes->add(['xmu' => ['teamId' => 10], 'cid' => 'c4', 'id' => 'A']);
$apiEvent = new ControllerArgumentsEvent($kernel, [$problemApi, 'singleAction'], [$apiRequest, 'A'], $apiRequest, HttpKernelInterface::MAIN_REQUEST);
$api->resolve($apiEvent);
expect($apiEvent->getArguments()[1] === 'p11', '选手 API 应先按场内题号解析题目');
$apiResponse = new JsonResponse(['probid' => 11, 'id' => 'p11', 'label' => 'A',
    'statement' => [['href' => 'contests/c4/problems/p11/statement']]]);
$api->problems(new ResponseEvent($kernel, $apiRequest, HttpKernelInterface::MAIN_REQUEST, $apiResponse));
$json = json_decode($apiResponse->getContent(), true);
expect(!isset($json['probid']) && $json['id'] === 'A' && $json['statement'][0]['href'] === 'contests/c4/problems/A/statement',
    '选手 API 的返回值和题面链接不应暴露题目主键或外部标识');
$apiSubmit = static function (string $cid, string $problem, int $type = HttpKernelInterface::MAIN_REQUEST)
    use ($kernel, $api, $submitApi): AddSubmission {
    $request = Request::create("/api/v4/contests/$cid/submissions", 'POST');
    $request->attributes->add(['xmu' => ['teamId' => 10], 'cid' => $cid]);
    $payload = new AddSubmission(problemId: $problem, languageId: 'cpp');
    $event = new ControllerArgumentsEvent($kernel, [$submitApi, 'addSubmissionAction'], [$payload, $request, null], $request, $type);
    $api->resolve($event);
    return $event->getArguments()[0];
};
expect($apiSubmit('c4', 'A')->problemId === 'p11' && $apiSubmit('c20', 'A')->problemId === 'p25',
    '两场比赛的 A 题不能串题');
expect($apiSubmit('c4', 'p11', HttpKernelInterface::SUB_REQUEST)->problemId === 'p11', '内部请求沿用原始标识');
foreach (['11', 'p11', 'B'] as $other) {
    try {
        $apiSubmit('c4', $other);
        throw new RuntimeException('选手 API 不得通过旧题号或其他场次的题号提交');
    } catch (NotFoundHttpException) {
    }
}
$db->insert('xmu_person', ['userid' => 600, 'student_number' => 'test600', 'college' => '测试学院',
    'full_name' => '测试选手', 'gender' => '其他']);
$db->insert('xmu_roster', ['teamid' => 90, 'seat' => 1, 'userid' => 600]);
$formRef = new ReflectionClass(\App\Controller\XmuPracticeSubmitController::class);
$formCtrl = $formRef->newInstanceWithoutConstructor();
$formRef->getProperty('practice')->setValue($formCtrl, $practice);
$formRef->getProperty('registration')->setValue($formCtrl, $registration);
$checkArchive = static function (
    array $roles, ?string $category, string $group, bool $submit, ?string $prompt = null, int $uid = 600
) use ($practiceCtrl, $practiceCtrlRef, $mockContainer, $setUserId, $makeUser, $em, $kernel, $views, $formCtrl): void {
    $newCategory = static function (string $group): \App\Entity\TeamCategory {
        $category = (new \App\Entity\TeamCategory())->setExternalid($group);
        (new ReflectionProperty($category, 'categoryid'))->setValue($category, $group === 'xmu-solo' ? 1 : 2);
        return $category;
    };
    $user = null;
    if ($roles) {
        $user = new class($roles) extends User {
            public function __construct(private array $testRoles) { parent::__construct(); }
            public function getRoleList(): array { return $this->testRoles; }
        };
        $setUserId($user, $uid);
        if ($category) {
            $team = $makeUser(60, 't60')->getTeam();
            $user->setTeam($team->setCategory($newCategory($category)));
        }
    }
    $contest = (new \App\Entity\Contest())->addTeamCategory($newCategory($group));
    $request = Request::create('/practice/4');
    $request->attributes->set('_route', 'xmu_after_view');
    $unused = [];
    $container = $mockContainer(array_map(static fn($r) => 'ROLE_' . strtoupper($r), $roles), $user, $unused);
    $practiceCtrl->setContainer($container);
    $identity = new \App\EventListener\XmuIdentity($em, $container->get('security.token_storage'));
    $identity->activate(new ControllerArgumentsEvent($kernel, static fn() => null, [], $request, HttpKernelInterface::MAIN_REQUEST));
    $state = $request->attributes->get('xmu');
    $teamId = $practiceCtrlRef->getMethod('teamId')->invoke($practiceCtrl, $contest, $request);
    $params = [
        'app' => ['user' => $user, 'request' => $request], 'tab' => 'upsolve', 'teamId' => $teamId, 'state' => $state,
        'event' => ['cid' => 4, 'teamCategories' => $contest->getTeamCategories(), 'allowSubmit' => true,
            'freezeData' => ['started' => true, 'stopped' => true]],
        'problems' => [['probid' => 11, 'shortname' => 'A', 'allowJudge' => true, 'problem' => ['name' => '测试题', 'attachments' => []]]],
    ];
    $html = $views->render('xmu/practice.html.twig', $params);
    $label = implode(',', $roles) . " $category / $group";
    expect(str_contains($html, '测试题') && str_contains($html, 'href="/xmu_after_form"') === $submit,
        "归档题卡或补题权限异常 $label");
    if ($submit && in_array('team', $roles, true)) {
        $locked = $views->render('xmu/practice.html.twig', $params + ['registeredLiveCid' => 3]);
        expect(str_contains($locked, '测试题') && str_contains($locked, 'href="/team_index"')
            && !str_contains($locked, 'href="/xmu_after_form"'), "已报名参赛时只给看题及返回当前比赛入口 $label");
    }
    // 归档赛 4 为个人赛。使用不存在的题号，获准后才检查题目，不创建提交。
    if ($group === 'xmu-solo') {
        $formCtrl->setContainer($container);
        $request = Request::create('/team/practice/4/submit/ZZ');
        $request->attributes->add(['_route' => 'xmu_after_form', 'xmu' => $state]);
        try {
            $formCtrl->submit($request, 4, 'ZZ');
            throw new RuntimeException('不存在的题目不应打开补题表单');
        } catch (NotFoundHttpException) {
            expect($submit, "未获准的身份通过了补题授权 $label");
        } catch (AccessDeniedException) {
            expect(!$submit, "个人组别匹配却不能补题 $label");
        }
    }
    // 已登录但没有参赛身份时，不应出现要求切换账号的提示或报名操作。
    $account = $state['category'] ?? null;
    $rows = [
        'juryList' => false, 'accountGroup' => $account, 'isAdmin' => (bool)array_intersect($roles, ['admin', 'jury']),
        'xmu_divisions' => ['xmu-solo' => '个人赛', 'xmu-team' => '团队赛'],
        'archive' => [4 => true, 5 => true], 'virtualStates' => [4 => ['state' => 'upcoming'], 5 => ['state' => 'live']],
        'entries' => [
            3 => ['group' => $group, 'contest' => ['cid' => 3, 'starttimeEnabled' => true,
                'freezeData' => ['started' => false, 'stopped' => false]]],
            4 => ['group' => $group, 'contest' => ['cid' => 4, 'starttimeEnabled' => true,
                'freezeData' => ['started' => true, 'stopped' => true, 'showFrozen' => false]]],
            5 => ['group' => $group, 'contest' => ['cid' => 5, 'starttimeEnabled' => true,
                'freezeData' => ['started' => true, 'stopped' => true, 'showFrozen' => false]]],
        ],
    ];
    $list = $views->render('xmu/partials/contest_list.html.twig', $rows);
    expect(str_contains($list, 'xmu-contest-action-col') === ($account !== null)
        && str_contains($list, '仅限') === ($account !== null && $account !== $group)
        && str_contains($list, 'action="/xmu_contest_register"') === ($account === $group),
        "比赛列表身份与报名入口不符 $label");
    if ($account === $group) {
        $paused = $rows;
        $paused['entries'][3]['contest']['starttimeEnabled'] = false;
        $paused['entries'][3]['contest']['endtime'] = 123456789;
        $deferred = $views->render('xmu/partials/contest_list.html.twig', $paused);
        expect(str_contains($deferred, '延期开赛') && !str_contains($deferred, '123456789')
            && str_contains($deferred, 'action="/xmu_contest_register"'), "延期场次应隐藏旧时间并保留报名 $label");
        $frozen = $rows;
        unset($frozen['archive'][5], $frozen['virtualStates'][5]);
        $frozen['entries'][5]['contest']['freezeData']['showFrozen'] = true;
        $frozen['entries'][5]['contest']['freezeData']['showFinal'] = false;
        $frozen['entries'][5]['frozenBoard'] = true;
        $frozen['registered'] = [5 => true];
        expect(str_contains($views->render('xmu/partials/contest_list.html.twig', $frozen), 'href="/team_scoreboard"'),
            "延迟解冻时已报名队伍保留封榜入口 $label");
        $frozen['registered'] = [];
        $frozenList = $views->render('xmu/partials/contest_list.html.twig', $frozen);
        expect(!str_contains($frozenList, 'href="/team_scoreboard"') && str_contains($frozenList, '封榜中')
            && substr_count($frozenList, 'action="/xmu_contest_register"') === 1,
            "延迟解冻时无资格队伍不能获得封榜入口 $label");
    }
    $available = array_replace($rows, ['virtualStates' => [], 'officialEnded' => [5 => true]]);
    $start = $views->render('xmu/partials/contest_list.html.twig', $available);
    expect(substr_count($start, 'method="post" action="/xmu_virtual_start"') === (int)($account === $group)
        && str_contains($start, 'value="/virtual-start-4"') === ($account === $group)
        && !str_contains($start, '/virtual-start-5') && !str_contains($start, 'xmu_virtual_setup'),
        "只有未正式参赛的同组选手能确认开始虚拟参赛 $label");
    if ($account === $group && $group === 'xmu-solo') {
        $incomplete = $views->render('xmu/partials/contest_list.html.twig', $available + ['needsProfile' => true]);
        expect(!str_contains($incomplete, 'xmu_virtual_start') && str_contains($incomplete, '完善资料'),
            '未完善资料的个人账号必须先核对参赛身份');
        expect(str_contains($start, 'formmethod="dialog"') && str_contains($start, 'name="confirm" value="1"'),
            '开赛应有取消和确认按钮');
        foreach ([18000 => '5:00', 18600 => '5:10', 63 => '0:01:03', 90000 => '25:00'] as $duration => $time) {
            $available['entries'][4]['contest']['starttime'] = 3600;
            $available['entries'][4]['contest']['endtime'] = 3600 + $duration;
            $dialog = $views->render('xmu/partials/contest_list.html.twig', $available);
            expect(str_contains($dialog, '<dd>ICPC</dd>') && str_contains($dialog, "<dd>$time</dd>"),
                "虚拟参赛确认框应按实际时长显示 $time");
        }
    }
    foreach ([['hasLiveContest' => true], ['virtualConflicts' => [4 => XmuContestRegistration::CONFLICT]]] as $block) {
        $blocked = $views->render('xmu/partials/contest_list.html.twig', $available + $block);
        expect(!str_contains($blocked, 'xmu_virtual_start') && !str_contains($blocked, '预约虚拟赛'),
            "正式赛或赛程冲突时不能开赛或预约 $label");
    }
    if ($account !== null && $account !== $group) {
        expect(str_contains($list, '查看预约') && str_contains($list, '查看虚拟赛'), '改组后既有虚拟赛应可查看');
        $rows['registered'] = [3 => true];
        $listed = $views->render('xmu/partials/contest_list.html.twig', $rows);
        expect(str_contains($listed, '已报名') && str_contains($listed, '仅限')
            && !str_contains($listed, 'href="/public_problems"'), '改组后保留报名状态，不显示入场链接');
    }
    foreach (['登录后补题', '完善资料后补题', '请使用个人账号补题', '请使用队伍账号补题'] as $text) {
        expect(str_contains($html, $text) === ($text === $prompt), "归档页提示异常 $label $text");
    }
};
$checkArchive([], null, 'xmu-solo', false, '登录后补题');
$checkArchive(['team'], 'xmu-solo', 'xmu-solo', true);
$checkArchive(['team', 'balloon'], 'xmu-solo', 'xmu-solo', true);
$checkArchive(['team'], 'xmu-team', 'xmu-team', true);
$checkArchive(['team'], 'xmu-solo', 'xmu-solo', false, '完善资料后补题', 601);
$checkArchive(['team'], 'xmu-team', 'xmu-solo', false, '请使用个人账号补题');
$checkArchive(['team'], 'xmu-solo', 'xmu-team', false, '请使用队伍账号补题');
$checkArchive(['admin'], null, 'xmu-solo', false);
$checkArchive(['balloon'], null, 'xmu-solo', false);
foreach (['jury', 'admin', 'judgehost'] as $role) {
    $checkArchive(['team', $role], 'xmu-solo', 'xmu-solo', false);
}

echo "提交记录隔离、历史同号提交与测试点权限检查全部通过。\n";
