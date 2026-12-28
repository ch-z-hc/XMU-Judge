<?php declare(strict_types=1);

namespace App\Command;

use App\Service\{XmuBuildJobs, XmuContestCheck, XmuProblemArchive, XmuQojDesktop, XmuQojJobs};
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Yaml\Yaml;
use ZipArchive;

#[AsCommand(name: 'xmu:qoj:work', description: '处理 QOJ 自动造题队列')]
final class XmuQojCommand extends Command
{
    public function __construct(
        private readonly Connection $db,
        private readonly EntityManagerInterface $em,
        private readonly XmuProblemArchive $archive,
        private readonly XmuQojJobs $jobs,
        private readonly XmuQojDesktop $desktop,
        private readonly XmuBuildJobs $builds,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('once', null, InputOption::VALUE_NONE, '最多处理一个任务');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!getenv('XMU_QOJ_STORE')) {
            $output->writeln('请设置独立的 XMU_QOJ_STORE 私有目录。');
            return Command::FAILURE;
        }
        // 同一个库只允许一个消费者。连接断开时数据库会自动释放锁。
        if (!$this->db->fetchOne("SELECT GET_LOCK('xmu_qoj_worker',0)")) {
            $output->writeln('已有造题进程正在运行。');
            return Command::FAILURE;
        }
        try {
            $this->db->executeStatement("UPDATE xmu_qoj_job SET state='queued',stage='等待恢复',detail='',percent=0
                WHERE state='running'");
            $nextBeat = 0;
            $lastUid = 0;
            do {
                $busy = XmuContestCheck::shouldPauseProblemJobs($this->db);
                if (time() >= $nextBeat) {
                    $this->heartbeat($busy ? XmuQojJobs::PAUSED_STATUS : '造题服务在线');
                    $nextBeat = time() + 9;
                }
                $job = $busy ? false : $this->nextJob($lastUid);
                if ($job && $this->db->executeStatement("UPDATE xmu_qoj_job SET state='running', stage='正在启动',
                    attempt=attempt+1, history=NULL, started_at=NOW(), updated_at=NOW() WHERE id=? AND state='queued'", [$job['id']])) {
                    $lastUid = (int)$job['userid'];
                    try {
                        $this->process($job);
                    } catch (\Throwable $e) {
                        $output->writeln(sprintf('任务 #%d 未完成，%s（%s 第 %d 行）', $job['id'], $e::class, basename($e->getFile()), $e->getLine()));
                        $this->finish($job, 'failed', '处理失败', $e instanceof DomainException
                            ? $e->getMessage() : '造题进程中断或导入未通过，请稍后重试。');
                        if (!$this->em->isOpen()) {
                            return Command::FAILURE;
                        }
                    } finally {
                        $this->em->clear();
                    }
                } elseif (!$input->getOption('once')) {
                    sleep(3);
                }
            } while (!$input->getOption('once'));
        } finally {
            $this->db->fetchOne("SELECT RELEASE_LOCK('xmu_qoj_worker')");
        }
        return Command::SUCCESS;
    }

    /** 按用户轮转领取排队任务，避免单个用户批量入队时长期阻塞其他用户。 */
    private function nextJob(int $lastUid): array|false
    {
        if ($lastUid > 0) {
            $nextUid = $this->db->fetchOne(
                "SELECT userid FROM xmu_qoj_job WHERE state='queued' AND userid>? ORDER BY userid LIMIT 1",
                [$lastUid]
            );
            if ($nextUid === false) {
                $nextUid = $this->db->fetchOne(
                    "SELECT userid FROM xmu_qoj_job WHERE state='queued' ORDER BY userid LIMIT 1"
                );
            }
            if ($nextUid === false) {
                return false;
            }
            return $this->db->fetchAssociative(
                "SELECT * FROM xmu_qoj_job WHERE state='queued' AND userid=? ORDER BY id LIMIT 1",
                [(int)$nextUid]
            );
        }
        return $this->db->fetchAssociative("SELECT * FROM xmu_qoj_job WHERE state='queued' ORDER BY id LIMIT 1");
    }

    private function heartbeat(string $status): void
    {
        $this->db->executeStatement('INSERT INTO xmu_qoj_worker (id,heartbeat,status) VALUES (1,NOW(),?)
            ON DUPLICATE KEY UPDATE heartbeat=NOW(),status=VALUES(status)', [$status]);
    }

    private function finish(array $job, string $state, string $stage, string $detail, ?int $pid = null, ?string $digest = null): void
    {
        $this->db->executeStatement("UPDATE xmu_qoj_job SET state=?,stage=?,detail=?,probid=?,digest=?,
            percent=IF(?='done',100,percent),payload=IF(?='done',NULL,payload),updated_at=NOW()
            WHERE id=? AND state='running'", [$state, $stage, mb_substr($detail, 0, 500),
                $pid, $digest, $state, $state, $job['id']]);
    }

    private function process(array $job): void
    {
        $uid = (int)$job['userid'];
        if (!$this->jobs->authorized($uid)) {
            $this->finish($job, 'blocked', '无导入权限', '请联系管理员。');
            return;
        }
        $input = array_intersect_key($job, array_flip(['userid', 'source', 'payload']));
        if ($job['account_version'] !== null && $job['payload'] === null) {
            $this->db->executeStatement("UPDATE xmu_qoj_job SET stage='登录后拉取题面',percent=3,updated_at=NOW()
                WHERE id=? AND state='running'", [$job['id']]);
            try {
                $input += $this->desktop->page($uid, $job['account_version'], $job['source']);
            } catch (DomainException $e) {
                $this->db->transactional(function () use ($uid, $job, $e) {
                    $this->db->fetchOne('SELECT userid FROM user WHERE userid=? FOR UPDATE', [$uid]);
                    if (str_starts_with($job['account_version'], 'w')) {
                        $account = $this->desktop->view($uid);
                        if ($account && $account['version'] === $job['account_version'] && !$account['live']) {
                            $this->finish($job, 'waiting', '等待网页验证', '用原 QOJ 账号验证后，任务将自动继续。');
                            return;
                        }
                    }
                    $this->finish($job, 'blocked', '待处理', $e->getMessage());
                });
                return;
            }
            if (!$this->db->fetchOne("SELECT 1 FROM xmu_qoj_job WHERE id=? AND state='running'", [$job['id']])) {
                return;
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'xmu-qoj-');
        if (!$path) {
            throw new RuntimeException();
        }
        $process = null;
        $started = time();
        $history = [];
        $buffer = '';
        $result = null;
        $poll = 0;
        $beat = 0;
        try {
            $process = proc_open(['/usr/bin/python3', '-IB', dirname(__DIR__, 2) . '/resources/qoj/worker.py', $path],
                [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'a']], $pipes);
            if (!is_resource($process)) {
                throw new RuntimeException();
            }
            $data = json_encode($input, JSON_THROW_ON_ERROR);
            if (fwrite($pipes[0], $data) !== strlen($data)) {
                throw new RuntimeException();
            }
            fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            do {
                $buffer .= stream_get_contents($pipes[1]);
                $running = !feof($pipes[1]);
                while (($i = strpos($buffer, "\n")) !== false) {
                    $msg = json_decode(substr($buffer, 0, $i), true, flags: JSON_THROW_ON_ERROR);
                    $buffer = substr($buffer, $i + 1);
                    if (!isset($msg['stage'])) {
                        $result = $msg;
                        continue;
                    }
                    $item = ['time' => date('H:i:s'), 'stage' => $msg['stage'], 'detail' => $msg['detail']];
                    if ($history && end($history)['stage'] === $item['stage']) {
                        array_pop($history);
                    }
                    $history[] = $item;
                    $this->db->executeStatement("UPDATE xmu_qoj_job SET stage=?,detail=?,percent=?,history=?,
                        title=COALESCE(?,title),updated_at=NOW() WHERE id=? AND state='running'",
                        [$item['stage'], $item['detail'], $msg['percent'], json_encode($history, JSON_UNESCAPED_UNICODE),
                            $msg['title'] ?? null, $job['id']]);
                }
                if (time() >= $poll) {
                    $poll = time()+1;
                    if (!$this->db->fetchOne("SELECT 1 FROM xmu_qoj_job WHERE id=? AND state='running'", [$job['id']])) {
                        return;
                    }
                    if (time() >= $beat) {
                        $beat = time()+6;
                        $this->heartbeat('造题服务在线');
                    }
                }
                if ($running) {
                    if (time() - $started > 2400) {
                        throw new DomainException('本题处理超过 40 分钟，请分开重试。');
                    }
                    usleep(150000);
                }
            } while ($running);
            fclose($pipes[1]);
            if (proc_close($process) !== 0 || !$result) {
                throw new RuntimeException();
            }
            $this->db->transactional(function () use ($uid, $job, $result, $path) {
                $this->db->fetchOne('SELECT userid FROM user WHERE userid=? FOR UPDATE', [$uid]);
                if (!$this->db->fetchOne("SELECT 1 FROM xmu_qoj_job WHERE id=? AND state='running' FOR UPDATE", [$job['id']])) {
                    return;
                }
                if (!$this->jobs->authorized($uid)) {
                    $this->finish($job, 'blocked', '无导入权限', '已停止入库。');
                } elseif (isset($result['login']) && !$job['account_version'] && !$job['payload']) {
                    $account = $this->desktop->view($uid);
                    if ($account && $account['live']) {
                        $this->finish($job, 'blocked', '需要登录', 'QOJ 要求登录，请用网页会话重试。');
                    } else {
                        $this->db->update('xmu_qoj_job', ['account_version' => $account['version'] ?? null], ['id' => $job['id']]);
                        $this->finish($job, 'waiting', '等待网页验证', 'QOJ 要求登录，完成网页验证后将自动继续。');
                    }
                } elseif (isset($result['blocked'])) {
                    $this->finish($job, 'blocked', '待处理', $result['blocked']);
                } elseif (isset($result['failed'])) {
                    $this->finish($job, 'failed', '处理失败', $result['failed']);
                } elseif (isset($result['contest'])) {
                    $keys = array_map(static fn(int $id) => "problem/$id", $result['contest']);
                    $n = $this->jobs->enqueue($uid, $keys, null, (int)$job['id'], $job['account_version']);
                    $this->finish($job, 'done', '比赛已展开', sprintf('共 %d 题，新增 %d 项任务。', count($keys), $n));
                } else {
                    $this->import($job, $path, $result['result']);
                }
            });
        } finally {
            if (is_resource($process)) {
                proc_terminate($process);
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                proc_close($process);
            }
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function import(array $job, string $path, array $report): void
    {
        $uid = (int)$job['userid'];
        $digest = hash_file('sha256', $path);
        if (!hash_equals($report['digest'], $digest) || !$report['count'] || !$report['samples']) {
            throw new DomainException('题包与验题报告不一致。');
        }
        $versions = $this->db->fetchFirstColumn("SELECT j.probid FROM xmu_qoj_job j JOIN xmu_problem_author a
            ON j.probid=a.probid AND a.userid=j.userid WHERE j.userid=? AND j.digest=?
            GROUP BY j.probid ORDER BY MAX(j.id) DESC", [$uid, $digest]);
        foreach ($versions as $version) {
            // 删除题目时也先锁题目行。保留比赛记录的旧题不能再作为导入结果。
            $active = $this->db->fetchOne('SELECT p.probid FROM problem p
                JOIN xmu_problem_author a ON a.probid=p.probid AND a.userid=?
                LEFT JOIN xmu_problem_deleted d ON d.probid=p.probid
                WHERE p.probid=? AND d.probid IS NULL FOR UPDATE', [$uid, $version]);
            if ($active && $this->matches((int)$version, $path, allowLegacy: true)) {
                $this->finish($job, 'done', '已在题库', '相同版本已导入。', (int)$version, $digest);
                return;
            }
        }
        $draft = $this->draft($uid, $report);
        $file = new UploadedFile($path, 'qoj.zip', test: true);
        $problem = $this->archive->import($file, authorUid: $uid, renderText: true);
        $pid = $problem->getProbid();
        if (!$this->matches($pid, $path)) {
            throw new DomainException('入库后题面、限制或测试点不一致，已回滚。');
        }
        $this->db->insert('xmu_problem_author', ['userid' => $uid, 'probid' => $pid]);
        $this->builds->change($problem, $uid, 0, 'save', $draft, '');
        $detail = sprintf('%d 组样例，%d 个正式测试点，标程最长 %d ms，已识别错解。', $report['samples'], $report['count'], $report['peak']);
        $this->finish($job, 'done', '已导入私有题库', $detail, $pid, $digest);
    }

    /** 从发起人的私有构建记录读取源码，题包和进度消息只传题目和校验信息。 */
    private function draft(int $uid, array $report): string
    {
        $version = $report['version'] ?? '';
        unset($report['version']);
        $store = getenv('XMU_QOJ_STORE');
        if (!$store || !is_string($version) || !preg_match('/\A[a-f0-9]{64}\z/', $version)) {
            throw new DomainException('缺少本次造题记录，请重试。');
        }
        $path = "$store/$uid/$version.json";
        $record = is_file($path) ? json_decode(file_get_contents($path), true) : null;
        $seeds = $report['seeds'] ?? null;
        if (($record['report'] ?? null) !== $report || !is_array($seeds) || !array_is_list($seeds)
            || count($seeds) !== $report['count']) {
            throw new DomainException('造题记录与题包不一致，请重试。');
        }
        $programs = $record['programs'];
        $cpp = static fn(string $name) => ['lang' => 'cpp', 'code' => $programs[$name] ?? null];
        return json_encode([
            'keep' => 'all', 'manual' => [], 'seeds' => implode("\n", $seeds),
            'solution' => $cpp('solution'), 'generator' => $cpp('generator'),
            'validator' => ($report['validatorCompatible'] ?? false) === true
                ? $cpp('validator') : ['lang' => 'cpp', 'code' => ''],
            'trials' => [$cpp('reference') + ['expected' => 'ac'], $cpp('wrong') + ['expected' => 'wa']],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function matches(int $pid, string $path, bool $allowLegacy = false): bool
    {
        $archive = new ZipArchive();
        if ($archive->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }
        $config = Yaml::parse($archive->getFromName('problem.yaml'));
        $ini = parse_ini_string($archive->getFromName('domjudge-problem.ini'), false, INI_SCANNER_RAW);
        $source = $archive->getFromName('problem_statement/problem.txt');
        $expected = $samples = [];
        for ($i = 0; $i < $archive->numFiles; ++$i) {
            $name = $archive->getNameIndex($i);
            if (str_ends_with($name, '.in')) {
                $sample = str_starts_with($name, 'data/sample/');
                $input = $archive->getFromIndex($i);
                $answer = $archive->getFromName(substr($name, 0, -3) . '.ans');
                $expected[] = (int)$sample . ':' . hash('sha256', $input) . ':' . hash('sha256', $answer);
                if ($sample) {
                    $samples[] = [$input, $answer];
                }
            }
        }
        $archive->close();
        $hash = $this->db->fetchOne("SELECT SHA2(s.content,256) FROM problem p JOIN problem_statement_content s USING(probid)
            WHERE p.probid=? AND BINARY p.name=? AND ABS(p.timelimit-?)<0.00001 AND p.memlimit=? AND p.outputlimit=?
            AND p.special_run IS NULL AND p.special_compare IS NULL AND p.special_compare_args IS NULL
            AND p.problemstatement_type='html' FOR UPDATE", [
                $pid, $config['name'], $ini['timelimit'], $config['limits']['memory'] * 1024,
                $config['limits']['output'] * 1024,
            ]);
        if (!$hash || ($hash !== hash('sha256', XmuProblemArchive::renderQojHtml($source, $samples))
            && (!$allowLegacy || $hash !== hash('sha256', XmuProblemArchive::renderMarkdownHtml($source, $samples))))) {
            return false;
        }
        $actual = $this->db->fetchFirstColumn("SELECT CONCAT(sample,':',SHA2(tc.input,256),':',SHA2(tc.output,256))
            FROM testcase t JOIN testcase_content tc USING(testcaseid) WHERE t.probid=? AND t.deleted=0 FOR UPDATE", [$pid]);
        sort($actual);
        sort($expected);
        return $actual === $expected;
    }
}
