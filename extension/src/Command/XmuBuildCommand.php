<?php declare(strict_types=1);

namespace App\Command;

use App\Service\{XmuBuildFiles, XmuBuildJobs, XmuBuildSandbox, XmuContestCheck, XmuPrivateSubmissions, XmuProblemAccess, XmuProblemArchive, XmuProblemTrial, XmuReviewEvidence, XmuStatementLint, XmuTrialException};
use Doctrine\DBAL\Connection;
use DomainException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'xmu:build:work', description: '生成题库数据并在隔离环境中运行作者的程序')]
final class XmuBuildCommand extends Command
{
    public function __construct(
        private readonly Connection $db,
        private readonly XmuBuildFiles $files,
        private readonly XmuBuildSandbox $sandbox,
        private readonly XmuProblemAccess $access,
        private readonly XmuProblemTrial $trial,
        private readonly XmuStatementLint $lint,
        private readonly ?XmuPrivateSubmissions $submissions = null,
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
            $output->writeln('已有验题进程正在运行。');
            return Command::FAILURE;
        }
        try {
            $this->db->executeStatement("UPDATE xmu_problem_build SET state = 'queued', message = '等待恢复' WHERE state = 'running'");
            if ($this->submissions) {
                $this->db->executeStatement("UPDATE xmu_private_submission SET state = 'queued' WHERE state = 'running'");
            }
            $privateTurn = false;
            do {
                $job = $this->db->fetchAssociative("SELECT probid, userid, version, fingerprint
                    FROM xmu_problem_build WHERE state = 'queued' ORDER BY updated_at, probid LIMIT 1");
                // 两条队列同时有任务时轮流处理，保留原有单进程资源上限。
                $private = $this->submissions && ($privateTurn || !$job)
                    ? $this->db->fetchOne("SELECT submitid FROM xmu_private_submission WHERE state = 'queued' ORDER BY submitid LIMIT 1")
                    : null;
                if ($private && !XmuContestCheck::shouldPauseProblemJobs($this->db)) {
                    $this->submissions->process((int)$private, $this->sandbox);
                    $privateTurn = false;
                } elseif ($job && $this->mayContinue(['probid' => $job['probid'], 'userid' => $job['userid'],
                    'version' => $job['version'], 'state' => 'queued'])) {
                    $this->process($job, $output);
                    $privateTurn = true;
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
            $report = json_decode((string)$this->db->fetchOne(
                'SELECT report FROM xmu_problem_build WHERE probid = ? AND userid = ? AND version = ?',
                [$key['probid'], $key['userid'], $key['version']]
            ), true);
            $change = ['state' => 'draft', 'message' => '编辑权限已变化，验题已取消。'];
            if (!empty($report['preparing'])) {
                unset($report['preparing']);
                $change['state'] = 'ready';
                $change['report'] = json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
            $this->db->update('xmu_problem_build', $change, $key);
            return false;
        }
        if (XmuContestCheck::shouldPauseProblemJobs($this->db)) {
            if ($key['state'] === 'running') {
                $this->db->update('xmu_problem_build', ['state' => 'queued', 'message' => '正式赛结束后自动验题'], $key);
            } else {
                $this->db->executeStatement("UPDATE xmu_problem_build SET message = '正式赛结束后自动验题'
                    WHERE state = 'queued' AND message <> '正式赛结束后自动验题'");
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
        $previous = null;
        $package = null;
        try {
            // 正式比赛期间只检查队列，不反复读取源码与手填数据。
            $saved = $this->db->fetchAssociative("SELECT draft, report FROM xmu_problem_build
                WHERE probid = ? AND userid = ? AND version = ? AND state = 'running'",
                [$pid, $job['userid'], $job['version']]);
            if (!$saved) {
                return;
            }
            $old = json_decode($saved['report'] ?? 'null', true);
            $review = $old['review'] ?? null;
            if (!empty($old['preparing'])) {
                unset($old['preparing']);
                $previous = $old;
            }
            $storedDraft = $saved['draft'];
            $draft = XmuBuildJobs::draft($storedDraft);
            unset($saved, $old);
            $snapshot = $this->files->snapshot($pid, $job['fingerprint']);
            $report['reportOnly'] = $snapshot['reportOnly'] || isset($draft['checker']);
            if (isset($draft['checker'])) {
                $report['privateChecker'] = true;
                $report['currentData'] = false;
            }
            $problem = $snapshot['problem'];
            $last = 0.0;
            $checked = $started;
            $progress = function (string $message) use ($key, $started, &$last, &$checked): void {
                $now = microtime(true);
                if ($now - $started > 480) {
                    throw new DomainException('本次验题已超过 8 分钟，请减少测试点或缩短运行时间。');
                }
                if ($now - $checked >= 1.0) {
                    $checked = $now;
                    if (!$this->mayContinue($key)) {
                        throw new DomainException('验题已暂停。');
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
                    throw new DomainException('验题已取消。');
                }
            };
            if ($previous) {
                $report = $previous;
                $result['additions'] = $this->files->recoverAdditions($snapshot, $draft, $report, $this->sandbox, $this->trial, $progress);
            } else {
                $draft['verifyMaterials'] = $review !== null;
                $statement = $this->files->statement($pid, $problem);
                $report['lint'] = $this->lint->lint($problem['problemstatement_type'], $statement);
                $linked = $problem['problemstatement_type'] === 'html' && XmuProblemArchive::hasSampleSlot($statement);
                $result = $this->files->trial($snapshot, $pid, $draft, $linked, $this->sandbox, $this->trial, $progress);
                $report = $result['report'] + $report;
                if ($report['passed'] && $review !== null) {
                    $report['qualification'] = XmuReviewEvidence::qualification($snapshot, $draft, $report, $review);
                }
                unset($report['rejectsEmpty'], $report['reusedSeeds']);
            }
            if ($report['passed']) {
                $this->files->snapshot($pid, $job['fingerprint']);
                if (!$report['reportOnly']) {
                    $progress('正在打包');
                    try {
                        $package = $this->files->package($snapshot, $statement, $result['cases']);
                        $report['digest'] = hash('sha256', $package);
                    } catch (DomainException $e) {
                        if ($e->getCode() !== 413) {
                            throw $e;
                        }
                        $report['reportOnly'] = $report['incremental'] = true;
                        $report['packageError'] = $e->getMessage();
                        $result['additions'] = array_intersect_key($result['cases'], XmuBuildFiles::extraRows($report));
                    }
                }
                if ($report['reportOnly'] && XmuBuildFiles::additions($snapshot, $draft, $report)) {
                    $progress('正在保存新增正式点');
                    try {
                        $package = XmuBuildFiles::additionPackage($snapshot, $result['additions'], !empty($report['incremental']));
                        $report['additionDigest'] = hash('sha256', $package);
                    } catch (DomainException $e) {
                        $report['prepareError'] = $e->getCode() === 413 ? $e->getMessage()
                            : '新增正式点无法保存，请核对数据大小后重新验题。';
                    }
                }
                $state = 'ready';
                $message = count($report['rows']) . ' 个测试点，验题符合预期。';
            } else {
                $state = 'failed';
                $message = $report['message'] ?? '对拍结果与预期不符。';
                $failure = XmuReviewEvidence::assessment($report, $draft, 0, $draft);
            }
        } catch (\Throwable $e) {
            $state = 'failed';
            $message = $e instanceof DomainException ? $e->getMessage() : '验题中断，请稍后重试。';
            if ($e instanceof XmuTrialException) {
                $report['target'] = $e->target;
                if (isset($draft)) {
                    $failure = XmuReviewEvidence::failure($e, count($draft['manual']));
                }
            } elseif (!$e instanceof DomainException) {
                $output->writeln(sprintf('验题中断，%s（%s 第 %d 行）', $e::class, basename($e->getFile()), $e->getLine()));
            }
        }
        if (!$this->mayContinue($key)) {
            return;
        }
        if ($previous && $state === 'failed') {
            $state = 'ready';
            $message = '复核未通过，原报告已保留。请重新验题。';
            $report = $previous;
            $report['prepareError'] = $message;
            $package = null;
        } elseif (isset($failure) && ($repair = XmuReviewEvidence::diagnostic($failure, $draft))) {
            $report['repair'] = $repair;
        }
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        $json = json_encode($report, $flags);
        if ($package !== null && !XmuBuildFiles::fitsSqlPacket($storedDraft, $json, $package)) {
            $package = null;
            unset($report['additionDigest'], $report['digest']);
            $report['prepareError'] = '草稿、报告和验题包合计超出数据库 128 MiB 包限制，请减少本次新增数据。';
            $json = json_encode($report, $flags);
        }
        $this->db->update('xmu_problem_build', compact('state', 'message', 'package') + ['report' => $json], $key);
    }
}
