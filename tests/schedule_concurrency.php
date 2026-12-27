<?php declare(strict_types=1);

// 仅供私有 MariaDB 空测试库。参数为隔离目录、xmu_test_ 开头的库名、数据库用户名。
// 隔离目录包含 website/、db/ 和 db.sock，库中需预装本站空表结构。两个 PHP 进程不能共用临时表。
use App\Entity\{Contest, Team, TeamCategory, User};
use App\Service\{ConfigurationService, XmuContestRegistration, XmuPractice, XmuVirtualService};
use Doctrine\DBAL\{Connection, DriverManager};
use Doctrine\ORM\Decorator\EntityManagerDecorator;

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

check(PHP_SAPI === 'cli' && ($argc === 4 || ($argc === 5 && $argv[4] === '--peer')) && $argv[1] !== '' && $argv[3] !== ''
    && preg_match('/^xmu_test_[a-z0-9_]+$/D', $argv[2]) === 1, '请指定隔离目录、空测试库名和用户名。');
$root = realpath($argv[1]);
$socket = $root . '/db.sock';
check($root && is_dir("$root/website/vendor") && realpath("$root/db") === "$root/db"
    && realpath($socket) === $socket && filetype($socket) === 'socket', '缺少独立测试站或数据库套接字。');
require "$root/website/vendor/autoload.php";
$db = DriverManager::getConnection(['driver' => 'pdo_mysql', 'unix_socket' => $socket, 'dbname' => $argv[2],
    'user' => $argv[3], 'charset' => 'utf8mb4']);
check($db->fetchNumeric('SELECT @@datadir, @@socket, DATABASE()') === ["$root/db/", $socket, $argv[2]],
    '数据库未指向指定的隔离目录。');
$tables = $db->fetchFirstColumn("SELECT table_name FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'");
check(!array_diff(['team_category', 'team', 'user', 'contest', 'contestteamcategory', 'xmu_roster',
    'xmu_person', 'xmu_history_player', 'contestproblem', 'problem', 'language', 'contestlanguage', 'problemlanguage',
    'xmu_contest_registration', 'xmu_virtual_participation', 'xmu_virtual_submission', 'submission', 'xmu_upsolve'], $tables),
    '缺少本站测试表。');
foreach ($tables as $table) {
    check(!$db->fetchOne('SELECT 1 FROM ' . $db->quoteIdentifier($table) . ' LIMIT 1'), '仅可在空库中运行。');
}
$db->executeStatement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$db->executeStatement('SET SESSION innodb_lock_wait_timeout = 8');

$em = new class($db) extends EntityManagerDecorator {
    public function __construct(private Connection $db) {}
    public function getConnection(): Connection { return $this->db; }
};
$reflection = new ReflectionClass(XmuPractice::class);
$practice = $reflection->newInstanceWithoutConstructor();
$reflection->getProperty('em')->setValue($practice, $em);
$reg = new XmuContestRegistration($db);
$vp = new XmuVirtualService($db, $practice, $reg, (new ReflectionClass(ConfigurationService::class))->newInstanceWithoutConstructor());
$begin = static function (int $id, int $now) use ($vp): void {
    $category = (new TeamCategory())->setExternalid($id === 1 ? 'xmu-solo' : 'xmu-team');
    $contest = (new Contest())->setEnabled(true)->setPublic(true)->setOpenToAllTeams(false)->setStarttimeEnabled(true)
        ->setActivatetime((string)($now - 8000))->setStarttime($now - 7200)->setEndtime((string)($now - 3600))
        ->addTeamCategory($category);
    $team = (new Team())->setEnabled(true)->setCategory($category);
    $user = (new User())->setEnabled(true)->setTeam($team);
    foreach ([[$contest, 'cid'], [$team, 'teamid'], [$user, 'userid']] as [$entity, $field]) {
        (new ReflectionProperty($entity, $field))->setValue($entity, $id);
    }
    $vp->create($contest, $user, null, $now);
};

