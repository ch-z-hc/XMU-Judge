<?php declare(strict_types=1);

// php tests/contest_access_guards.php [webapp 目录]。只借用类库，不启动内核或连接数据库。
namespace App\Utils;

// 固定 Utils::now()，可精确检查开放和停用的边界。
function microtime(bool $asFloat): float { return 2_000_000_000.0; }

namespace App\Service;

use App\Controller\XmuContestsController;
use App\Entity\{Contest, Problem, Team, TeamCategory, User};
use App\EventListener\{XmuContestRegistrationListener, XmuSubmissionAccessListener};
use App\Form\Extension\{XmuContestChoiceExtension, XmuProblemUploadExtension};
use App\Utils\Utils;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Decorator\EntityManagerDecorator;
use Doctrine\ORM\EntityRepository;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\{Request, RequestStack, Response};
use Symfony\Component\HttpFoundation\Session\{Session, Storage\MockArraySessionStorage};
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\{Storage\TokenStorage, UsernamePasswordToken};
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\{CsrfTokenManager, TokenStorage\SessionTokenStorage};
use ZipArchive;

require_once ($argv[1] ?? '/var/lib/xmu-judge/domserver/webapp') . '/vendor/autoload.php';

// 只记录通过校验后交给原生导入器的文件名，避免写入题库。
class ImportProblemService
{
    public ?string $imported = null;
    public function __construct(protected EntityManagerDecorator $em) {}
    public function importZippedProblem(
        ZipArchive $zip, string $clientName, ?Problem $problem = null, ?Contest $contest = null, ?array &$messages = []
    ): ?Problem {
        $this->imported = $clientName;
        $messages = ['info' => [], 'warning' => [], 'danger' => []];
        return $problem;
    }
}

foreach (['Service/XmuContestRegistration', 'Service/XmuPractice', 'EventListener/XmuContestEntry',
    'EventListener/XmuContestRegistrationListener', 'EventListener/XmuSubmissionAccessListener',
    'Controller/XmuContestsController', 'Form/Extension/XmuContestChoiceExtension',
    'Form/Extension/XmuProblemUploadExtension', 'Service/XmuImportProblemService'] as $file) {
    require_once __DIR__ . "/../extension/src/$file.php";
}

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new \RuntimeException($message);
    }
}

check(XmuContestChoiceExtension::label('训练赛 · Solo', 'xmu-solo') === '训练赛', '比赛列表已有组别，不重复显示');
check(XmuContestChoiceExtension::label('训练赛 · 团队场', 'xmu-team') === '训练赛', '旧组别名称与列表使用相同的称谓');
check(XmuContestChoiceExtension::label('训练赛 · Team', 'xmu-solo') === '训练赛（团队赛）', '组别不同时保留原有信息');
check(XmuContestChoiceExtension::label('训练赛 · Team') === '训练赛（团队赛）', '独立入口保留组别');
check(XmuContestChoiceExtension::label('校赛 · 决赛') === '校赛 决赛', '兼容旧比赛名称中的分隔符');

