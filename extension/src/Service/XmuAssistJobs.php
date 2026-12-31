<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\Problem;
use Doctrine\DBAL\{ArrayParameterType, Connection};
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;

/** 确认检查时保存本人的原稿。候选稿只有在明确采纳后才能替换原稿。 */
final class XmuAssistJobs
{
    private const BLOCK_PREVIOUS = "state IN ('queued', 'running', 'ready', 'failed')";

    public function __construct(
        private readonly Connection $db,
        private readonly EntityManagerInterface $em,
        private readonly XmuProblemAccess $access,
        private readonly XmuProblemEditor $editor,
        private readonly XmuBuildFiles $files,
        private readonly XmuBuildJobs $build,
        private readonly ?XmuAssistConfig $config = null,
    ) {}

    public static function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function canReview(int $pid, int $uid): bool
    {
        return $this->access->canRun($pid, $uid);
    }

    private function online(): bool
    {
        return (bool)$this->db->fetchOne("SELECT IS_USED_LOCK('xmu_assist_worker') IS NOT NULL");
    }

    /** 可选服务未安装时隐藏入口。工作进程离线时仍可查看和撤销本人的任务。 */
    public function available(int $pid, int $uid): bool
    {
        return $this->online() || (
            $this->db->fetchOne("SELECT 1 FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_name = 'xmu_problem_assist'")
            && $this->db->fetchOne('SELECT 1 FROM xmu_problem_assist WHERE probid = ? AND userid = ?', [$pid, $uid])
        );
    }

    public function checkPermission(int $pid, int $uid): void
    {
        if (!$this->canReview($pid, $uid)) {
            throw new DomainException('题目或账号权限已变化，检查已停止。');
        }
        if (XmuContestCheck::shouldPauseProblemJobs($this->db)) {
            throw new DomainException('比赛进行中，暂不发送题目或执行复测。');
        }
    }

    public function checkSource(array $task): void
    {
        $pid = (int)$task['probid'];
        $this->verifyVersion($pid, (int)$task['userid'], (int)$task['version'], false);
        if ($task['impact'] !== $this->access->impact($pid, false)['token']) {
            throw new DomainException('关联比赛或提交已变化，请刷新后重新检查。', 409);
        }
        $this->verifySnapshot($pid, $task['fingerprint']);
    }

    private function verifySnapshot(int $pid, string $fingerprint): array
    {
        try {
            return $this->files->snapshot($pid, $fingerprint);
        } catch (DomainException $e) {
            throw new DomainException($e->getMessage(), 409, $e);
        }
    }

