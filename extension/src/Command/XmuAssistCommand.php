<?php declare(strict_types=1);

namespace App\Command;

use App\Service\{XmuAssistJobs, XmuProblemReview};
use Doctrine\DBAL\Connection;
use DomainException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'xmu:assist:work', description: '处理 AI 检查队列并复测临时草稿')]
final class XmuAssistCommand extends Command
{
    // 与 xmu-judge-assist-model.socket 的 MaxConnections 一致。
    private const CONCURRENCY = 4;
    private const INTERRUPTED = ['state' => 'failed', 'message' => '检查服务曾中断，请重新检查。'];

    public function __construct(
        private readonly Connection $db,
        private readonly XmuAssistJobs $jobs,
        private readonly XmuProblemReview $review,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('once', null, InputOption::VALUE_NONE, '最多处理一项检查');
        $this->addOption('claimed', null, InputOption::VALUE_NONE, '子进程从标准输入读取待领取的任务编号');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('claimed')) {
            $key = json_decode(stream_get_contents(STDIN, 256), true);
            if (!isset($key['probid'], $key['userid']) || !is_string($key['request_id'] ?? null)
                || !preg_match('/^[a-f0-9]{32}$/D', $key['request_id'])) {
                return Command::INVALID;
            }
            $this->process($key, $output);
            return Command::SUCCESS;
        }
        if (!$this->db->fetchOne("SELECT GET_LOCK('xmu_assist_worker', 0)")) {
            return Command::FAILURE;
        }
        try {
            // 服务中断时模型可能已经消耗额度，不自动重发之前的请求。
            $this->db->update('xmu_problem_assist', self::INTERRUPTED, ['state' => 'running']);
            $cleanup = 0;
            $children = [];
            do {
                foreach ($children as $id => [$child, $key]) {
                    $status = proc_get_status($child);
                    if (!$status['running']) {
                        proc_close($child);
                        unset($children[$id]);
                        if ($status['exitcode'] !== 0) {
                            $this->db->update('xmu_problem_assist', self::INTERRUPTED, $key + ['state' => 'queued']);
                            $this->db->update('xmu_problem_assist', self::INTERRUPTED, $key + ['state' => 'running']);
                        }
                    }
                }
                if (time() >= $cleanup) {
                    $this->db->executeStatement("DELETE FROM xmu_problem_assist WHERE updated_at < NOW() - INTERVAL 24 HOUR");
                    $cleanup = time() + 1800;
                }
                foreach ($this->pending($children) as $key) {
                    if ($input->getOption('once')) {
                        $this->process($key, $output);
                        return Command::SUCCESS;
                    }
                    $child = @proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/console', 'xmu:assist:work', '--claimed'],
                        [0 => ['pipe', 'r']], $pipes);
                    if (!$child) {
                        $this->db->update('xmu_problem_assist', self::INTERRUPTED, $key + ['state' => 'queued']);
                        break;
                    }
                    $children[self::childKey($key)] = [$child, $key];
                    @fwrite($pipes[0], XmuAssistJobs::encode($key));
                    fclose($pipes[0]);
                }
                if (!$input->getOption('once')) {
                    sleep(1);
                }
            } while (!$input->getOption('once'));
        } finally {
            $this->db->fetchOne("SELECT RELEASE_LOCK('xmu_assist_worker')");
        }
        return Command::SUCCESS;
    }

    private static function childKey(array $key): string
    {
        return $key['probid'] . ':' . $key['userid'] . ':' . $key['request_id'];
    }

    private function pending(array $children): array
    {
        $free = self::CONCURRENCY - count($children);
        if ($free <= 0) {
            return [];
        }
        // 刚分派的任务在子进程启动前仍在队列中，按请求编号排除。
        $keys = $this->db->fetchAllAssociative("SELECT probid, userid, request_id FROM xmu_problem_assist
            WHERE state = 'queued' ORDER BY updated_at, probid, userid LIMIT " . self::CONCURRENCY);
        return array_slice(array_filter($keys, static fn($key) => !isset($children[self::childKey($key)])), 0, $free);
    }

    private function process(array $key, OutputInterface $output): void
    {
        $task = $this->jobs->claim((int)$key['probid'], (int)$key['userid'], $key['request_id']);
        if (!$task) {
            return;
        }
        $key = array_intersect_key($task, array_flip(['probid', 'userid', 'request_id']));
        $key['state'] = 'running';
        $deadline = microtime(true) + 900;
        $checked = 0;
        $progress = function (string $step, bool $force = false) use ($key, $task, $deadline, &$checked): void {
            $now = microtime(true);
            if ($now >= $deadline) {
                throw new DomainException('本次检查超过 15 分钟，请减少验题数据后重试。');
            }
            if (!$force && $now - $checked < ($step === '' ? .8 : .2)) {
                return;
            }
            $checked = $now;
            if (!$this->db->fetchOne("SELECT 1 FROM xmu_problem_assist
                WHERE probid = ? AND userid = ? AND request_id = ? AND state = 'running'",
                [$key['probid'], $key['userid'], $key['request_id']])) {
                throw new DomainException('已取消检查。');
            }
            $this->jobs->checkPermission((int)$key['probid'], (int)$key['userid']);
            if ($force) {
                $this->jobs->checkSource($task);
            }
            if ($step !== '') {
                $this->db->update('xmu_problem_assist', ['message' => mb_substr($step, 0, 400)], $key);
            }
        };
        try {
            $progress('', true);
            $result = $this->review->run($task, $progress);
            $progress('', true);
            if ($result['runOriginal'] ?? false) {
                $this->jobs->runOriginal($task, $result['message'], $result['readOnly'] ?? false, $result['review'] ?? null);
                return;
            }
            $this->db->update('xmu_problem_assist', [
                'state' => 'ready', 'review' => XmuAssistJobs::encode($result),
                'message' => $result['passed'] ? '复测通过' : '仍需检查',
            ], $key);
        } catch (\Throwable $e) {
            if (!$e instanceof DomainException) {
                $output->writeln(sprintf('检查中断，%s（%s 第 %d 行）', $e::class, basename($e->getFile()), $e->getLine()));
            }
            $this->db->update('xmu_problem_assist', [
                'state' => 'failed', 'message' => $e instanceof DomainException
                    ? mb_substr($e->getMessage(), 0, 450) : '检查中断，原题和草稿未修改。',
            ], $key);
        }
    }
}