$db = new class extends Connection {
    public array $registered = [];
    public array $invited = [];
    public array $row = [];
    public bool $live = true;
    private bool $locked = false;

    public function __construct() {}
    public function transactional($func): mixed
    {
        $this->locked = true;
        try {
            return $func($this);
        } finally {
            $this->locked = false;
        }
    }
    public function isTransactionActive(): bool { return $this->locked; }
    public function getTransactionNestingLevel(): int { return (int)$this->locked; }
    public function fetchAssociative($sql, $params = [], $types = []): array|false
    {
        if (str_contains($sql, 'FROM submission WHERE submitid = ?')) {
            return ['teamid' => 7, 'cid' => $params[0] === 101 ? 1 : 2];
        }
        check($this->locked && $params === [2] && str_contains($sql, 'WHERE cid = ? AND enabled = 1 LOCK IN SHARE MODE'),
            '报名必须在事务内锁定启用的目标比赛');
        return $this->row['enabled'] ? $this->row : false;
    }
    public function fetchOne($sql, $params = [], $types = []): mixed
    {
        if (str_contains($sql, 'FROM contestteam ')) {
            check(!$this->locked || str_ends_with($sql, 'LOCK IN SHARE MODE'), '事务内必须锁定本队授权');
            return isset($this->invited[$params[0]][$params[1]]);
        }
        return match (true) {
            str_contains($sql, 'FROM xmu_contest_registration') => isset($this->registered[$params[0]][$params[1]]),
            str_contains($sql, 'FROM contest') => $this->live,
            str_contains($sql, 'FROM team WHERE teamid') => true,
            str_contains($sql, 'MAX(submitid)') => 0,
        };
    }
    public function fetchFirstColumn($sql, $params = [], $types = []): array
    {
        if (str_contains($sql, 'FROM contestteam ')) {
            [$teamId, $cids] = $params;
            return array_filter($cids, fn(int $cid) => isset($this->invited[$cid][$teamId]));
        }
        return str_contains($sql, 'FROM xmu_contest_registration') && isset($this->registered[2][$params[0]]) ? [2] : [];
    }
    public function fetchAllKeyValue($sql, $params = [], $types = []): array { return []; }
    public function fetchAllAssociative($sql, $params = [], $types = []): array { return []; }
    public function insert($table, $data, $types = []): int
    {
        check($this->locked && $table === 'xmu_contest_registration' && $data === ['cid' => 2, 'teamid' => 7]
            && !$this->registered, '只能为本队在事务内报名一次');
        $this->registered[2][7] = true;
        return 1;
    }
    public function executeStatement($sql, $params = [], $types = []): int { return 0; }
    public function fetchNumeric($sql, $params = [], $types = []): array { return [0, 0]; }
};
$now = Utils::now();
$solo = (new TeamCategory())->setExternalid('xmu-solo');
$team = (new Team())->setTeamid(7)->setExternalid('ours')->setCategory($solo);
$user = (new User())->setEnabled(true)->setTeam($team);
$makeContest = static function (int $cid, string $id, int $activation, int $end) use ($now, $solo): Contest {
    $contest = (new Contest())->setExternalid($id)->setPublic(true)->setEnabled(true)->addTeamCategory($solo)
        ->setActivatetime((string)($now + $activation))->setStarttimeEnabled(true)
        ->setStarttime($now + $activation + 10)->setEndtime((string)($now + $end));
    (new \ReflectionProperty($contest, 'cid'))->setValue($contest, $cid);
    return $contest;
};
$old = $makeContest(1, 'past', -600, -120);
$live = $makeContest(2, 'live', -90, 600);
$other = $makeContest(3, 'other', -100, 300);
$dj = new class($user, [1 => $old, 2 => $live, 3 => $other]) extends DOMJudgeService {
    public ?Contest $current = null;
    public ?Contest $teamContest = null;
    public function __construct(public ?User $user, public array $contests) {}
    public function getUser(): ?User { return $this->user; }
    public function getContest(int $cid): ?Contest { return $this->contests[$cid] ?? null; }
    public function getCurrentContest(?int $onlyOfTeam = null, bool $onlyPublic = false): ?Contest
    {
        check($onlyPublic ? $onlyOfTeam === null : $onlyOfTeam === 7, '必须按公开或本队范围读取当前比赛');
        return $onlyPublic ? $this->current : ($this->teamContest ?? $this->current);
    }
    public function getCurrentContests(?int $onlyOfTeam = null, bool $alsofuture = false,
        bool $onlyPublic = false, bool $honorCookie = false): array
    {
        check($onlyPublic && $onlyOfTeam === null && !$alsofuture, '榜单必须从当前公开场次选赛');
        return $this->contests;
    }
};
$em = new class($db, $live) extends EntityManagerDecorator {
    public function __construct(private Connection $db, private Contest $live) {}
    public function getConnection(): Connection { return $this->db; }
    public function getRepository($className): EntityRepository
    {
        return new class($this->live) extends EntityRepository {
            public function __construct(private Contest $live) {}
            public function findOneBy(array $criteria, ?array $orderBy = null): ?object
            {
                return $criteria === ['externalid' => 'live'] ? $this->live : null;
            }
        };
    }
};
$kernel = new class implements HttpKernelInterface {
    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        throw new \LogicException('离线测试不分发请求');
    }
};
$auth = new class implements AuthorizationCheckerInterface {
    public string $role = 'ROLE_TEAM';
    public function isGranted(mixed $attribute, mixed $subject = null): bool { return $attribute === $this->role; }
};
$stack = new RequestStack();
$csrf = new CsrfTokenManager(storage: new SessionTokenStorage($stack));
$reg = new XmuContestRegistration($db);
$db->invited = [4 => [7 => true], 5 => [8 => true]];
$list = [
    2 => $live,
    3 => $makeContest(3, 'registered', -90, 600)->setPublic(false),
    4 => $makeContest(4, 'invited', -90, 600)->setPublic(false),
    5 => $makeContest(5, 'unlisted', -90, 600)->setPublic(false)->setOpenToAllTeams(true),
];
check(array_keys($reg->visibleContests(7, $list, [3 => true])) === [2, 3, 4],
    '比赛列表应当保留公开、已报名和明确邀请的场次，排除只邀请其他队伍的同组比赛');
