<?php declare(strict_types=1);

// 仅用于 XMU 专用实例。使用安装目录中的 DOMjudge 9.0.2 实体、密码散列和数据库配置。
use App\Entity\{Configuration, Contest, ContestProblem, Language, Problem, ProblemStatementContent,
    Role, ScoreboardType, Team, TeamAffiliation, TeamCategory, Testcase, TestcaseContent, User};
use App\Kernel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Dotenv\Dotenv;

const GROUPS = ['solo' => 'chzhc', 'team' => 'XMU_Aurora'];
const COLORS = ['#e85d57', '#3589dc', '#e8b72f', '#43b988', '#9464cc',
    '#ed872f', '#44bbcf', '#e270a0', '#7ca737', '#4258a6'];

function schedule(Contest $contest, DateTimeImmutable $start): void
{
    $contest->setStarttimeString($start->format(DATE_ATOM))
        ->setActivatetimeString('-1:00:00')
        ->setFreezetimeString('+4:00:00')
        ->setEndtimeString('+5:00:00')
        ->setUnfreezetimeString('+5:00:00')
        ->setDeactivatetimeString('+6:00:00');
    $contest->updateTimes();
}

function importProblems(EntityManagerInterface $em): void
{
    $data = json_decode(file_get_contents(__DIR__ . '/problems.json'), true, flags: JSON_THROW_ON_ERROR);
    if (array_column($data, 'id') !== range('A', 'J')) {
        throw new RuntimeException('题目文件应按 A 至 J 排列。');
    }
    foreach ($data as $item) {
        $label = $item['id'];
        if (!$item['html'] || !$item['samples'] || !$item['tests']) {
            throw new RuntimeException("题目 $label 缺少题面、样例或测试。");
        }
        $problem = (new Problem())->setExternalid('xmu-' . $label)->setName($item['title'])
            ->setTimelimit($item['time'])->setMemlimit($item['memory'] * 1024)
            ->setProblemstatementType('html')
            ->setProblemStatementContent((new ProblemStatementContent())->setContent($item['html']));
        $em->persist($problem);
        $rank = 0;
        foreach (['samples', 'tests'] as $group) {
            foreach ($item[$group] as $i => $case) {
                // 大输入只在随仓库发布的题包中保存一份。
                if (isset($case['input_file'])) {
                    $zip = __DIR__ . "/../problem-packages/xmu-$label.zip";
                    $case['input'] = file_get_contents("zip://$zip#" . $case['input_file']);
                    if ($case['input'] === false) {
                        throw new RuntimeException("示例题包 $label 缺少输入文件");
                    }
                }
                $input = rtrim($case['input'], "\r\n") . "\n";
                $output = rtrim($case['output'], "\r\n") . "\n";
                $content = (new TestcaseContent())->setInput($input)->setOutput($output);
                $em->persist((new Testcase())->setProblem($problem)->setContent($content)
                    ->setRank(++$rank)->setSample($group === 'samples')
                    ->setOrigInputFilename(sprintf('%s-%02d.in', $group, $i + 1))
                    ->setMd5sumInput(md5($input))->setMd5sumOutput(md5($output)));
            }
        }
    }
}

function install(EntityManagerInterface $em, bool $preview): void
{
    $passwords = ['solo' => (string)getenv('XMU_PASSWORD'), 'team' => (string)getenv('XMU_TEAM_PASSWORD')];
    if ($preview && (min(array_map('strlen', $passwords)) < 10 || $passwords['solo'] === $passwords['team'])) {
        throw new RuntimeException('本机预览需要两份不同的初始密码，长度至少为 10 位。');
    }
    $role = $em->getRepository(Role::class)->findOneBy(['dj_role' => 'team']);
    $cpp = $em->find(Language::class, 'cpp');
    $python = $em->find(Language::class, 'py3');
    if (!$role || !$cpp || !$python) {
        throw new RuntimeException('请先加载 DOMjudge 默认数据。');
    }
    foreach ($em->getRepository(Contest::class)->findAll() as $existing) {
        if ($existing->getShortname() !== 'demo' || $existing->getName() !== 'Demo contest') {
            throw new RuntimeException('检测到其他比赛，请使用专用的空白 DOMjudge 实例。');
        }
        $existing->setEnabled(false)->setPublic(false);
    }

    // 以下为专用实例的全局配置，内存和输出上限单位为 KiB。
    $settings = [
        'penalty_time' => 20, 'compile_penalty' => false, 'score_in_seconds' => false,
        'sourcefiles_limit' => 1, 'sourcesize_limit' => 128, 'memory_limit' => 262144,
        'output_limit' => 1024, 'show_sample_output' => false, 'show_compile' => 1,
        'show_affiliations' => false, 'show_affiliation_logos' => false,
        'results_remap' => ['no-output' => 'wrong-answer'],
    ];
    foreach ($settings as $name => $value) {
        $setting = $em->getRepository(Configuration::class)->findOneBy(['name' => $name])
            ?? (new Configuration())->setName($name);
        $em->persist($setting->setValue($value));
    }
    $school = (new TeamAffiliation())->setExternalid('xmu')->setName('厦门大学')
        ->setShortname('XMU')->setCountry('CHN');
    $em->persist($school);
    importProblems($em);
    foreach (GROUPS as $type => $name) {
        $id = 'xmu-' . $type;
        $category = (new TeamCategory())->setExternalid($id)->setName($type === 'solo' ? 'Individual' : 'Team')
            ->setSortorder(1)->setVisible(true)->setAllowSelfRegistration(true);
        $em->persist($category);
        if ($preview) {
            $team = (new Team())->setExternalid($id)->setLabel($type === 'solo' ? 'S01' : 'T01')
                ->setName($name)->setCategory($category)->setAffiliation($school);
            $em->persist($team);
            $em->persist((new User())->setExternalid($id)->setUsername($id)->setName($name)
                ->setTeam($team)->addUserRole($role)->setPlainPassword($passwords[$type]));
        }
    }
    $em->flush();
}

