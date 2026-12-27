<?php declare(strict_types=1);

namespace App\Command;

use App\Service\{XmuBuildFiles, XmuBuildJobs, XmuBuildSandbox, XmuProblemAccess, XmuProblemArchive, XmuProblemTrial, XmuStatementLint, XmuTrialException};
use Doctrine\DBAL\Connection;
use DomainException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'xmu:build:work', description: '生成题库数据并隔离试判作者的程序')]
final class XmuBuildCommand extends Command
{
    public function __construct(
        private readonly Connection $db,
        private readonly XmuBuildFiles $files,
        private readonly XmuBuildSandbox $sandbox,
        private readonly XmuProblemAccess $access,
        private readonly XmuProblemTrial $trial,
        private readonly XmuStatementLint $lint,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('once', null, InputOption::VALUE_NONE, '最多处理一份草稿');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->db->fetchOne("SELECT GET_LOCK('xmu_build_worker', 0)")) {
            $output->writeln('已有试判进程正在运行。');
            return Command::FAILURE;
        }
        try {
            $this->db->executeStatement("UPDATE xmu_problem_build SET state = 'queued', message = '等待恢复' WHERE state = 'running'");
            do {
                $job = $this->db->fetchAssociative("SELECT probid, userid, version, fingerprint
                    FROM xmu_problem_build WHERE state = 'queued' ORDER BY updated_at, probid LIMIT 1");
                if ($job && $this->mayContinue(['probid' => $job['probid'], 'userid' => $job['userid'],
                    'version' => $job['version'], 'state' => 'queued'])) {
                    $this->process($job, $output);
                } elseif (!$input->getOption('once')) {
                    sleep(2);
                }
            } while (!$input->getOption('once'));
        } finally {
            $this->db->fetchOne("SELECT RELEASE_LOCK('xmu_build_worker')");
        }
        return Command::SUCCESS;
    }

    private function mayContinue(array $key): bool
    {
        if (!$this->access->canRun((int)$key['probid'], (int)$key['userid'])) {
            $this->db->update('xmu_problem_build', ['state' => 'draft', 'message' => '编辑权限已变化，试判已取消。'], $key);
            return false;
        }
        if ($this->db->fetchOne('SELECT 1 FROM contest WHERE enabled = 1 AND starttime_enabled = 1
                AND starttime <= UNIX_TIMESTAMP() AND endtime > UNIX_TIMESTAMP() LIMIT 1')) {
            if ($key['state'] === 'running') {
                $this->db->update('xmu_problem_build', ['state' => 'queued', 'message' => '正式赛结束后自动试判'], $key);
            } else {
                $this->db->executeStatement("UPDATE xmu_problem_build SET message = '正式赛结束后自动试判'
                    WHERE state = 'queued' AND message <> '正式赛结束后自动试判'");
            }
            return false;
        }
        return true;
    }

    private function process(array $job, OutputInterface $output): void
    {
        $pid = (int)$job['probid'];
        $key = ['probid' => $pid, 'userid' => $job['userid'], 'version' => $job['version']];
        if (!$this->db->update('xmu_problem_build', ['state' => 'running', 'message' => '检查题面'],
                $key + ['state' => 'queued'])) {
            return;
        }
        $key['state'] = 'running';
        $started = microtime(true);
        $report = [];
        $package = null;
        try {
            // 正式比赛期间只检查队列，不反复读取源码与手填数据。
            $text = $this->db->fetchOne("SELECT draft FROM xmu_problem_build
                WHERE probid = ? AND userid = ? AND version = ? AND state = 'running'",
                [$pid, $job['userid'], $job['version']]);
            if ($text === false) {
                return;
            }
            $draft = XmuBuildJobs::draft($text);
            unset($text);
            $snapshot = $this->files->snapshot($pid, $job['fingerprint']);
            $problem = $snapshot['problem'];
            $statement = $this->files->statement($pid, $problem);
            $report['lint'] = $this->lint->lint($problem['problemstatement_type'], $statement);
            $linked = $problem['problemstatement_type'] === 'html' && XmuProblemArchive::hasSampleSlot($statement);
            $existing = $this->files->existing($pid, $draft['keep'], $draft['base'] ?? [], $linked);
            $last = 0.0;
            $checked = $started;
            $progress = function (string $message) use ($key, $started, &$last, &$checked): void {
                $now = microtime(true);
                if ($now - $started > 480) {
                    throw new DomainException('本次试判已超过 8 分钟，请减少测试点或缩短运行时间。');
                }
                if ($now - $checked >= 1.0) {
                    $checked = $now;
                    if (!$this->mayContinue($key)) {
                        throw new DomainException('试判已暂停。');
                    }
                }
                if ($now - $last < 0.15) {
                    return;
                }
                $last = $now;
                $updated = $this->db->update('xmu_problem_build', ['message' => $message], $key);
                if (!$updated && !$this->db->fetchOne("SELECT 1 FROM xmu_problem_build
                        WHERE probid = ? AND userid = ? AND version = ? AND state = 'running'",
                        [$key['probid'], $key['userid'], $key['version']])) {
                    throw new DomainException('试判已取消。');
                }
            };
            $result = $this->trial->run($draft, $existing, (float)$problem['timelimit'],
                (int)ceil($problem['memlimit'] / 1024), $this->sandbox->compile(...), $progress,
                (int)$problem['outputlimit'] * 1024);
            $report += $result['report'];
            foreach ($result['cases'] as $index => $case) {
                foreach (['input', 'output'] as $part) {
                    $report['rows'][$index][$part] = XmuProblemTrial::excerpt($case[$part]);
                }
            }
            if ($report['passed']) {
                $progress('正在打包');
                $this->files->snapshot($pid, $job['fingerprint']);
                $package = $this->files->package($snapshot, $statement, $result['cases']);
                $report['digest'] = hash('sha256', $package);
                $state = 'ready';
                $message = count($report['rows']) . ' 个测试点，试判符合预期。';
            } else {
                $state = 'failed';
                $message = '对拍结果与预期不符。';
            }
        } catch (\Throwable $e) {
            $state = 'failed';
            $message = $e instanceof DomainException ? $e->getMessage() : '试判中断，请稍后重试。';
            if ($e instanceof XmuTrialException) {
                $report['target'] = $e->target;
            } elseif (!$e instanceof DomainException) {
                $output->writeln(sprintf('试判中断，%s（%s 第 %d 行）', $e::class, basename($e->getFile()), $e->getLine()));
            }
        }
        if (!$this->mayContinue($key)) {
            return;
        }
        $this->db->update('xmu_problem_build', compact('state', 'message', 'package') + [
            'report' => json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        ], $key);
    }
}
