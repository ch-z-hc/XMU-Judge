<?php declare(strict_types=1);

namespace App\Command;

use App\Service\{XmuAssistJobs, XmuProblemReview};
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'xmu:assist:work', description: '检查管理员选中的单道题并复测临时草稿')]
final class XmuAssistCommand extends Command
{
    public function __construct(
        private readonly Connection $db,
        private readonly EntityManagerInterface $em,
        private readonly XmuAssistJobs $jobs,
        private readonly XmuProblemReview $review,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('once', null, InputOption::VALUE_NONE, '最多处理一项检查');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->db->fetchOne("SELECT GET_LOCK('xmu_assist_worker', 0)")) {
            return Command::FAILURE;
        }
        try {
            // 服务中断时模型可能已经消耗额度，不自动重发之前的请求。
            $this->db->executeStatement("UPDATE xmu_problem_assist SET state = 'failed',
                message = '检查服务曾中断，请重新检查。' WHERE state = 'running'");
            $cleanup = 0;
            do {
                if (time() >= $cleanup) {
                    $this->db->executeStatement("DELETE FROM xmu_problem_assist WHERE updated_at < NOW() - INTERVAL 24 HOUR");
                    $cleanup = time() + 1800;
                }
                $task = $this->db->fetchAssociative("SELECT * FROM xmu_problem_assist
                    WHERE state = 'queued' ORDER BY updated_at, probid LIMIT 1");
                if ($task) {
                    $this->process($task, $output);
                    $this->em->clear();
                } elseif (!$input->getOption('once')) {
                    sleep(2);
                }
            } while (!$input->getOption('once'));
        } finally {
            $this->db->fetchOne("SELECT RELEASE_LOCK('xmu_assist_worker')");
        }
        return Command::SUCCESS;
    }

    private function process(array $task, OutputInterface $output): void
    {
        $key = array_intersect_key($task, array_flip(['probid', 'userid', 'request_id']));
        if (!$this->db->update('xmu_problem_assist', ['state' => 'running', 'message' => '核对题面和数据'],
            $key + ['state' => 'queued'])) {
            return;
        }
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
            $this->jobs->checkPermission((int)$key['userid']);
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