check(array_keys($reg->visibleContests(8, $list, [])) === [2, 5], '非公开场次的邀请按本队判断');
$db->invited = [];
$guard = new XmuContestRegistrationListener($dj, $em, $reg, $auth, $csrf);
$practice = (new \ReflectionClass(XmuPractice::class))->newInstanceWithoutConstructor();
(new \ReflectionProperty($practice, 'em'))->setValue($practice, $em);
$submissions = new XmuSubmissionAccessListener($dj, $practice, $reg, $auth);
$run = static function (string $route, array $query = [], string $method = 'GET', array $attrs = [], bool $submission = false)
    use ($kernel, $guard, $submissions): string {
    $request = Request::create(str_starts_with($route, 'v4_') ? '/api/v4/contests/live/problems' : '/', $method);
    $request->query->replace($query); // POST 的查询串也必须在 URL 中。
    $request->attributes->add($attrs + ['_route' => $route, 'xmu' => ['category' => 'xmu-solo'], 'teamId' => 'ours']);
    $event = new ControllerArgumentsEvent($kernel, static fn() => 'ok', [], $request, HttpKernelInterface::MAIN_REQUEST);
    try {
        if ($submission) {
            $submissions->guardLiveSubmissions($event);
        } else {
            $guard->guardContestAccess($event);
        }
        $result = $event->getController()();
        return $result instanceof Response ? $result->getContent() : $result;
    } catch (AccessDeniedException $e) {
        return $e->getMessage();
    }
};

$denied = XmuContestRegistrationListener::DENIED_MESSAGE;
$stale = ['cid' => '1'];
$dj->current = $live;
foreach (['public_index' => ['static' => '1'], 'public_scoreboard_data_zip' => []] as $route => $flags) {
    foreach (['GET', 'HEAD', 'POST'] as $method) {
        foreach ([[], ['contest' => ''], ['contest' => 'missing'], ['contest' => '0']] as $query) {
            check($run($route, $flags + $stale + $query, $method) === $denied, "$method $route 必须回退到当前公开场次");
        }
        check($run($route, $flags + ['contest' => 'past', 'cid' => '2'], $method) === 'ok', "$route 应允许已结束的目标");
        $dj->current = $old;
        foreach (['2', 'live', 'auto'] as $id) {
            check($run($route, $flags + $stale + ['contest' => $id], $method) === $denied, "$method $route 未拦截 $id");
        }
        $dj->current = $live;
    }
}
foreach (['', '0', 'false', 'off'] as $flag) {
    check($run('public_index', $stale + ['static' => $flag, 'contest' => 'past']) === $denied, '非静态榜仍会读取当前比赛');
    $dj->current = $old;
    check($run('public_index', $stale + ['static' => $flag, 'contest' => 'live']) === $denied, '带 static 时也须检查指定场次');
    $dj->current = $live;
}
foreach (['team_index', 'team_problems', 'team_scoreboard', 'public_index', 'public_problems'] as $route) {
    check($run($route, $stale) === 'ok', "$route 应能切换到已结束比赛");
    check($run($route, $stale, 'HEAD') === $denied && $run($route, $stale, 'POST') === $denied, "$route 仅 GET 可切换");
    $dj->current = $old;
    check($run($route, ['cid' => '2']) === $denied, "$route 应校验切换目标");
    $dj->current = $live;
}
check($run('team_index', $stale, attrs: ['xmu' => null]) === $denied, '缺少参赛身份时不会重定向切换比赛');
check($run('public_index', ['contest' => 'past']) === $denied, '普通榜单忽略 contest');
$dj->teamContest = $old;
check($run('team_print', ['cid' => '2']) === 'ok' && $run('public_problems', $stale, 'HEAD') === $denied,
    '队伍和公开页面分别按各自的当前比赛校验');