    private function verifyVersion(int $pid, int $uid, int $version, bool $lock = true): void
    {
        $current = $this->db->fetchAssociative('SELECT version, state FROM xmu_problem_build
            WHERE probid = ? AND userid = ?' . ($lock ? ' FOR UPDATE' : ''), [$pid, $uid]);
        if ($version !== (int)($current['version'] ?? 0) || in_array($current['state'] ?? '', ['queued', 'running'], true)) {
            throw new DomainException('验题草稿已变化或正在运行，请刷新后重新检查。', 409);
        }
    }

    public static function canRevise(array $review): bool
    {
        return ($review['policy'] ?? null) === XmuProblemReview::POLICY
            && ((!empty($review['questions']) && !empty($review['canEdit'])) || self::canResume($review));
    }

    public static function canResume(array $review): bool
    {
        return self::canRepair($review) || (XmuProblemReview::draftQuestions($review)
            && (!$review['changes'] || isset($review['candidate']['draft'], $review['candidate']['reasons'])));
    }

    public static function canRepair(array $review): bool
    {
        return ($review['policy'] ?? null) === XmuProblemReview::POLICY && ($review['questions'] ?? null) === []
            && (($review['trialPassed'] ?? null) === false || !empty($review['missing']))
            && (!empty($review['repair']) || !empty($review['legacy']))
            && (isset($review['candidate']['draft']) || !empty($review['fromBuild']));
    }

    public static function recheckFirst(array $review): bool
    {
        $repair = $review['repair'] ?? [];
        if (!self::canRepair($review) || empty($review['candidate']['draft']) || !empty($review['legacy'])
            || ($review['trialPassed'] ?? null) !== false || ($repair['phase'] ?? null) !== 'draft'
            || ($repair['caseSource'] ?? null) !== 'seeds') {
            return false;
        }
        if (($repair['kind'] ?? null) === 'OLE' && ($repair['source'] ?? null) === 'solution') {
            return !isset($repair['seedIndex']) && !isset($repair['outputLimitBytes']);
        }
        // 旧版批次超限与普通生成器故障共用诊断码，只认本机复测写入的固定检查项。
        $index = $repair['seedIndex'] ?? null;
        $seeds = $review['candidate']['draft']['seeds'] ?? null;
        $check = $review['checks'][1] ?? null;
        $point = '正式点 (?:[1-9][0-9]?|100)';
        return ($repair['kind'] ?? null) === 'generator_invalid' && ($repair['source'] ?? null) === 'generator'
            && !isset($repair['batchLimitBytes']) && is_int($index) && $index > 0 && is_string($seeds)
            && trim(preg_split('/\r\n?|\n/', $seeds)[$index - 1] ?? '') !== '' && is_string($check)
            && preg_match("/\A复测未通过，(?:加入{$point} 后|生成{$point} 的答案后)，测试数据总计超过 32 MiB。\z/", $check) === 1;
    }

    /** 已交给本机验题的原稿，只接续同一请求、版本和快照的失败报告。 */
    private function previous(int $pid, int $uid, array $row): ?array
    {
        if ($row['state'] === 'started') {
            if (!empty(json_decode($row['review'] ?? 'null', true)['readOnly'])) {
                return null;
            }
            $diagnosis = $this->db->fetchOne("SELECT JSON_EXTRACT(report, '$.repair') FROM xmu_problem_build
                WHERE probid = ? AND userid = ? AND state = 'failed' AND version = ? AND fingerprint = ?
                    AND JSON_VALUE(draft, '$.lastRequest') = ?",
                [$pid, $uid, $row['version'], $row['fingerprint'], $row['id']]);
            if (!$diagnosis) {
                return null;
            }
            $draft = XmuBuildJobs::draft($row['draft']);
            $repair = XmuProblemReview::repairTarget(json_decode($diagnosis, true, flags: JSON_THROW_ON_ERROR), $draft, $draft);
            if (!$repair) {
                return null;
            }
            return ['policy' => XmuProblemReview::POLICY, 'fromBuild' => true, 'repair' => $repair,
                'trialPassed' => false, 'passed' => false, 'rounds' => 1, 'canEdit' => false, 'statement' => false,
                'questions' => [], 'checks' => [], 'changes' => [], 'confirmations' => [], 'lint' => [],
                'missing' => '', 'summary' => '', 'pauseReason' => '原稿验题未通过，可按失败原因修复。'];
        }
        $review = json_decode($row['review'] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
        if ($row['state'] === 'failed') {
            if (!self::canResume($review['resume'] ?? [])) {
                return null;
            }
            $message = $row['message'] ?? '';
            $notice = in_array($message, XmuProblemReview::RETRY_REASONS, true) ? $message : '本次修改未完成。';
            if (!empty($review['resume']['changes']) || !empty($review['resume']['questions'])) {
                $notice .= '已保留上次建议。';
            }
            return ['retryNotice' => $notice] + $review['resume'];
        }
        if (!isset($review['candidate']) && !empty($review['changes']) && XmuProblemReview::draftQuestions($review)) {
            try {
                $review['candidate'] = XmuProblemReview::legacyCandidate($review, XmuBuildJobs::draft($row['draft']));
            } catch (DomainException) {
                $review['pauseReason'] = '旧建议无法完整恢复，请保留原稿并重新验题。';
            }
            return $review;
        }
        if ($review && (!array_key_exists('repair', $review)
                || ($review['repair'] === [] && isset($review['rounds']) && ($review['passed'] ?? null) === false))
            && !isset($review['candidate']) && !empty($review['changes']) && ($review['trialPassed'] ?? true) === false) {
            try {
                $before = XmuBuildJobs::draft($row['draft']);
                $candidate = XmuProblemReview::legacyCandidate($review, $before);
                if (isset($review['repair'])) {
                    $draft = $candidate['draft'];
                    $count = count($before['manual']);
                    if (count($draft['manual']) <= $count || !$this->canReview($pid, $uid)) {
                        return $review;
                    }
                    $snapshot = $this->verifySnapshot($pid, $row['fingerprint']);
                    $problem = $this->em->find(Problem::class, $pid);
                    $index = $problem ? $this->files->retainedDuplicate($snapshot, $draft, $count,
                        XmuProblemArchive::linkedSamples($problem)) : null;
                    if ($index === null) {
                        return $review;
                    }
                    $review['repair'] = XmuProblemReview::repairTarget([
                        'kind' => 'duplicate_input', 'caseSource' => 'extraTests', 'manualIndex' => $index,
                    ], $before, $draft);
                    if (!$review['repair']) {
                        return $review;
                    }
                }
                $review['candidate'] = $candidate;
                $review['legacy'] = true;
            } catch (DomainException) {
                // 无法无损恢复的旧建议仍可查阅，但不能从展示文本推断程序或数据。
            }
        }
        return $review;
    }

    public static function guidance(array $review, string $selection, string $note): array
    {
        $indices = json_decode($selection, false, 3);
        $questions = $review['questions'] ?? [];
        if (!self::canRevise($review) || !is_array($indices) || !array_is_list($indices) || count($indices) !== count($questions)) {
            throw new DomainException('请核对本次修订稿的选项。');
        }
        if (!mb_check_encoding($note, 'UTF-8') || mb_strlen($note) > 500 || str_contains($note, "\0")) {
            throw new DomainException('补充要求最多 500 字。');
        }
        $decisions = [];
        foreach ($questions as $index => $item) {
            $choice = $indices[$index];
            if (!is_int($choice) || !isset($item['options'][$choice])) {
                throw new DomainException('选项已失效，请刷新后重新选择。');
            }
            $decisions[] = ['path' => $item['path'], 'question' => $item['question'], 'answer' => $item['options'][$choice]];
        }
        $guidance = ['decisions' => $decisions ?: ($review['candidate']['decisions'] ?? []), 'note' => trim($note)];
        if (empty($review['canEdit']) && $guidance['decisions']) {
            $guidance['draftOnly'] = true;
            $guidance['comparison'] = $review['comparison']['mode'];
        }
        return $guidance;
    }

    public function enqueue(int $pid, int $uid, int $version, string $fingerprint, string $text, ?array $revision = null,
                            ?string $requestId = null, bool $removeChecker = false): void
    {
        $requestId ??= bin2hex(random_bytes(16));
        if (!preg_match('/^[a-f0-9]{32}$/D', $requestId)) {
            throw new DomainException('检查请求编号无效，请刷新后重试。');
        }
        $input = XmuBuildJobs::draft($text);
        $this->db->transactional(function () use ($pid, $uid, $version, $fingerprint, $input, $revision, $requestId,
            $removeChecker): void {
            $this->db->fetchOne('SELECT probid FROM problem WHERE probid = ? FOR UPDATE', [$pid]);
            $this->db->fetchOne('SELECT userid FROM user WHERE userid = ? FOR UPDATE', [$uid]);
            $this->checkPermission($pid, $uid);
            if (!$this->online()) {
                throw new DomainException('检查服务暂时离线，请稍后重新发起。');
            }
            $this->config?->requireReady($uid);
            $this->verifyVersion($pid, $uid, $version);
            $last = $this->db->fetchAssociative('SELECT state, request_id FROM xmu_problem_assist
                WHERE probid = ? AND userid = ? FOR UPDATE', [$pid, $uid]);
            if (in_array($last['state'] ?? '', ['queued', 'running'], true)) {
                throw new DomainException('本题已在检查中。');
            }
            if (($last['request_id'] ?? null) === $requestId) {
                throw new DomainException('这次检查已提交，请查看结果。');
            }
            $snapshot = $this->verifySnapshot($pid, $fingerprint);
            if ($snapshot['checker'] !== null && isset($input['checker'])) {
                throw new DomainException('题目已有比较规则，请先移除草稿特判再验题。');
            }
            $draft = self::encode($input);
            $impact = $this->access->impact($pid, false)['token'];
            $context = ['policy' => XmuProblemReview::POLICY];
            if ($revision !== null) {
                $previous = $this->db->fetchAssociative("SELECT request_id AS id, state, message, version, fingerprint, impact, draft, review
                    FROM xmu_problem_assist WHERE probid = ? AND userid = ? AND request_id = ?
                    AND state IN ('ready', 'started', 'failed') FOR UPDATE",
                    [$pid, $uid, $revision['id']]);
                if (!$previous || (int)$previous['version'] !== $version || $previous['fingerprint'] !== $fingerprint
                    || $previous['impact'] !== $impact || $previous['draft'] !== $draft) {
                    throw new DomainException('题目、建议或验题草稿已变化，请核对后重新检查。', 409);
                }
                $review = $this->previous($pid, $uid, $previous) ?? throw new DomainException('未找到可继续的建议。', 409);
                self::checkPolicy($review);
                $context['guidance'] = self::guidance($review, $revision['selection'], $revision['note']);
                if ($previous['state'] === 'failed' && in_array($previous['message'], XmuProblemReview::RETRY_REASONS, true)) {
                    $context['guidance']['retryReason'] = $previous['message'];
                }
                if (self::canResume($review)) {
                    $context['resume'] = $review;
                } elseif (isset($review['candidate']['reasons'])) {
                    $context['base'] = ['policy' => XmuProblemReview::POLICY] + $review['candidate'];
                }
            }
            $saved = json_decode($this->db->fetchOne('SELECT draft FROM xmu_problem_build WHERE probid = ? AND userid = ?',
                [$pid, $uid]) ?: '{}', true, flags: JSON_THROW_ON_ERROR);
            unset($saved['lastRequest']);
            // 追加或应用后 base 会排到草稿末尾，键顺序变化不应清空已保存的报告。
            ksort($saved);
            ksort($input);
            if ($saved !== $input) {
                $problem = $this->em->find(Problem::class, $pid) ?? throw new DomainException('题目已不存在。');
                $this->build->change($problem, $uid, $version, 'save', $draft, $fingerprint, $requestId,
                    removeChecker: $removeChecker);
                ++$version;
            }
            $key = ['probid' => $pid, 'userid' => $uid];
            $values = [
                'request_id' => $requestId, 'version' => $version,
                'state' => 'queued', 'fingerprint' => $fingerprint, 'impact' => $impact,
                'draft' => $draft, 'message' => isset($context['resume']['repair']['source']) ? '等待修复' : ($revision ? '等待修订稿' : '等待检查'),
                'review' => $revision ? self::encode($context) : null,
            ];
            if ($last) {
                $this->db->update('xmu_problem_assist', $values, $key);
            } else {
                $this->db->insert('xmu_problem_assist', $key + $values);
            }
        });
    }

    /** 由执行检查的进程领取，取消、重复或已被替换的请求不能再次发给模型。 */
    public function claim(int $pid, int $uid, string $id): ?array
    {
        $key = ['probid' => $pid, 'userid' => $uid, 'request_id' => $id];
        if (!$this->db->update('xmu_problem_assist', ['state' => 'running', 'message' => '核对题面和数据'],
            $key + ['state' => 'queued'])) {
            return null;
        }
        return $this->db->fetchAssociative("SELECT * FROM xmu_problem_assist
            WHERE probid = ? AND userid = ? AND request_id = ? AND state = 'running'", [$pid, $uid, $id]) ?: null;
    }

    private static function checkPolicy(array $review): void
    {
        if (($review['policy'] ?? null) !== XmuProblemReview::POLICY) {
            throw new DomainException('检查规则已更新，请重新检查。', 409);
        }
    }

    private static function approval(array $review, string $id): ?string
    {
        if (($review['policy'] ?? null) !== XmuProblemReview::POLICY || ($review['trialPassed'] ?? null) !== true
            || ($review['questions'] ?? null) !== [] || !empty($review['pauseReason']) || ($review['missing'] ?? null) !== ''
            || !is_bool($review['canEdit'] ?? null) || ($review['canEdit'] && XmuProblemReview::needsStatementEdit($review))) {
            return null;
        }
        $candidate = $review['candidate'] ?? null;
        $code = $candidate['draft']['solution']['code'] ?? null;
        if (!is_string($code) || trim($code) === '' || !is_array($candidate['statement'] ?? null)
            || !is_array($review['changes'] ?? null) || !$review['changes'] || !is_bool($review['statement'] ?? null)
            || ($review['statement'] && (!$review['canEdit'] || empty($candidate['bodyHash'])))) {
            return null;
        }
        $confirmations = $review['confirmations'] ?? null;
        if (!is_array($confirmations) || !array_is_list($confirmations)) {
            return null;
        }
        foreach ($confirmations as $key) {
            if (!in_array($key, ['answers', 'statement', 'validator', 'generator', 'trials', 'reference', 'checker', 'meaning'], true)) {
                return null;
            }
        }
        if (in_array('meaning', $confirmations, true) !== !empty($candidate['decisions'])
            || (!empty($candidate['decisions']) && ($review['canEdit'] || $review['statement']))) {
            return null;
        }
        foreach ($review['changes'] as $change) {
            $path = $change['path'] ?? '';
            $required = str_starts_with($path, 'manual.') ? 'answers' : match ($path) {
                'validator', 'validator.invalid' => 'validator',
                'generator', 'seeds' => 'generator',
                'trial.wa', 'trial.ac' => 'trials',
                'checker', 'checker.tests' => 'checker',
                default => null,
            };
            if ($required && !in_array($required, $confirmations, true)) {
                return null;
            }
        }
        $mode = $review['comparison']['mode'] ?? null;
        $checker = $candidate['draft']['checker'] ?? null;
        $after = array_column($review['changes'], 'after', 'path');
        if (!in_array($mode, ['standard', 'existing', 'custom'], true)
            || !is_string($review['comparison']['reason'] ?? null) || trim($review['comparison']['reason']) === ''
            || ($mode === 'custom') !== in_array('checker', $confirmations, true)
            || ($checker !== null && (!in_array($mode, ['custom', 'existing'], true)
                || empty($checker['tests']) || !is_array($checker['tests'])
                || ($review['checkerTests'] ?? null) !== count($checker['tests'])))
            || ($mode === 'custom' && (empty($checker['code']) || ($after['checker'] ?? null) !== $checker['code']
                || ($after['checker.tests'] ?? null) !== XmuProblemReview::checkerExamples($checker['tests'])))) {
            return null;
        }
        $evidence = $review['evidence'] ?? null;
        if (!in_array($evidence, ['original', 'manual', 'reference', 'self_consistent_only'], true)
            || ($evidence === 'self_consistent_only' && !in_array('answers', $confirmations, true))
            || ($evidence === 'reference') !== in_array('reference', $confirmations, true)
            || ($review['passed'] ?? null) !== self::independentlyVerified($evidence, $confirmations)) {
            return null;
        }
        $approval = [$id, $review['policy'], $evidence, $confirmations, $review['comparison'], $review['changes'], $candidate];
        if ($review['canEdit'] && $review['lint']) {
            $approval[] = $review['lint'];
        }
        return hash('sha256', self::encode($approval));
    }

    public static function independentlyVerified(string $evidence, array $confirmations): bool
    {
        return in_array($evidence, ['original', 'manual'], true)
            && !array_intersect($confirmations, ['validator', 'generator', 'trials', 'checker', 'meaning']);
    }

    private static function approvedCandidate(array $review, string $id, string $approval, bool $confirmed): array
    {
        self::checkPolicy($review);
        $expected = self::approval($review, $id);
        if ($expected === null || !hash_equals($expected, $approval)) {
            throw new DomainException('当前修订稿未通过检查或差异已变化，请刷新后核对。');
        }
        if ($review['confirmations'] && !$confirmed) {
            throw new DomainException('请先核对并确认本次修改。');
        }
        return $review['candidate'];
    }

    /** 同一道题可能有多份报告，重检只阻止该账号对应版本的绿勾和旧包写回。 */
    public static function blockedVersions(Connection $db, array $uids, array $pids): array
    {
        if (!$uids || !$pids) {
            return [];
        }
        try {
            $jobs = $db->iterateAssociative(
                "SELECT userid, probid, version, CASE WHEN state = 'ready'
                         OR (state = 'failed' AND JSON_CONTAINS_PATH(review, 'one', '$.resume')) THEN 'review'
                         ELSE state END AS state
                   FROM xmu_problem_assist WHERE userid IN (?) AND probid IN (?)
                    AND " . self::BLOCK_PREVIOUS,
                [$uids, $pids], [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER]
            );
            $blocked = [];
            foreach ($jobs as $job) {
                $blocked[$job['userid']][$job['probid']] = ['version' => (int)$job['version'], 'state' => $job['state']];
            }
            return $blocked;
        } catch (TableNotFoundException) {
            return [];
        }
    }

    /** 兼容旧报告。仅本机拒收整份建议时提供重新开始入口。 */
    private static function privacyRejected(array $review): bool
    {
        return ($review['pauseReason'] ?? null) === XmuProblemReview::PRIVACY_REJECTED
            && ($review['comparison']['mode'] ?? null) === 'uncertain'
            && ($review['comparison']['reason'] ?? null) === XmuProblemReview::PRIVACY_REJECTED
            && ($review['passed'] ?? null) === false && ($review['trialPassed'] ?? null) === false
            && ($review['statement'] ?? null) === false && ($review['missing'] ?? null) === ''
            && ($review['evidence'] ?? null) === 'none'
            && ($review['questions'] ?? null) === [] && ($review['changes'] ?? null) === []
            && ($review['checks'] ?? null) === [] && ($review['confirmations'] ?? null) === []
            && ($review['repair'] ?? null) === [] && !isset($review['candidate'])
            && !$review['canRevise'] && $review['approval'] === null;
    }

    public function status(int $pid, int $uid): array
    {
        $row = $this->db->fetchAssociative("SELECT request_id AS id, version, state, message, fingerprint, impact,
                   " . self::BLOCK_PREVIOUS . " AS blockPrevious,
                   IF(state IN ('ready', 'failed', 'started'), review, NULL) AS review,
                   IF(state IN ('ready', 'failed', 'started'), draft, NULL) AS draft
            FROM xmu_problem_assist WHERE probid = ? AND userid = ?", [$pid, $uid]);
        if (!$row) {
            return ['state' => 'none'];
        }
        $row['version'] = (int)$row['version'];
        $row['blockPrevious'] = (bool)$row['blockPrevious'];
        $row['stale'] = false;
        if (in_array($row['state'], ['ready', 'failed', 'started'], true)) {
            $row['review'] = $this->previous($pid, $uid, $row);
        }
        if ($row['review']) {
            unset($row['review']['canRetry'], $row['review']['recheckFirst']);
            if ($row['state'] !== 'ready') {
                $row['state'] = 'ready';
                $row['message'] = '仍需检查';
                $row['blockPrevious'] = true;
            }
            try {
                self::checkPolicy($row['review']);
                $this->checkSource($row + ['probid' => $pid, 'userid' => $uid]);
                $row['review']['approval'] = self::approval($row['review'], $row['id']);
                $row['review']['canRepair'] = self::canRepair($row['review']);
                $row['review']['canRevise'] = self::canRevise($row['review']);
                if (self::recheckFirst($row['review'])) {
                    $row['review']['recheckFirst'] = true;
                }
                if (!empty($row['review']['candidate']['decisions'])) {
                    $row['review']['meaning'] = array_map(static fn(array $item) =>
                        ['question' => $item['question'], 'answer' => $item['answer']['wording']], $row['review']['candidate']['decisions']);
                }
                if (self::privacyRejected($row['review'])) {
                    $row['review']['canRetry'] = true;
                }
                if (!empty($row['review']['trialPassed']) && !empty($row['review']['canEdit']) && !empty($row['review']['lint'])
                    && empty($row['review']['pauseReason']) && !$row['review']['canRevise'] && !isset($row['review']['candidate'])) {
                    $row['review']['pauseReason'] = '旧建议未保存完整草稿。请核对题面后重新验题。';
                }
                if ($row['review']['canRevise'] || isset($row['review']['candidate'])) {
                    // 刷新后可恢复本次检查时的原始输入，候选稿只供服务端采纳。
                    $row['original'] = json_decode($row['draft'], true, flags: JSON_THROW_ON_ERROR);
                }
            } catch (DomainException) {
                $row['stale'] = true;
                $row['review']['approval'] = null;
                $row['review']['canRepair'] = false;
                $row['review']['canRevise'] = false;
            }
        } elseif ($row['state'] === 'started') {
            $row['warning'] = $row['message'];
        } elseif (in_array($row['state'], ['queued', 'running'], true) && !$this->online()) {
            $row['message'] = '检查服务离线，可取消本次检查。';
        }
        unset($row['fingerprint'], $row['impact'], $row['draft'], $row['review']['candidate']);
        return $row;
    }

    public function discard(int $pid, int $uid, string $id): void
    {
        $this->db->transactional(function () use ($pid, $uid, $id): void {
            $row = $this->db->fetchAssociative('SELECT request_id AS id, version, fingerprint, state, draft, review
                FROM xmu_problem_assist WHERE probid = ? AND userid = ? AND request_id = ? FOR UPDATE', [$pid, $uid, $id]);
            if (!$row || ($row['state'] === 'started' && !$this->previous($pid, $uid, $row))) {
                return;
            }
            $key = ['probid' => $pid, 'userid' => $uid, 'request_id' => $id];
            if (in_array($row['state'], ['queued', 'running'], true)) {
                $resume = json_decode($row['review'] ?? 'null', true, flags: JSON_THROW_ON_ERROR)['resume'] ?? [];
                if (self::canResume($resume)) {
                    $resume['retryNotice'] = '已取消，保留上次建议。';
                    $this->db->update('xmu_problem_assist', ['state' => 'ready', 'request_id' => bin2hex(random_bytes(16)),
                        'review' => self::encode($resume), 'message' => '仍需检查'], $key);
                    return;
                }
            }
            $this->db->delete('xmu_problem_assist', $key);
        });
    }

    /** 在同一事务里核对取消、版本和权限，原稿只入本地验题队列一次。 */
    public function runOriginal(array $task, string $message = '', bool $readOnly = false, ?array $review = null): void
    {
        $pid = (int)$task['probid'];
        $uid = (int)$task['userid'];
        $id = $task['request_id'];
        $this->db->transactional(function () use ($pid, $uid, $id, $task, $message, $readOnly, $review): void {
            $this->access->lockForApply($pid, $this->access->contests($pid), $task['impact']);
            $this->db->fetchOne('SELECT userid FROM user WHERE userid = ? FOR UPDATE', [$uid]);
            if (!$this->db->fetchOne("SELECT 1 FROM xmu_problem_assist
                    WHERE probid = ? AND userid = ? AND request_id = ? AND state = 'running' FOR UPDATE", [$pid, $uid, $id])) {
                return;
            }
            $this->checkPermission($pid, $uid);
            $this->checkSource($task);
            $version = (int)$task['version'];
            $problem = $this->em->find(Problem::class, $pid) ?? throw new DomainException('题目已不存在。');
            $this->build->change($problem, $uid, $version, 'run', $task['draft'], $task['fingerprint'], $id, true,
                review: $readOnly ? null : $review);
            $this->db->update('xmu_problem_assist', ['state' => 'started', 'version' => $version + 1,
                'review' => $readOnly ? self::encode(['readOnly' => true]) : null,
                'message' => $message ? $message . '已按原稿提交验题。' : ''],
                ['probid' => $pid, 'userid' => $uid, 'request_id' => $id]);
        });
    }

    public function accept(int $pid, int $uid, string $id, string $text, string $approval, bool $confirmed = false): void
    {
        $key = [$pid, $uid, $id];
        $sql = "SELECT impact FROM xmu_problem_assist
                 WHERE probid = ? AND userid = ? AND request_id = ? AND state = 'ready'";
        $impact = $this->db->fetchOne($sql, $key);
        if (!$impact) {
            throw new DomainException('这份建议已失效，请重新检查。', 409);
        }
        $contests = $this->access->contests($pid);
        $this->db->transactional(function () use ($pid, $uid, $id, $key, $impact, $contests, $text, $approval, $confirmed): void {
            try {
                $this->access->lockForApply($pid, $contests, $impact);
            } catch (DomainException $e) {
                throw new DomainException($e->getMessage(), 409, $e);
            }
            $this->db->fetchOne('SELECT userid FROM user WHERE userid = ? FOR UPDATE', [$uid]);
            $this->checkPermission($pid, $uid);
            $row = $this->db->fetchAssociative("SELECT version, fingerprint, draft, review FROM xmu_problem_assist
                WHERE probid = ? AND userid = ? AND request_id = ? AND state = 'ready' FOR UPDATE", $key);
            if (!$row || $row['draft'] !== self::encode(XmuBuildJobs::draft($text))) {
                throw new DomainException('当前输入已变化。请保留修改并重新检查。', 409);
            }
            $version = (int)$row['version'];
            $this->verifyVersion($pid, $uid, $version);
            $this->verifySnapshot($pid, $row['fingerprint']);
            $review = json_decode($row['review'], true, flags: JSON_THROW_ON_ERROR);
            $candidate = self::approvedCandidate($review, $id, $approval, $confirmed);
            // 快照记录测试点表中的摘要。采纳前再核实内容表，避免文件单独变更后沿用旧复测结果。
            if ($this->db->fetchOne('SELECT 1 FROM testcase t LEFT JOIN testcase_content c USING (testcaseid)
                    WHERE t.probid = ? AND t.deleted = 0
                      AND NOT COALESCE(t.md5sum_input = MD5(c.input) AND t.md5sum_output = MD5(c.output), 0)
                    LIMIT 1 FOR UPDATE', [$pid])) {
                throw new DomainException('测试数据内容已变化或不完整，请核对后重新检查。', 409);
            }
            $problem = $this->em->find(Problem::class, $pid);
            if ($review['statement']) {
                $editable = XmuReviewStatement::editable($problem, $this->editor->fields($problem),
                    $this->access->permissions($pid, $uid, $this->access->trialMode($pid, $uid) === 'admin')[2]);
                if (!$editable) {
                    throw new DomainException('当前题面不允许写入，请核对关联比赛和提交。', 409);
                }
                $html = XmuReviewStatement::render($problem, $editable, $candidate['statement']);
                if (!hash_equals($candidate['bodyHash'] ?? '', hash('sha256', $html))) {
                    throw new DomainException('题面与复测时的修订稿不一致，请重新检查。', 409);
                }
                $problem->getProblemStatementContent()->setContent($html);
                $this->em->flush();
            }
            // 使用服务端保留的候选稿启动常规验题，客户端不能替换其中的程序或扩大写入范围。
            $this->build->change($problem, $uid, $version, 'run', self::encode($candidate['draft']),
                $this->files->snapshot($pid)['fingerprint'], $id, true, review: $candidate['review'] ?? null);
            $this->discard($pid, $uid, $id);
        });
    }
}