// 本机首次安装只导入账号和题库。管理员指定 --type 时可额外创建一场比赛。
function seed(EntityManagerInterface $em, array $args): void
{
    $preview = isset($args['preview']);
    $type = $args['type'] ?? null;
    $rated = isset($args['rated']);
    if ($rated && ($preview || !$type || !isset($args['start']))) {
        throw new RuntimeException('创建积分赛时需要指定 --type 和未来的 --start 时间，不能使用 --preview。');
    }
    if ($type !== null && !isset(GROUPS[$type])) {
        throw new RuntimeException('--type 仅支持 solo 和 team。');
    }
    if (!$type && isset($args['start'])) {
        throw new RuntimeException('开赛前请指定 --type=solo 或 --type=team。');
    }
    $categories = $em->getRepository(TeamCategory::class);
    if (!$categories->findOneBy(['externalid' => 'xmu-solo'])) {
        install($em, $preview);
    }
    foreach (array_keys(GROUPS) as $mode) {
        $groups[$mode] = $categories->findOneBy(['externalid' => 'xmu-' . $mode])
            ?? throw new RuntimeException('参赛类型数据不完整。');
    }
    if (!$type) {
        echo "已导入参赛类型和训练题。可在评委工作台新建比赛。\n";
        return;
    }
    $next = 1;
    foreach ($em->getRepository(Contest::class)->findAll() as $race) {
        if (preg_match('/^round-(\d+)$/D', $race->getShortname(), $match)) {
            $next = max($next, (int)$match[1] + 1);
        }
    }
    if ($next > 1) {
        echo "训练赛已创建。新增或编辑比赛请使用 Jury 后台。\n";
        return;
    }
    $start = new DateTimeImmutable($args['start'] ?? '-10 minutes', new DateTimeZone('Asia/Shanghai'));
    $slug = sprintf('round-%02d', $next);
    $contest = (new Contest())->setExternalid('xmu-' . $slug)->setShortname($slug)
        ->setName(sprintf('XMU 训练赛 #%02d', $next))
        ->setOpenToAllTeams(false)->addTeamCategory($groups[$type])
        ->setPublic(true)->setScoreboardType(ScoreboardType::PASS_FAIL);
    schedule($contest, $start);
    $em->persist($contest);
    foreach (range('A', 'J') as $label) {
        $problem = $em->getRepository(Problem::class)->findOneBy(['externalid' => 'xmu-' . $label])
            ?? throw new RuntimeException("找不到训练题 $label，已取消创建。");
        $em->persist((new ContestProblem())->setContest($contest)->setProblem($problem)
            ->setShortname($label)->setColor(COLORS[ord($label) - ord('A')]));
    }
    if ($rated) {
        $em->flush();
        $declared = microtime(true);
        if ($contest->getStarttime() <= $declared) {
            throw new RuntimeException('积分赛的开赛时间必须晚于当前时间。');
        }
        $em->getConnection()->insert('xmu_rated_contest', [
            'cid' => $contest->getCid(), 'declared_at' => $declared,
        ]);
    }
    printf("%s  %s  %s  10 题  %s\n", $contest->getName(), $slug, $rated ? '积分赛' : '练习赛', $start->format(DATE_ATOM));
}

function main(): void
{
    $args = getopt('', ['webapp:', 'type:', 'start:', 'rated', 'preview', 'help']);
    if (isset($args['help'])) {
        echo "php fixtures/seed.php --webapp <DOMserver/webapp> [--type=solo|team [--start='2027-03-01 13:00:00' [--rated]]]\n";
        echo "默认只导入参赛类型和题库。--preview 仅供本机首次安装，额外创建 Individual 和 Team 账号。\n";
        echo "指定 --type 可创建一场练习赛。--start 按北京时间填写，省略时从 10 分钟前开赛。\n";
        echo "创建积分赛需加 --rated，并指定未来的开赛时间。\n";
        return;
    }
    $webapp = $args['webapp'] ?? getenv('XMU_SERVER') . '/webapp';
    if (!is_file($webapp . '/config/load_db_secrets.php')) {
        throw new RuntimeException('请使用 --webapp 指定已安装的 DOMserver 的 webapp 目录。');
    }
    require_once $webapp . '/config/load_db_secrets.php';
    (new Dotenv())->bootEnv(WEBAPPDIR . '/.env');
    $kernel = new Kernel($_ENV['APP_ENV'], false);
    $kernel->boot();
    $em = $kernel->getContainer()->get('doctrine')->getManager();
    // 用连接级锁防止重复初始化。连接关闭时释放会话锁。
    if ((int)$em->getConnection()->fetchOne("SELECT GET_LOCK('xmu-seed', 10)") !== 1) {
        throw new RuntimeException('另一个导入进程正在运行，请稍后重试。');
    }
    $em->wrapInTransaction(fn($em) => seed($em, $args));
}

try {
    main();
} catch (Throwable $e) {
    fwrite(STDERR, '导入失败。' . $e->getMessage() . "\n");
    exit(1);
}