$dj->teamContest = null;
foreach (['team_clarification', 'team_clarification_add', 'team_clarification_by_prob', 'team_print', 'team_submit',
    'team_problem_statement', 'public_problem_attachment', 'team_contest_problemset', 'public_contest_problemset',
    'public_submissions', 'public_submissions_data_cell', 'public_submissions_data'] as $route) {
    foreach (['GET', 'POST', 'HEAD'] as $method) {
        check($run($route, $stale, $method) === $denied, "$method $route 不能用旧 cid 绕过当前比赛");
    }
}
check($run('team_ajax_updates', $stale) === '{"unread_clarifications":[]}', '未报名时轮询须返回空澄清');
check($run('team_team') === 'ok' && $run('public_team') === 'ok', '个人页不受报名限制');
foreach (['team_change_contest', 'public_change_contest'] as $route) {
    check($run($route, $stale, attrs: ['contestId' => 2]) === $denied, "$route 应校验路径中的切换目标");
}
foreach (['live', '2'] as $id) {
    check($run('v4_app_api_problem_list', $stale, attrs: ['cid' => $id]) === $denied, 'API 只看路径场次');
}
foreach (['ROLE_JUDGEHOST', 'ROLE_API_READER'] as $role) {
    $auth->role = $role;
    check($run('v4_app_api_problem_list', attrs: ['cid' => 'live']) === 'ok', '保留 API 特权');
}
foreach (['ROLE_ADMIN', 'ROLE_JURY'] as $role) {
    $auth->role = $role;
    check($run('team_print') === 'ok' && $run('public_submissions_data', submission: true) === 'ok', '保留管理权限');
}
$auth->role = 'ROLE_TEAM';
$blocked = XmuSubmissionAccessListener::DENIED_MESSAGE;
check($run('public_submissions', ['cid' => '2'], submission: true) === $blocked, '未报名进行中比赛时不能读取赛时公开提交');
$db->registered = [2 => [7 => true]];
check($run('team_print', $stale, 'POST') === 'ok' && $run('public_index', ['static' => 'yes', 'contest' => 'auto']) === 'ok',
    '已报名可进入本场，auto 按激活时间选赛');
check($run('public_index', ['static' => '1', 'contest' => 'other']) === $denied, '已报名场次不能代替另一场');
$wrong = ['xmu' => ['category' => 'xmu-team']];
check($run('team_print', $stale, 'POST', $wrong) === '账号与比赛组别不符。', '改组后即使报名也须拒绝');
check($run('public_index', ['static' => '1', 'contest' => 'live'], attrs: $wrong) === '账号与比赛组别不符。',
    '不能借静态榜访问改组后的场次');
check($run('team_ajax_updates', $stale) === 'ok', '同组已报名时保留正常轮询');
$dj->contests[4] = $makeContest(4, 'private', -50, 300)->setPublic(false);
$dj->contests[5] = $makeContest(5, 'disabled', -30, 300)->setEnabled(false);
check($run('public_index', ['static' => '1', 'contest' => 'auto']) === 'ok', 'auto 应跳过未公开或未启用的比赛');
$dj->contests = [6 => $makeContest(6, '2', -120, 300), 2 => $live];
check($run('public_index', ['static' => '1', 'contest' => '2']) === $denied, '数字外部 ID 与 cid 重名时按原生顺序匹配');
$dj->contests = [3 => $other, 2 => $live, 1 => $old];
check($run('public_scoreboard_data_zip', ['contest' => 'live']) === $denied, 'ZIP 内无 Cookie 的提交子请求会选第一场');