if ($argc === 5) {
    echo $db->fetchOne('SELECT CONNECTION_ID()'), "\n";
    $now = (int)fgets(STDIN);
    check($now > 0, '测试未启动。');
    $db->beginTransaction();
    check(!$reg->schedule(2), '个人赛程此时尚未提交。');
    try {
        $begin(2, $now);
        $db->commit();
        throw new RuntimeException('个人和队伍两场重叠的虚拟赛均已创建。');
    } catch (DomainException $e) {
        $db->rollBack();
        check($e->getMessage() === XmuContestRegistration::CONFLICT, '队伍应明确收到时间冲突提示。');
    }
    exit(0);
}

$peer = proc_open([PHP_BINARY, __FILE__, $root, $argv[2], $argv[3], '--peer'],
    [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
check(is_resource($peer), '无法启动第二个 PHP 进程。');
$seeded = false;
try {
    $id = (int)fgets($pipes[1]);
    check($id > 0, '第二个连接未就绪。');
    $now = time();
    $db->transactional(static function (Connection $db) use ($now): void {
        $db->insert('language', ['langid' => 'cpp', 'name' => 'C++', 'extensions' => '["cpp"]']);
        $db->insert('problem', ['probid' => 1, 'name' => 'Problem A', 'types' => 1, 'timelimit' => 1]);
        foreach ([1 => 'xmu-solo', 2 => 'xmu-team'] as $i => $group) {
            $db->insert('team_category', ['categoryid' => $i, 'name' => $group, 'externalid' => $group]);
            $db->insert('team', ['teamid' => $i, 'name' => $group, 'categoryid' => $i, 'enabled' => 1]);
            $db->insert('user', ['userid' => $i, 'username' => "fixture$i", 'name' => $group, 'teamid' => $i]);
            $db->insert('contest', ['cid' => $i, 'name' => $group, 'shortname' => "test$i",
                'activatetime' => $now - 8000, 'starttime' => $now - 7200, 'endtime' => $now - 3600,
                'activatetime_string' => '-0:13:20', 'starttime_string' => date(DATE_ATOM, $now - 7200),
                'endtime_string' => '+1:00:00', 'enabled' => 1, 'public' => 1, 'starttime_enabled' => 1]);
            $db->insert('contestteamcategory', ['cid' => $i, 'categoryid' => $i]);
            $db->insert('contestproblem', ['cid' => $i, 'probid' => 1, 'shortname' => 'A', 'lazy_eval_results' => 0]);
        }
        $db->insert('xmu_roster', ['teamid' => 2, 'seat' => 1, 'userid' => 1]);
    });
    $seeded = true;
    $db->beginTransaction();
    $begin(1, $now);
    fwrite($pipes[0], "$now\n");
    // 确认队伍正在等待数据库锁，再提交个人 VP，不依赖两个进程的启动速度。
    $until = microtime(true) + 4;
    do {
        usleep(20000);
        $waiting = $db->fetchOne("SELECT 1 FROM information_schema.processlist WHERE id = ?
            AND db = DATABASE() AND command = 'Query' AND (info LIKE '%FOR UPDATE%' OR info LIKE '%LOCK IN SHARE MODE%')", [$id]);
    } while (!$waiting && microtime(true) < $until);
    check((bool)$waiting, '没有观察到第二个连接等待加锁。');
    $db->commit();
    check(proc_close($peer) === 0 && (int)$db->fetchOne('SELECT COUNT(*) FROM xmu_virtual_participation') === 1,
        '并发检查失败。');
    echo "个人和队伍同时发起虚拟赛，只创建了个人的一场。\n";
} finally {
    if ($db->isTransactionActive()) {
        $db->rollBack();
    }
    if (is_resource($peer)) {
        fclose($pipes[0]);
        proc_close($peer);
    }
    if ($seeded) {
        foreach ([1, 2] as $i) {
            foreach (['xmu_virtual_participation' => 'cid', 'xmu_roster' => 'teamid', 'contestteamcategory' => 'cid',
                'contestproblem' => 'cid', 'contest' => 'cid', 'user' => 'userid', 'team' => 'teamid',
                'team_category' => 'categoryid'] as $table => $key) {
                $db->delete($table, [$key => $i]);
            }
        }
        $db->delete('problem', ['probid' => 1]);
        $db->delete('language', ['langid' => 'cpp']);
    }
}