foreach (['public_submissions', 'public_submissions_data_cell'] as $route) {
    foreach (['GET', 'HEAD', 'POST'] as $method) {
        foreach ([$old, $other, null] as $current) {
            $dj->current = $current;
            check($run($route, ['cid' => '2'], $method, submission: true) === $blocked, "$method $route 不能伪造当场 cid");
        }
        $dj->current = $live;
        check($run($route, [], $method, submission: true) === 'ok', "$method $route 应允许本场本人");
        check($run($route, ['cid' => '2'], $method, ['teamId' => 'theirs'], true) === $blocked, '不能读取其他队伍');
    }
}
check($run('public_submissions_data', submission: true) === $blocked, '赛时不得读取全部提交');
check($run('public_submissions_data', method: 'POST', submission: true) === $blocked, '更改方法不能读取全部提交');
foreach (['team_submission', 'team_submission_download'] as $route) {
    foreach (['GET', 'HEAD', 'POST'] as $method) {
        check($run($route, method: $method, attrs: ['submitId' => 101], submission: true) === $blocked,
            "$method $route 赛时不得跨场查看或下载旧提交");
        check($run($route, method: $method, attrs: ['submitId' => 201], submission: true) === 'ok',
            "$method $route 赛时允许查看或下载当场本人提交");
    }
}
check($run('v4_app_api_submission_addsubmission', method: 'POST', submission: true) === 'ok', 'API 提交代码不受影响');
$db->live = false;
check($run('public_submissions_data', submission: true) === 'ok', '赛后不拦截');

// 用真实 CSRF 令牌直接调用报名控制器。实体和事务内读到的记录可分别变化。
$request = Request::create('/team/contests/2/register', 'POST');
$request->setSession(new Session(new MockArraySessionStorage()));
$stack->push($request);
$request->attributes->set('xmu', ['category' => 'xmu-solo', 'teamId' => 7]);
$request->request->set('_token', $csrf->getToken('contest-register-2')->getValue());
$tokens = new TokenStorage();
$tokens->setToken(new UsernamePasswordToken($user, 'main', ['ROLE_TEAM']));
$services = new Container();
$services->set('request_stack', $stack);
$services->set('security.csrf.token_manager', $csrf);
$services->set('security.token_storage', $tokens);
$services->set('router', new class {
    public function generate(string $route): string { return '/' . $route; }
});
$controller = new XmuContestsController();
$controller->setContainer($services);
$post = static function () use ($controller, $request, $dj, $reg): string {
    try {
        $response = $controller->register($request, 2, $dj, $reg);
        $messages = $request->getSession()->getFlashBag()->all();
        $target = isset($messages['warning']) ? '/xmu_problemset' : '/xmu_contests';
        check($response->isRedirect($target) && $response->getStatusCode() === 303, '报名应返回比赛列表，已结束则转到题库');
        return $messages['danger'][0] ?? array_key_first($messages);
    } catch (NotFoundHttpException) {
        return '404';
    }
};
$open = ['enabled' => 1, 'public' => 1, 'activatetime' => $now, 'deactivatetime' => null,
    'starttime_enabled' => 1, 'starttime' => $now + 10, 'endtime' => $now + 100];
$fromRow = static function (array $row) use ($makeContest): Contest {
    $contest = $makeContest(2, 'live', 0, 100)->setEnabled((bool)$row['enabled'])->setPublic((bool)$row['public'])
        ->setActivatetime((string)$row['activatetime'])->setStarttimeEnabled((bool)$row['starttime_enabled'])
        ->setStarttime($row['starttime'])->setEndtime((string)$row['endtime']);
    if ($row['deactivatetime'] !== null) {
        $contest->setDeactivatetime((string)$row['deactivatetime']);
    }
    return $contest;
};
$db->registered = [];
$db->invited = [1 => [7 => true], 2 => [8 => true]];
foreach (['未启用' => ['enabled' => 0], '尚未激活' => ['activatetime' => $now + 1],
    '刚好停用' => ['deactivatetime' => $now], '已经停用' => ['deactivatetime' => $now - 1],
    '非公开且未授权本队' => ['public' => 0]] as $reason => $overrides) {
    $db->row = $overrides + $open;
    $dj->contests[2] = $fromRow($db->row);
    check($post() === '404' && !$db->registered, "{$reason}时不能通过报名探测比赛");
    try {
        $reg->register(2, 7);
        check(false, "{$reason}时事务应拒绝报名");
    } catch (\DomainException $e) {
        check($e->getMessage() === XmuContestRegistration::CHANGED && !$db->registered, "{$reason}时须报告状态变化");
    }
}
$db->row = ['public' => 0] + $open;
$dj->contests[2] = $fromRow($db->row)->setOpenToAllTeams(true);
check($post() === '404', '未授权时不能泄露比赛组别配置');
$dj->contests[2] = $live;
check($post() === XmuContestRegistration::CHANGED && !$db->registered, '控制器检查后取消公开，事务必须重新校验');
$db->row = ['endtime' => $now] + $open;
check($post() === XmuContestRegistration::CHANGED && !$db->registered, '事务开始时比赛已结束');
$dj->contests[2] = $fromRow($db->row);
check($post() === 'warning' && !$db->registered, '已结束且仍展示的比赛保留赛后提示');
foreach (['刚激活' => [], '尚未停用' => ['deactivatetime' => $now + 1],
    '推迟开赛' => ['starttime_enabled' => 0, 'activatetime' => $now - 600, 'starttime' => $now - 500, 'endtime' => $now - 1],
    '非公开但已授权' => ['public' => 0]] as $reason => $overrides) {
    $db->row = $overrides + $open;
    if (!$db->row['public']) {
        $db->invited[2][7] = true;
    }
    $dj->contests[2] = $fromRow($db->row);
    check($post() === 'success' && $reg->isRegistered(2, 7), "{$reason}时应可报名");
    $reg->register(2, 7);
    $db->registered = [];
}

// 使用真实 ZIP 和 Symfony YAML 解析器，异常必须转为表单错误，不能调用原生导入器。
$request->attributes->set(XmuProblemUploadExtension::TARGET, null);
$importer = new XmuImportProblemService($em);
$importer->requests = $stack;
$problem = (new Problem())->setProbid(42)->setName('示例题')->setExternalid('sample');
foreach ([false, '', 'null', '123', '示例题', '[示例题]', 'title: 示例题', 'name: [', 'name: [示例题]',
    'name: 其他题', 'name: 示例题'] as $yaml) {
    $path = tempnam(sys_get_temp_dir(), 'xmu-guard-');
    $zip = new ZipArchive();
    try {
        check($zip->open($path, ZipArchive::OVERWRITE) === true, '无法创建测试题包');
        $zip->addFromString('domjudge-problem.ini', 'timelimit = 1');
        if ($yaml !== false) {
            $zip->addFromString('problem.yaml', $yaml);
        }
        check($zip->close() && $zip->open($path) === true, '无法读取测试题包');
        $messages = [];
        $importer->imported = null;
        $saved = $importer->importZippedProblem($zip, 'problem-42.zip', $problem, null, $messages);
        if ($yaml === 'name: 示例题') {
            check($saved === $problem && $importer->imported === 'sample.zip', '题名相符的下载包应保留原题标识');
        } else {
            check($saved === null && $importer->imported === null
                && $messages['danger'] === ['下载包题名与当前题目不一致，请核对题号和题名。'], '题名异常时应停止导入');
        }
    } finally {
        if ($zip->filename !== '') {
            $zip->close();
        }
        unlink($path);
    }
}

echo "比赛准入、提交隔离、报名窗口与题包导入离线检查通过。\n";
