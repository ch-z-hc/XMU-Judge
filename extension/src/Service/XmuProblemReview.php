<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\Problem;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;

/** 只向模型提供当前题的出题资料。判题器和所有候选改动均在本机复测。 */
final class XmuProblemReview
{
    public const POLICY = 4;
    public const PRIVACY_REJECTED = '建议未通过隐藏数据检查，请重新验题。';
    public const RETRY_REASONS = [
        'unchanged' => 'AI 没有给出有效修改。',
        'missing' => 'AI 未补齐缺少的验题材料。',
        'scope' => '修改超出本次允许的范围。',
        'format' => '修改格式或自测数据不符合要求。',
        'validator' => '校验器缺少有效的非法输入自测。',
        'program' => 'AI 返回的程序或生成参数无效。',
        'boundary' => '边界数据需要完整的输入、答案和推导。',
        'reference' => '对拍正解与标程没有实质区别。',
        'questions' => '题意问题缺少完整的改句和影响说明。',
        'capacity' => '新增数据超出剩余测试点数量。',
        'data' => '新增测试点重复或不符合要求。',
        'comparison' => '未能确认原有判题规则。',
        'privacy' => '修复建议未通过隐藏数据检查。',
        'conflict' => '建议与题意或评测要求有冲突。',
    ];
    private const MAX_EXTRA_TESTS = 10;
    public const SECTIONS = ['description' => '题目描述', 'input_format' => '输入格式',
        'output_format' => '输出格式', 'limit_and_hint' => '数据范围与提示'];
    public const GENERATE = ['validator' => '输入校验器', 'generator' => '生成器和参数', 'tests' => '边界数据',
        'trial.wa' => '典型错解', 'trial.ac' => '对拍正解'];
    private const PROGRAMS = ['solution' => '标程', 'generator' => '生成器', 'validator' => '输入校验器'];

    public function __construct(
        private readonly Connection $db,
        private readonly EntityManagerInterface $em,
        private readonly XmuAssistModel $model,
        private readonly XmuProblemAccess $access,
        private readonly XmuProblemEditor $editor,
        private readonly XmuStatementLint $lint,
        private readonly XmuBuildFiles $files,
        private readonly XmuBuildSandbox $sandbox,
        private readonly XmuProblemTrial $trial,
        private readonly ?XmuAssistConfig $config = null,
    ) {}

    private function samples(int $pid, int $count): array
    {
        $limit = max(64, min(6000, intdiv(26000, max(1, $count))));
        $points = $this->db->fetchAllAssociative(
            "SELECT t.ranknumber AS number, OCTET_LENGTH(c.input) AS inputBytes,
                    OCTET_LENGTH(c.output) AS outputBytes, LEFT(c.input, $limit) AS input, LEFT(c.output, $limit) AS output
               FROM testcase t JOIN testcase_content c USING (testcaseid)
              WHERE t.probid = ? AND t.deleted = 0 AND t.sample = 1 ORDER BY t.ranknumber LIMIT 256", [$pid]
        );
        foreach ($points as &$point) {
            foreach (['input', 'output'] as $part) {
                $value = $point[$part] ?? '';
                $point[$part] = mb_scrub($value, 'UTF-8');
                if ($point[$part . 'Bytes'] > $limit) {
                    $point['truncated'] = true;
                }
            }
        }
        return $points;
    }

    private function verify(int $pid, array $snapshot, array $draft, array $before, bool $linked, callable $progress): array
    {
        if (trim($draft['solution']['code']) === '') {
            return ['passed' => false, 'error' => '缺少标程', 'target' => ['source' => 'solution']];
        }
        $originalTests = count($snapshot['cases']) - $snapshot['samples'];
        $run = fn(array $plan) => $this->files->trial($snapshot, $pid, ['aiReview' => true] + $plan,
            $linked, $this->sandbox, $this->trial, $progress)['report'];
        $plans = ['draft' => $draft];
        if ($snapshot['cases'] && $draft['keep'] !== 'all'
            && ($originalTests || (!$linked && $draft['keep'] !== 'samples'))) {
            $plans['original'] = ['keep' => 'all', 'seeds' => '', 'manual' => [], 'originalReview' => true,
                'generator' => ['code' => '']] + $draft;
        }
        try {
            foreach ($plans as $phase => $plan) {
                if ($phase === 'original') {
                    $progress('正在核对原题全部数据', true);
                }
                $report = $run($plan);
                $assessment = XmuReviewEvidence::assessment($report, $draft, $originalTests, $before);
                if (!$assessment['passed']) {
                    return compact('phase') + $assessment;
                }
                $generated = $report['generatorHashes'] ?? array_column($report['rows'], 'inputHash', 'label');
                $nearLimit = XmuReviewEvidence::nearTimeLimit($report, (float)$snapshot['problem']['timelimit']);
                if ($generated || $nearLimit) {
                    $progress($nearLimit ? '正在复核临界耗时' : '正在复核生成数据', true);
                    $repeat = $run($plan);
                    $regenerated = $repeat['generatorHashes'] ?? array_column($repeat['rows'], 'inputHash', 'label');
                    if ($repeat['passed'] ? $generated !== $regenerated : array_diff_assoc($regenerated, $generated)) {
                        return compact('phase') + ['passed' => false, 'kind' => 'unstable',
                            'error' => '相同参数生成了不同数据，请核对随机种子。'];
                    }
                    if (!$repeat['passed']) {
                        return compact('phase') + XmuReviewEvidence::assessment($repeat, $draft, $originalTests, $before);
                    }
                    unset($repeat);
                }
                if ($phase === 'draft') {
                    $result = $assessment;
                } else {
                    $result['original'] = count($report['rows']);
                }
                unset($report);
            }
            return $result;
        } catch (XmuTrialException $e) {
            return compact('phase') + XmuReviewEvidence::failure($e, count($before['manual']));
        }
    }

    private static function editable(array $before, bool $canEdit, array $trial, array $decisions, array $generate): array
    {
        $keys = [];
        $missed = ($trial['kind'] ?? '') === 'missed_verdict';
        if (!$missed) {
            $keys[] = 'solution';
        }
        if ($canEdit) {
            $keys = array_merge($keys, $missed ? array_unique(array_column($decisions, 'path')) : array_keys(self::SECTIONS));
        }
        foreach ($generate as $key) {
            if ($missed && $key === 'validator') {
                continue;
            }
            if (in_array($key, ['generator', 'validator'], true)) {
                if (trim($before[$key]['code']) === '') {
                    $keys[] = $key;
                }
                if ($key === 'generator' && trim($before['seeds']) === '') {
                    $keys[] = 'seeds';
                }
            } elseif (in_array($key, ['trial.wa', 'trial.ac'], true) && self::trialSlot($before, $key) !== null) {
                $keys[] = $key;
            }
        }
        return $keys;
    }

    private static function trialSlot(array $draft, string $key): ?int
    {
        $expected = substr($key, 6);
        $trials = $draft['trials'];
        foreach ($trials as $i => $program) {
            if ($program['expected'] === $expected && trim($program['code']) === '') {
                return $i;
            }
        }
        foreach ($trials as $program) {
            if ($program['expected'] === $expected && ($expected !== 'ac' || trim($draft['solution']['code']) === ''
                || XmuReviewEvidence::different($program, $draft['solution']))) {
                return null;
            }
        }
        return count($trials) < 5 ? count($trials) : null;
    }

    private static function seedCount(string $seeds): int
    {
        return max(1, preg_match_all('/^[^\r\n]*\S[^\r\n]*$/m', str_replace("\r", "\n", $seeds)));
    }

    /** 只允许更换出错行的一个临时参数，保留其他行和参数结构。 */
    private static function repairSeed(string $old, string $new, int $index): void
    {
        $lines = preg_split('/\r\n?|\n/', $old);
        $updated = preg_split('/\r\n?|\n/', $new);
        $args = static fn($line) => preg_split('/\s+/u', $line, -1, PREG_SPLIT_NO_EMPTY);
        $before = $args($lines[$index - 1]);
        $after = $args($updated[$index - 1] ?? '');
        unset($lines[$index - 1], $updated[$index - 1]);
        if ($lines !== $updated || count($before) !== count($after) || count(array_diff_assoc($after, $before)) !== 1) {
            throw new DomainException('只能更换出错行的一个参数。');
        }
    }

    /** 仅在验题时使用非法样例。原稿、正式点和下载的题包不接收它们。 */
    private static function invalidInputs(mixed $items): array
    {
        if (!is_array($items) || !array_is_list($items) || !$items || count($items) > 3) {
            throw new DomainException('新校验器需要 1 至 3 组非法输入。');
        }
        $tests = [];
        foreach ($items as $item) {
            foreach (['input' => 8192, 'reason' => 1500] as $key => $max) {
                $value = $item[$key] ?? null;
                if (!is_string($value) || strlen($value) > $max || trim($value) === '' || str_contains($value, "\0")) {
                    throw new DomainException('非法输入和原因无效。');
                }
            }
            $input = str_replace(["\r\n", "\r"], "\n", $item['input']);
            $input = str_ends_with($input, "\n") ? $input : $input . "\n";
            if (strlen($input) > 8192) {
                throw new DomainException('非法输入过长。');
            }
            if (in_array($input, array_column($tests, 'input'), true)) {
                throw new DomainException('非法输入重复。');
            }
            $tests[] = ['input' => $input, 'reason' => $item['reason']];
        }
        return $tests;
    }

    private static function questions(array $items, bool $canEdit): array
    {
        if (!array_is_list($items) || count($items) > 4) {
            throw new DomainException('请逐项列出题意问题，最多 4 个。');
        }
        $validText = static fn($s, int $max) => is_string($s) && strlen($s) <= $max && !str_contains($s, "\0");
        $questions = [];
        foreach ($items as $item) {
            $path = $item['path'] ?? null;
            $question = $item['question'] ?? null;
            $choices = $item['options'] ?? null;
            if (!is_string($path) || !isset(self::SECTIONS[$path]) || !$validText($question, 800) || trim($question) === ''
                || !is_array($choices) || !array_is_list($choices) || count($choices) < ($canEdit ? 2 : 1) || count($choices) > 3) {
                throw new DomainException('请提供具体的题面问题和可选改句。');
            }
            $options = [];
            foreach ($choices as $option) {
                foreach (['label' => 180, 'wording' => 2500, 'impact' => 900] as $key => $limit) {
                    if (!$validText($option[$key] ?? null, $limit) || trim($option[$key]) === '') {
                        throw new DomainException('请补全选项名称、题面改句和影响。');
                    }
                }
                if (in_array($option['label'], array_column($options, 'label'), true)
                    || in_array($option['wording'], array_column($options, 'wording'), true)) {
                    throw new DomainException('题面改句的选项重复。');
                }
                $options[] = array_intersect_key($option, array_flip(['label', 'wording', 'impact']));
            }
            $questions[] = compact('path', 'question', 'options') + ['section' => self::SECTIONS[$path]];
        }
        return $questions;
    }

    private static function validExample(mixed $case): bool
    {
        foreach (['input', 'output', 'reason'] as $part) {
            $value = $case[$part] ?? null;
            if (!is_string($value) || strlen($value) > 8192 || trim($value) === '' || str_contains($value, "\0")) {
                return false;
            }
        }
        return true;
    }

    /** 仅拆分补全材料，保留有效项复测。改动原稿、重复字段与定向修复仍严格校验。 */
    private static function prepareMaterials(array &$reply, array $input): string
    {
        $issue = '';
        $generate = $input['generate'];
        $changes = $reply['changes'] ?? null;
        if (!is_array($changes) || !array_is_list($changes) || count($changes) > 16) {
            throw new DomainException(self::RETRY_REASONS['format']);
        }
        $seen = [];
        foreach ($changes as $index => $change) {
            $key = $change['path'] ?? null;
            if (!is_string($key) || isset($seen[$key])) {
                throw new DomainException(self::RETRY_REASONS['format']);
            }
            $seen[$key] = true;
            if (!in_array($key, $input['editable'], true)
                || !in_array($key === 'seeds' ? 'generator' : $key, $generate, true)) {
                continue;
            }
            $value = $change['value'] ?? null;
            if (!is_string($value) || trim($value) === '' || strlen($value) > 131072 || str_contains($value, "\0")
                || ($key === 'validator' && XmuReviewEvidence::emptyValidator(['code' => $value] + $input['draft'][$key]))) {
                unset($changes[$index]);
                $issue = self::RETRY_REASONS['program'];
            }
        }
        $reply['changes'] = array_values($changes);
        if (in_array('validator', $generate, true) && in_array('validator', array_column($changes, 'path'), true)) {
            $tests = [];
            $items = $reply['invalidInputs'] ?? [];
            if (is_array($items) && array_is_list($items) && count($items) <= 3) {
                foreach ($items as $item) {
                    try {
                        $test = self::invalidInputs([$item])[0];
                        $tests[$test['input']] ??= $test;
                    } catch (DomainException) {
                        continue;
                    }
                }
            }
            $reply['invalidInputs'] = array_values($tests);
            if (!$tests) {
                $issue = self::RETRY_REASONS['validator'];
            }
        }
        $points = $reply['extraTests'] ?? null;
        if (in_array('tests', $generate, true) && is_array($points) && array_is_list($points)
            && count($points) <= self::MAX_EXTRA_TESTS && $points) {
            $reply['extraTests'] = array_values(array_filter($points, self::validExample(...)));
            if (!$reply['extraTests']) {
                $issue = self::RETRY_REASONS['boundary'];
            }
        }
        return $issue;
    }

    public static function draftQuestions(array $review): bool
    {
        if (($review['policy'] ?? null) !== self::POLICY || ($review['canEdit'] ?? null) !== false
            || ($review['statement'] ?? null) !== false || ($review['passed'] ?? null) !== false
            || !in_array($review['comparison']['mode'] ?? null, ['standard', 'existing', 'uncertain', 'custom', 'unsupported'], true)
            || !is_bool($review['trialPassed'] ?? null) || !is_array($review['changes'] ?? null)
            || !array_is_list($review['changes']) || empty($review['questions']) || !is_array($review['questions'])) {
            return false;
        }
        try {
            return self::questions($review['questions'], false) === $review['questions'];
        } catch (DomainException) {
            return false;
        }
    }

    /** 语言、预期判定、沿用范围和已有输入输出不能被模型修改。 */
    public static function propose(array $reply, array $text, array $draft, bool $canEdit,
                                   array $trial = [], array $decisions = [], ?array $generate = null, bool $custom = false,
                                   array $repair = []): array
    {
        $generate ??= array_diff(array_keys(self::GENERATE), trim($draft['generator']['code']) !== '' ? ['generator'] : []);
        $editable = self::editable($draft, $canEdit, $trial, $decisions, $generate);
        if ($custom && !isset($draft['checker'])) {
            $editable[] = 'checker';
        }
        if ($repair) {
            $editable = $repair['editable'];
        }
        $validText = static fn($s, int $max) => is_string($s) && strlen($s) <= $max && !str_contains($s, "\0");
        if (!$validText($reply['summary'] ?? null, 3000) || !is_array($reply['questions'] ?? null)
            || !is_array($reply['changes'] ?? null) || !is_array($reply['extraTests'] ?? null)
            || !array_is_list($reply['changes']) || !array_is_list($reply['extraTests'])
            || count($reply['changes']) > 16 || count($reply['extraTests']) > self::MAX_EXTRA_TESTS) {
            throw new DomainException('建议格式无效或修改过多。');
        }
        try {
            $questions = self::questions($reply['questions'], $canEdit);
        } catch (DomainException $error) {
            throw new DomainException(self::RETRY_REASONS['questions'], 0, $error);
        }
        $originalText = $text;
        $originalDraft = $draft;
        $wordings = [];
        foreach ($canEdit ? $decisions : [] as $decision) {
            $wordings[$decision['path']][] = $decision['answer']['wording'];
        }
        $reasons = [];
        $issue = '';
        foreach ($reply['changes'] as $change) {
            $path = $change['path'] ?? '';
            $value = $change['value'] ?? null;
            if (!$validText($path, 60) || isset($reasons[$path]) || !$validText($value, 131072)
                || !$validText($change['reason'] ?? null, 1500) || trim($value) === '') {
                throw new DomainException('建议包含空白、过长或重复的修改。');
            }
            if (!in_array($path, $editable, true)) {
                throw new DomainException('只能修改 editable 列出的字段。请保留既有的验题程序。');
            }
            if (isset(self::SECTIONS[$path])) {
                $value = XmuReviewStatement::normalizeScripts($value);
                if (!isset($wordings[$path]) && !XmuReviewStatement::formattingOnly($text[$path], $value)) {
                    throw new DomainException('正文内容变化须先用 questions 请出题人选择，不能根据程序推定题意。');
                }
                $text[$path] = $value;
            } elseif ($path === 'checker') {
                if (trim($change['reason']) === '') {
                    throw new DomainException('请说明特判依据。');
                }
                $draft['checker'] = ['lang' => 'cpp', 'code' => $value,
                    'tests' => $draft['checker']['tests'] ?? $reply['checkerTests'] ?? []];
            } elseif ($path === 'seeds') {
                if (isset($repair['seedIndex'])) {
                    self::repairSeed($draft['seeds'], $value, $repair['seedIndex']);
                }
                $draft['seeds'] = $value;
            } elseif (str_starts_with($path, 'trial.')) {
                $i = $repair['slots'][$path] ?? self::trialSlot($draft, $path) ?? throw new DomainException('对拍程序已存在或没有空位。');
                $draft['trials'][$i] = ['lang' => $draft['trials'][$i]['lang'] ?? $draft['solution']['lang'],
                    'code' => $value, 'expected' => substr($path, 6)];
                if ($path === 'trial.ac') {
                    $referenceIndex = $i;
                }
            } else {
                $draft[$path]['code'] = $value;
                if ($path === 'validator' && XmuReviewEvidence::emptyValidator($draft[$path])) {
                    throw new DomainException('校验器没有检查输入。请保留题目的输入约束。');
                }
            }
            $reasons[$path] = $change['reason'];
        }
        if ($custom && !isset($reasons['checker'])) {
            throw new DomainException('缺少特判程序。');
        }
        foreach ($wordings as $path => $sentences) {
            if (!XmuReviewStatement::revisionOnly($originalText[$path], $text[$path], $sentences)) {
                throw new DomainException('请在所选分栏的句子之间完整补入选定改句，保留其他定义和约束。');
            }
        }
        $invalidInputs = [];
        if (isset($reasons['validator'])) {
            if (!empty($repair['invalidInputs'])) {
                $invalidInputs = self::invalidInputs($repair['invalidInputs']);
            } elseif (($reply['invalidInputs'] ?? []) === []) {
                $draft['validator'] = $originalDraft['validator'];
                unset($reasons['validator']);
            } else {
                $invalidInputs = self::invalidInputs($reply['invalidInputs']);
            }
        }
        if ((isset($reasons['generator']) || isset($reasons['seeds']))
            && (trim($draft['seeds']) === '' || trim($draft['generator']['code']) === '')) {
            $draft['generator'] = $originalDraft['generator'];
            $draft['seeds'] = $originalDraft['seeds'];
            unset($reasons['generator'], $reasons['seeds']);
        }
        $replacement = $repair['manualIndex'] ?? null;
        if ($reply['extraTests'] && $replacement !== null) {
            if (count($reply['extraTests']) !== 1
                || array_intersect(['validator', 'trial.ac'], array_column($reply['changes'], 'path'))) {
                throw new DomainException('一次只能修正出错的新增手填点或对应程序。');
            }
        } elseif ($reply['extraTests'] && !in_array('tests', $generate, true)) {
            throw new DomainException('没有可新增的边界数据。');
        }
        if (isset($referenceIndex) && !XmuReviewEvidence::different($draft['trials'][$referenceIndex], $draft['solution'])) {
            $issue = self::RETRY_REASONS['reference'];
            if (!in_array('trial.ac', $generate, true) || isset($repair['slots']['trial.ac'])) {
                throw new DomainException($issue);
            }
            if (isset($originalDraft['trials'][$referenceIndex])) {
                $draft['trials'][$referenceIndex] = $originalDraft['trials'][$referenceIndex];
            } else {
                array_splice($draft['trials'], $referenceIndex, 1);
            }
            unset($reasons['trial.ac']);
        }
        foreach ($reply['extraTests'] as $case) {
            if (!self::validExample($case)) {
                throw new DomainException(self::RETRY_REASONS['boundary']);
            }
            $i = $replacement !== null ? $replacement - 1 : count($draft['manual']);
            $reasons['manual.' . $i] = $case['reason'];
            $draft['manual'][$i] = ['input' => $case['input'], 'output' => $case['output'], 'sample' => false];
        }
        $draft = XmuBuildJobs::draft(XmuAssistJobs::encode($draft));
        return compact('text', 'draft', 'reasons', 'questions', 'invalidInputs', 'issue');
    }

    private static function generationPlan(array $draft, int $space, int &$remaining, array &$input, string &$notice): array
    {
        $allowed = $skipped = [];
        $freeTrials = 5 - count($draft['trials']);
        foreach (self::GENERATE as $key => $label) {
            if ($key === 'tests') {
                if (!$remaining) {
                    $skipped[] = $label;
                    continue;
                }
            } elseif (in_array($key, ['validator', 'generator'], true)) {
                if (trim($draft[$key]['code']) !== '') {
                    if ($key === 'generator' && trim($draft['seeds']) === '') {
                        $allowed[] = $key;
                    }
                    continue;
                }
                if ($key === 'generator') {
                    $minimum = self::seedCount($draft['seeds']);
                    if ($minimum > $space || ($minimum === $space && $remaining && trim($draft['seeds']) === '')) {
                        $skipped[] = $label;
                        continue;
                    }
                    $remaining = min($remaining, $space - $minimum);
                }
            } else {
                $slot = self::trialSlot($draft, $key);
                if ($slot === null && in_array(substr($key, 6), array_column($draft['trials'], 'expected'), true)) {
                    continue;
                }
                if ($slot === null || ($slot === count($draft['trials']) && $freeTrials-- <= 0)) {
                    $skipped[] = $label;
                    continue;
                }
                $input['trialLanguages'][$key] = $draft['trials'][$slot]['lang'] ?? $draft['solution']['lang'];
            }
            $allowed[] = $key;
        }
        $notice = $skipped ? '容量不足，未新增' . implode('、', $skipped) . '。' : '';
        return $input['generate'] = $allowed;
    }

    private static function covered(array $reply, array $draft): bool
    {
        $evidence = $reply['boundary'] ?? [];
        $index = $evidence['index'] ?? null;
        $reason = $evidence['reason'] ?? null;
        if (!is_int($index) || $index < 1 || !is_string($reason) || trim($reason) === ''
            || strlen($reason) > 1500 || str_contains($reason, "\0")) {
            return false;
        }
        if (($evidence['source'] ?? '') === 'manual') {
            $case = $draft['manual'][$index - 1] ?? null;
            return $case && !$case['sample'] && trim($case['input']) !== '' && strlen($case['input']) <= 6000;
        }
        if (($evidence['source'] ?? '') === 'generator' && trim($draft['generator']['code']) !== '') {
            $lines = preg_split('/\r\n?|\n/', $draft['seeds']);
            return trim($lines[$index - 1] ?? '') !== '';
        }
        return false;
    }

    /** 仅复用已沿用且输入、答案均逐字节相同的正式点。 */
    private static function reusePoints(array $suggestions, array $existing, callable $progress): array
    {
        $pairs = $seen = [];
        foreach ($suggestions as $index => $case) {
            if (is_string($case['input'] ?? null) && is_string($case['output'] ?? null)) {
                $key = XmuProblemTrial::inputKey($case['input']);
                if (isset($seen[$key])) {
                    // 同批重复先交给验题计划拒绝，不能因恰好命中原点而被一并消去。
                    return $suggestions;
                }
                $seen[$key] = true;
                $pairs[hash('sha256', $case['input'])] = $index;
            }
        }
        foreach ($existing as $point) {
            if ($point['sample'] || !$pairs) {
                continue;
            }
            $progress('');
            $pair = isset($point['load']) ? $point['load']() : $point;
            $key = hash('sha256', $pair['input']);
            $i = $pairs[$key] ?? null;
            if ($i !== null && $suggestions[$i]['input'] === $pair['input'] && $suggestions[$i]['output'] === $pair['output']) {
                unset($suggestions[$i]);
            }
            unset($pairs[$key], $pair);
        }
        return array_values($suggestions);
    }

    /** 判题规则未确认时，原稿也不能交给普通比较器。 */
    private static function pauseComparison(array $current, string $message, array $comparison = [], array $questions = []): array
    {
        if (isset($current['repair']) || !empty($current['draftOnly'])) {
            throw new DomainException(self::RETRY_REASONS[$message === self::PRIVACY_REJECTED ? 'privacy' : 'comparison']);
        }
        return [
            'comparison' => $comparison ?: ['mode' => 'uncertain', 'reason' => $message],
            'trial' => ['passed' => false, 'kind' => 'comparison'], 'passed' => false, 'eligible' => false,
            'pauseReason' => $message, 'questions' => $questions, 'rounds' => 1, 'summary' => '', 'missing' => '',
            'text' => $current['original'] ?? $current['text'], 'draft' => $current['before'] ?? $current['draft'],
            'reasons' => [], 'confirmations' => [], 'bodyHash' => null, 'invalidInputs' => [],
        ] + $current;
    }

    /** 只有本机定位的字段可重写。已经采纳的特判、生成器和对拍程序不在修复范围内。 */
    public static function repairTarget(array $trial, array $before, array $draft, string $missing = ''): array
    {
        $repair = XmuReviewEvidence::diagnostic($trial, $draft);
        if (($trial['kind'] ?? '') === 'duplicate_input') {
            return ($repair['manualIndex'] ?? 0) > count($before['manual']) ? $repair : [];
        }
        if (!$repair) {
            return $missing ? XmuReviewEvidence::diagnostic(['kind' => 'incomplete'], $draft) : [];
        }
        $key = $repair['source'];
        if (trim($before['seeds']) !== '') {
            unset($repair['seedIndex']);
        }
        if (isset($repair['manualIndex'])) {
            if ($repair['manualIndex'] <= count($before['manual']) || $repair['phase'] !== 'draft'
                || !in_array($repair['kind'], ['validator_rejected', 'WA', 'reference_conflict'], true)) {
                unset($repair['manualIndex']);
            }
        }
        if (($repair['caseSource'] ?? '') === 'extraTests' && !isset($repair['manualIndex'])
            && in_array($key, ['solution', 'trial.ac'], true)) {
            return [];
        }
        if (($key === 'checker' && (isset($before['checker']) || !isset($draft['checker'])))
            || ($key === 'generator' && trim($before['generator']['code']) !== '')) {
            return [];
        }
        if (str_starts_with($key, 'trial.') && !isset($repair['manualIndex'])) {
            foreach ($draft['trials'] as $i => $program) {
                if ('trial.' . $program['expected'] === $key && trim($before['trials'][$i]['code'] ?? '') === '') {
                    return $repair;
                }
            }
            if ($repair['kind'] !== 'missed_verdict') {
                return [];
            }
            $repair['source'] = 'tests';
        }
        return $repair;
    }

    private static function repairPlan(array $current, array &$input, array &$generate, int &$remaining): array
    {
        $draft = $current['draft'];
        $before = $current['before'];
        $repair = self::repairTarget($current['repair'], $before, $draft);
        if (!$repair) {
            throw new DomainException('未能确认可修复的失败原因，请重新验题。');
        }
        $input['repair'] = $repair;
        $key = $repair['source'];
        $plan = ['invalidInputs' => $current['invalidInputs'] ?? []];
        $overflow = $repair['kind'] === 'OLE' && $key === 'solution';
        if (($overflow || isset($repair['batchLimitBytes'])) && $repair['phase'] === 'draft'
            && ($repair['caseSource'] ?? '') === 'seeds') {
            $remaining = 0;
            $input['generate'] = [];
            unset($input['trialLanguages']);
            $editable = $overflow ? ['solution'] : [];
            if (trim($before['generator']['code']) === '' && trim($draft['generator']['code']) !== '') {
                $editable[] = 'generator';
            }
            if (isset($repair['seedIndex'])) {
                $editable[] = 'seeds';
                $plan['seedIndex'] = $repair['seedIndex'];
            }
            if (!$editable) {
                throw new DomainException(self::RETRY_REASONS['scope']);
            }
            $input['editable'] = $editable;
            return $plan + ['editable' => $editable, 'outputLimit' => true];
        }
        if (isset($repair['manualIndex'])) {
            $plan['manualIndex'] = $repair['manualIndex'];
            $remaining = 1;
            $input['generate'] = [];
            unset($input['trialLanguages']);
            if ($repair['kind'] === 'duplicate_input') {
                $input['editable'] = [];
                $input['draft']['manual'][$repair['manualIndex'] - 1] = [
                    'input' => '', 'output' => '', 'sample' => false, 'duplicate' => true,
                ];
                return $plan + ['editable' => [], 'duplicate' => true];
            }
            $editable = [];
            if ($key === 'validator') {
                $editable[] = 'validator';
            } elseif ($key === 'trial.ac') {
                foreach ($draft['trials'] as $i => $program) {
                    if ($program['expected'] === 'ac' && trim($before['trials'][$i]['code'] ?? '') === '') {
                        $editable[] = 'trial.ac';
                        $plan['slots']['trial.ac'] = $i;
                        $input['trialLanguages']['trial.ac'] = $program['lang'];
                        break;
                    }
                }
            }
            $input['editable'] = $plan['editable'] = $editable;
            return $plan;
        }
        if ($key !== 'tests' && !str_contains($current['missing'] ?? '', self::GENERATE['tests'])) {
            $remaining = 0;
        }
        if (!$remaining) {
            $generate = array_values(array_diff($generate, ['tests']));
        }
        $input['generate'] = $generate;
        $editable = self::editable($draft, false, [], [], $generate);
        if (trim($draft['solution']['code']) !== '') {
            $editable = array_diff($editable, ['solution']);
        }
        if ($key === 'validator') {
            $editable[] = 'validator';
            if (in_array($repair['caseSource'] ?? '', ['seeds', 'generator'], true)
                && trim($before['generator']['code']) === '') {
                $editable[] = 'generator';
            }
        } elseif (!isset($plan['manualIndex']) && !in_array($key, ['materials', 'tests'], true)) {
            $editable[] = $key;
            if (isset($repair['seedIndex'])) {
                $editable[] = 'seeds';
                $plan['seedIndex'] = $repair['seedIndex'];
            }
            if (str_starts_with($key, 'trial.')) {
                foreach ($draft['trials'] as $i => $program) {
                    if ('trial.' . $program['expected'] === $key && trim($before['trials'][$i]['code'] ?? '') === '') {
                        $plan['slots'][$key] = $i;
                        $input['trialLanguages'][$key] = $program['lang'];
                        break;
                    }
                }
            }
        }
        if (!$editable && !$remaining) {
            throw new DomainException('没有可修改的字段或可追加的测试点。');
        }
        $input['editable'] = $plan['editable'] = array_values(array_unique($editable));
        return $plan;
    }

    public static function needsStatementEdit(array $review): bool
    {
        $lint = $review['lint'] ?? null;
        return !is_array($lint) || !array_is_list($lint) || ($lint && ($review['styleOnly'] ?? false) !== true);
    }

    /** 每次用户确认只发送一次。原稿直接交普通验题，有差异或待确认问题才在临时稿上验证。 */
    public static function repair(array $current, bool $canEdit, callable $ask, callable $inspect,
                                  callable $verify, callable $validateExtra): array
    {
        $draft = $current['draft'];
        $before = $current['before'] ?? $draft;
        $decisions = $current['decisions'] ?? [];
        $draftOnly = $current['draftOnly'] = !$canEdit && $decisions;
        if (!empty($current['legacy']) || !empty($current['recheckFirst'])) {
            $trial = $verify($draft + ['invalidInputs' => $current['invalidInputs'] ?? []], true);
            if ($trial['passed'] && !empty($current['recheckFirst'])) {
                $review = $current['review'] ?? [];
                $mode = $review['comparison'] ?? null;
                if (($review['policy'] ?? null) !== self::POLICY || !array_key_exists('boundary', $review)
                    || $mode !== ($current['comparison']['mode'] ?? null)
                    || !in_array($mode, ['standard', 'existing', 'custom'], true)
                    || ($mode === 'existing') !== (($current['checkerSource'] ?? '') === 'problem' || isset($before['checker']))
                    || ($mode === 'custom') !== (isset($draft['checker']) && !isset($before['checker']))) {
                    throw new DomainException(self::RETRY_REASONS['comparison']);
                }
                return self::assessed($current + ['rechecked' => true, 'questions' => [], 'summary' => '',
                    'notice' => '已在本机复测，本次未调用 AI。'], $before, $trial, $canEdit);
            }
            $repair = $trial['passed'] ? [] : self::repairTarget($trial, $before, $draft);
            if (!$repair && !empty($current['recheckFirst'])) {
                return self::assessed($current + ['questions' => [], 'summary' => '',
                    'notice' => '已在本机复测，本次未调用 AI。'], $before, $trial, $canEdit);
            }
            if (!$repair || (!empty($current['legacy']) && !empty($current['repair']) && $repair !== $current['repair'])) {
                throw new DomainException('无法复现上次可修复的问题，未发送给 AI。');
            }
            $current['repair'] = $repair;
        }
        $priorMode = $current['comparison']['mode'] ?? null;
        $capacity = $current['capacity'] ?? 100;
        $space = max(0, $capacity - self::newPoints($draft));
        $remaining = min(max(0, $current['manualLimit'] - count($draft['manual'])), $space);
        $input = array_intersect_key($current, array_flip(['text', 'draft', 'lint']));
        unset($input['draft']['base'], $input['draft']['checker']);
        $source = $input['checkerSource'] = isset($draft['checker']) ? 'draft' : ($current['checkerSource'] ?? 'standard');
        $mode = $input['checkerMode'] = $source === 'standard' ? 'auto' : 'existing';
        $notice = '';
        $generate = self::generationPlan($draft, $space, $remaining, $input, $notice);
        if ($draftOnly && !isset($current['repair']) && count($draft['manual']) > count($before['manual'])) {
            // 继续上一轮草稿时，已补的边界点仍在本次验题中。
            $generate = $input['generate'] = array_values(array_diff($generate, ['tests']));
            $remaining = 0;
        }
        $input['needAnswer'] = XmuReviewEvidence::source($before, $draft, $current['originalTests'] ?? 0) === 'none';
        $input['allowExtraTests'] = $remaining > 0;
        $input['extraTestLimit'] = $remaining;
        $input['freeSlots'] = $space;
        $input['editable'] = self::editable($draft, $canEdit, [], $decisions, $generate);
        if ($draftOnly && trim($draft['solution']['code']) !== '') {
            $input['editable'] = array_values(array_diff($input['editable'], ['solution']));
        }
        if ($mode !== 'existing' && (!$draftOnly || $priorMode !== 'standard')) {
            $input['editable'][] = 'checker';
        }
        $plan = [];
        if (isset($current['repair'])) {
            $plan = self::repairPlan($current, $input, $generate, $remaining);
            $input['allowExtraTests'] = $remaining > 0;
            $input['extraTestLimit'] = $remaining;
            if ($input['repair']['source'] === 'checker') {
                $mode = $input['checkerMode'] = 'auto';
                $input['checkerSource'] = 'standard';
            }
        }
        try {
            $reply = $ask($input);
        } catch (DomainException $error) {
            if ($error->getCode() !== XmuReviewPrivacy::MATCHED) {
                throw $error;
            }
            return self::pauseComparison($current, self::PRIVACY_REJECTED);
        }
        $summary = is_string($reply['summary'] ?? null) ? trim($reply['summary']) : '';
        $risk = preg_match('/^(疑似原题数据冲突|疑似比较器冲突|时空限制冲突|程序可能无法运行|程序与样例不符)/u', $summary, $match)
            ? $match[1] . '，请核对。' : '';
        if ($reply['readOnly'] ?? false) {
            if ($plan || $draftOnly) {
                throw new DomainException('当前资料仅可只读检查，已保留上次建议。');
            }
            $notice = in_array('text', $reply['omitted'] ?? [], true) ? 'AI 未检查题面正文。' : 'AI 仅检查了部分内容。';
            return ['readOnly' => true] + self::original($before, $notice . '未补全程序或核对判题方式，沿用原规则。' . $risk);
        }
        $decision = $reply['comparison']['mode'] ?? null;
        $reason = $reply['comparison']['reason'] ?? null;
        $custom = $decision === 'custom';
        if (!in_array($decision, ['standard', 'existing', 'custom', 'uncertain', 'unsupported'], true)
            || !is_string($reason) || trim($reason) === '' || strlen($reason) > 1500 || str_contains($reason, "\0")) {
            return self::pauseComparison($current, '未收到有效的判题依据，请重新验题。');
        }
        $comparison = ['mode' => $decision, 'reason' => trim($reason)];
        if ($draftOnly && in_array($priorMode, ['existing', 'standard'], true) && $priorMode !== $decision) {
            throw new DomainException(self::RETRY_REASONS['comparison']);
        }
        if (in_array($decision, ['uncertain', 'unsupported'], true)) {
            // 本机拒收原因不能由模型声称。
            if ($comparison['reason'] === self::PRIVACY_REJECTED) {
                $comparison['reason'] = '请先明确题面的输出要求。';
            }
            $questions = [];
            if (!empty($reply['questions'])) {
                try {
                    $questions = self::propose(['summary' => '', 'changes' => [], 'extraTests' => [],
                        'questions' => $reply['questions']], $current['text'], $draft, $canEdit)['questions'];
                } catch (DomainException) {
                    return self::pauseComparison($current, '请先明确题面的输出要求。', $comparison);
                }
            }
            return self::pauseComparison($current, $questions ? '请先确定输出要求。' : $comparison['reason'], $comparison, $questions);
        }
        if (($mode === 'existing') !== ($decision === 'existing')) {
            return self::pauseComparison($current, '建议与当前判题配置不符，请核对。');
        }
        if ($plan && $custom !== ($input['repair']['source'] === 'checker')) {
            throw new DomainException(self::RETRY_REASONS['comparison']);
        }
        if ($plan && !$custom && isset($draft['checker']) && !isset($before['checker'])) {
            $comparison = $current['comparison'];
        }
        if (!$custom && (($reply['checkerTests'] ?? null) !== [] || (is_array($reply['changes'] ?? null)
            && in_array('checker', array_column($reply['changes'], 'path'), true)))) {
            return self::pauseComparison($current, '判题依据与建议不符，请重新验题。');
        }
        if ($risk && ($custom || $match[1] === '疑似比较器冲突')) {
            return self::pauseComparison($current, $risk);
        }
        $warning = '';
        try {
            if (($plan || $draftOnly) && is_array($reply['changes'] ?? null)) {
                foreach ($reply['changes'] as $change) {
                    if (isset($change['path']) && !in_array($change['path'], $input['editable'], true)) {
                        throw new DomainException(self::RETRY_REASONS['scope']);
                    }
                }
                if (is_array($reply['extraTests'] ?? null) && count($reply['extraTests']) > $remaining) {
                    throw new DomainException(self::RETRY_REASONS['scope']);
                }
            }
            $issue = '';
            if (!$plan || $input['repair']['source'] === 'materials') {
                $issue = self::prepareMaterials($reply, $input);
            }
            $proposal = self::propose($reply, $current['text'], $draft, $canEdit, [], $decisions, $generate, $custom, $plan);
            $issue = $issue ?: $proposal['issue'];
            if ($draftOnly && $proposal['questions']) {
                throw new DomainException('未按本次选择完成检查。');
            }
            if (!empty($plan['duplicate'])) {
                $index = $plan['manualIndex'] - 1;
                if ($proposal['questions'] || !empty($reply['invalidInputs']) || count($reply['extraTests']) !== 1) {
                    throw new DomainException('重复输入只能原位替换为另一组边界数据。');
                }
                $key = XmuProblemTrial::inputKey($proposal['draft']['manual'][$index]['input']);
                foreach ($draft['manual'] as $case) {
                    if ($key === XmuProblemTrial::inputKey($case['input'])) {
                        throw new DomainException('替换后的输入仍然重复。');
                    }
                }
            }
            if ($plan && $proposal['draft'] === $draft && !$proposal['questions']) {
                if ($issue) {
                    throw new DomainException($issue);
                }
                throw new DomainException(self::RETRY_REASONS[$input['repair']['source'] === 'materials' ? 'missing' : 'unchanged']);
            }
            if ($plan && (($proposal['questions'] && !$canEdit && $input['repair']['source'] !== 'materials')
                || (!empty($plan['outputLimit']) && count($proposal['reasons']) !== 1)
                || (isset($plan['seedIndex'], $proposal['reasons']['seeds'], $proposal['reasons']['generator']))
                || (isset($proposal['reasons']['generator'], $proposal['reasons']['validator'])
                    && $input['repair']['kind'] === 'validator_rejected'))) {
                throw new DomainException(self::RETRY_REASONS['scope']);
            }
            if ($risk) {
                throw new DomainException($risk);
            }
            if (array_diff(array_column($reply['changes'], 'path'), $input['editable'])) {
                throw new DomainException(self::RETRY_REASONS['scope']);
            }
            if (count($reply['extraTests']) > $remaining || self::newPoints($proposal['draft']) > $capacity) {
                throw new DomainException(self::RETRY_REASONS['capacity']);
            }
            if ($proposal['text'] !== $current['text']) {
                $proposal += $inspect($proposal['text']) + ['styleOnly' => false];
            }
            if ($reply['extraTests']) {
                try {
                    $validateExtra($proposal['draft']);
                } catch (XmuTrialException $e) {
                    $failure = XmuReviewEvidence::failure($e, count($before['manual']));
                    if (($plan && (empty($plan['duplicate']) || $plan['manualIndex'] === ($failure['manualIndex'] ?? null)))
                        || $proposal['questions'] || $failure['kind'] !== 'duplicate_input'
                        || !self::repairTarget($failure, $before, $proposal['draft'])) {
                        throw $e;
                    }
                    $duplicate = $failure;
                }
            }
        } catch (DomainException $error) {
            if ($plan || $draftOnly) {
                if (in_array($error->getMessage(), self::RETRY_REASONS, true)) {
                    throw $error;
                }
                throw new DomainException(self::RETRY_REASONS[$risk ? 'conflict' : ($error instanceof XmuTrialException ? 'data' : 'format')]);
            }
            if ($custom) {
                $message = $error instanceof XmuTrialException && ($error->target['source'] ?? '') === 'checker'
                    ? $error->getMessage() : '未生成完整可用的特判方案，请核对后重新验题。';
                return self::pauseComparison($current, $message, $comparison);
            }
            $warning = $risk ?: (in_array($error->getMessage(), self::RETRY_REASONS, true)
                ? $error->getMessage() : self::RETRY_REASONS['format']);
            $proposal = ['draft' => $draft, 'text' => $current['text'], 'reasons' => [], 'questions' => [], 'invalidInputs' => []];
        }

        $questions = $proposal['questions'];
        if ($questions && $custom) {
            return self::pauseComparison($current, '请先确定题意，再生成特判。', $comparison, $questions);
        }
        $proposal['reasons'] += $current['reasons'];
        $boundary = null;
        $originalCount = count($before['manual']);
        $manualCount = count($proposal['draft']['manual']);
        if ($manualCount > $originalCount) {
            $boundary = ['source' => 'manual', 'indices' => range($originalCount + 1, $manualCount)];
        } elseif (!empty($reply['reused'])) {
            $boundary = ['source' => 'keep'];
        } elseif (!$input['needAnswer'] && self::covered($reply, $draft)) {
            $boundary = ['source' => $reply['boundary']['source'] === 'manual' ? 'manual' : 'seeds',
                'indices' => [$reply['boundary']['index']]];
        }
        $review = $warning ? null : ['policy' => self::POLICY, 'comparison' => $comparison['mode'], 'boundary' => $boundary];
        $absent = array_diff($generate, array_keys($proposal['reasons']), $boundary ? ['tests'] : [],
            isset($proposal['reasons']['seeds']) ? ['generator'] : []);
        $labels = array_map(static fn($key) => self::GENERATE[$key], $absent);
        if (trim($proposal['draft']['solution']['code']) === '') {
            array_unshift($labels, '标程');
        }
        $missing = $labels ? '未完成' . implode('、', $labels) . '。' : '';
        if (!empty($plan['outputLimit'])) {
            $missing = $current['missing'] ?? '';
        }
        if ($draftOnly && $missing && $proposal['draft'] === $draft) {
            throw new DomainException(self::RETRY_REASONS['missing']);
        }
        if (!$plan && !$missing && !$questions && $proposal['draft'] === $before
            && $proposal['text'] === ($current['original'] ?? $current['text'])) {
            return compact('review') + self::original($before, $warning . $notice);
        }
        $proposal['invalidInputs'] = $proposal['invalidInputs'] ?: ($current['invalidInputs'] ?? []);
        $trial = $duplicate ?? (trim($proposal['draft']['solution']['code']) === ''
            ? ['passed' => false, 'error' => '缺少标程', 'target' => ['source' => 'solution']]
            : $verify($proposal['draft'] + ($proposal['invalidInputs'] ? ['invalidInputs' => $proposal['invalidInputs']] : [])));
        $summary = $warning ?: ($missing ? $issue : $summary);
        return self::assessed(compact('summary', 'missing', 'comparison', 'notice', 'review') + $proposal + $current,
            $before, $trial, $canEdit);
    }

    private static function assessed(array $proposal, array $before, array $trial, bool $canEdit): array
    {
        $pauseReason = $proposal['questions'] ? '需要先确定题意。' : XmuReviewEvidence::pause($trial,
            max(0, ($proposal['capacity'] ?? 100) - self::newPoints($proposal['draft'])));
        $pauseReason = $pauseReason ?: $proposal['missing'];
        if ($canEdit && $trial['passed'] && !$pauseReason && self::needsStatementEdit($proposal)) {
            $issue = $proposal['lint'][0] ?? '题面检查未通过';
            $pauseReason = $issue . '。请在「编辑题面」中修正后重新验题。';
        }
        $eligible = $trial['passed'] && !$pauseReason;
        $evidence = $trial['evidence'] ?? 'none';
        $confirmations = self::draftChecks($before, $proposal['draft'], $evidence);
        if (!empty($proposal['draftOnly'])) {
            array_unshift($confirmations, 'meaning');
        }
        $passed = $eligible && XmuAssistJobs::independentlyVerified($evidence, $confirmations);
        return compact('trial', 'passed', 'eligible', 'pauseReason', 'confirmations')
            + ['rounds' => ($proposal['rounds'] ?? 0) + 1] + $proposal;
    }

    private static function original(array $draft, string $message = ''): array
    {
        if (trim($draft['solution']['code']) === '') {
            throw new DomainException($message . '没有可运行的标程，请补充后重新验题。');
        }
        return ['runOriginal' => true, 'message' => $message];
    }

    private static function draftChecks(array $before, array $draft, string $evidence): array
    {
        $checks = [];
        if (count($draft['manual']) > count($before['manual'])) {
            $checks[] = 'answers';
        }
        if ($draft['validator'] !== $before['validator']) {
            $checks[] = 'validator';
        }
        if ($draft['generator'] !== $before['generator'] || $draft['seeds'] !== $before['seeds']) {
            $checks[] = 'generator';
        }
        if ($draft['trials'] !== $before['trials']) {
            $checks[] = 'trials';
        }
        if (($draft['checker'] ?? null) !== ($before['checker'] ?? null)) {
            $checks[] = 'checker';
        }
        if ($evidence === 'reference') {
            $checks[] = 'reference';
        }
        return $checks;
    }

    private static function newPoints(array $draft): int
    {
        $generated = trim($draft['generator']['code']) === '' ? 0 : self::seedCount($draft['seeds']);
        return count($draft['manual']) + $generated;
    }

    public static function checkerExamples(array $tests): string
    {
        return implode("\n\n", array_map(static fn($test) =>
            "{$test['reason']}\n输入\n{$test['input']}\n参考答案\n{$test['answer']}\n另一份合法输出\n{$test['alternative']}\n错误输出\n{$test['wrong']}",
            $tests));
    }

    private static function changes(array $original, array $text, array $before, array $draft, array $reasons, array $invalidInputs,
                                    ?array $previous = null): array
    {
        $changes = [];
        $reasons['validator.invalid'] = '仅用于检查校验器能否拒绝非法输入。';
        $reasons['checker.tests'] = '仅用于验证判题器，不计入正式点。';
        $last = $previous === null ? null : array_column($previous, 'after', 'path');
        $record = static function (string $path, string $label, string $old, string $new) use (&$changes, $reasons, $last): void {
            if ($old !== $new) {
                $entry = ['path' => $path, 'label' => $label, 'before' => $old, 'after' => $new,
                    'reason' => $reasons[$path], 'prose' => isset(self::SECTIONS[$path])];
                if ($last !== null && ($last[$path] ?? $old) !== $new) {
                    $entry['repaired'] = true;
                    if ($old === '' && ($last[$path] ?? '') !== '') {
                        $entry['previous'] = $last[$path];
                    }
                }
                $changes[] = $entry;
            }
        };
        foreach (self::SECTIONS as $key => $label) {
            $record($key, $label, $original[$key], $text[$key]);
        }
        foreach (self::PROGRAMS as $key => $label) {
            $record($key, $label, $before[$key]['code'], $draft[$key]['code']);
        }
        if (isset($draft['checker']) && !isset($before['checker'])) {
            $record('checker', '草稿特判（C++17）', '', $draft['checker']['code']);
            $record('checker.tests', '特判自测', '', self::checkerExamples($draft['checker']['tests']));
        }
        if ($invalidInputs) {
            $record('validator.invalid', '非法输入', '', implode("\n", array_map(
                static fn($case) => $case['reason'] . "\n" . $case['input'], $invalidInputs
            )));
        }
        $record('seeds', '生成参数', $before['seeds'], $draft['seeds']);
        foreach ($draft['trials'] as $i => $program) {
            $key = 'trial.' . $program['expected'];
            if (isset(self::GENERATE[$key])) {
                $label = self::GENERATE[$key] . '（预期 ' . strtoupper($program['expected']) . '）';
                $record($key, $label, $before['trials'][$i]['code'] ?? '', $program['code']);
            }
        }
        foreach ($draft['manual'] as $index => $case) {
            if (!isset($before['manual'][$index])) {
                $record("manual.$index", '新增手填数据 ' . ($index + 1), '', "输入\n{$case['input']}\n预期输出\n{$case['output']}");
            }
        }
        return $changes;
    }

    /** 早期规则 4 未保留失败候选。仅从服务器保存的改动恢复可逆字段，再逐项核对完整差异。 */
    public static function legacyCandidate(array $review, array $before): array
    {
        $error = '旧建议无法完整恢复，请保留原稿并重新验题。';
        $rounds = $review['rounds'] ?? 1;
        if (($review['policy'] ?? null) !== self::POLICY || ($review['statement'] ?? null) !== false
            || (!self::draftQuestions($review) && (($review['trialPassed'] ?? null) !== false || ($review['questions'] ?? null) !== []))
            || !is_int($rounds) || $rounds < 1 || empty($review['changes']) || !is_array($review['changes'])
            || !array_is_list($review['changes'])
            || !in_array($review['comparison']['mode'] ?? '', ['standard', 'existing'], true)) {
            throw new DomainException($error);
        }
        $previous = null;
        if ($rounds > 1) {
            $previous = $review['changes'];
            $repaired = false;
            foreach ($previous as $i => $change) {
                if (!is_array($change) || !array_key_exists('repaired', $change)) {
                    continue;
                }
                if ($change['repaired'] !== true || ($change['before'] ?? null) !== ''
                    || !is_string($change['previous'] ?? null) || $change['previous'] === ($change['after'] ?? null)) {
                    throw new DomainException($error);
                }
                $previous[$i]['after'] = $change['previous'];
                unset($previous[$i]['repaired'], $previous[$i]['previous']);
                $repaired = true;
            }
            if (!$repaired) {
                throw new DomainException($error);
            }
            // 先核对上轮各字段可逆，再用上轮值重建并逐项核对本轮的比较标记。
            self::legacyCandidate(['rounds' => 1, 'changes' => $previous] + $review, $before);
        }
        $changes = $extraTests = $invalidInputs = [];
        foreach ($review['changes'] as $change) {
            if (!is_string($change['path'] ?? null) || !is_string($change['after'] ?? null)
                || !is_string($change['reason'] ?? null)) {
                throw new DomainException($error);
            }
            $path = $change['path'];
            $value = $change['after'];
            $reason = $change['reason'];
            if ($path === 'validator.invalid') {
                if (!str_ends_with($value, "\n")) {
                    throw new DomainException($error);
                }
                foreach (explode("\n\n", substr($value, 0, -1)) as $pair) {
                    $fields = explode("\n", $pair, 2);
                    if (count($fields) !== 2) {
                        throw new DomainException($error);
                    }
                    $invalidInputs[] = ['reason' => $fields[0], 'input' => $fields[1] . "\n"];
                }
            } elseif (str_starts_with($path, 'manual.')) {
                $fields = explode("\n预期输出\n", $value);
                if (count($fields) !== 2 || !str_starts_with($fields[0], "输入\n")) {
                    throw new DomainException($error);
                }
                $extraTests[] = ['input' => substr($fields[0], strlen("输入\n")), 'output' => $fields[1], 'reason' => $reason];
            } else {
                $changes[] = compact('path', 'value', 'reason');
            }
        }
        $text = array_fill_keys(array_keys(self::SECTIONS), '');
        $proposal = self::propose(compact('changes', 'extraTests', 'invalidInputs') + ['summary' => '', 'questions' => []],
            $text, $before, false);
        $restored = self::changes($text, $text, $before, $proposal['draft'], $proposal['reasons'], $proposal['invalidInputs'], $previous);
        if ($restored !== $review['changes']) {
            throw new DomainException($error);
        }
        return array_intersect_key($proposal, array_flip(['draft', 'reasons', 'invalidInputs']));
    }

    public function run(array $task, callable $progress): array
    {
        $pid = (int)$task['probid'];
        $uid = (int)$task['userid'];
        $snapshot = $this->files->snapshot($pid, $task['fingerprint']);
        $problem = $this->em->find(Problem::class, $pid);
        if (!$problem) {
            throw new DomainException('题目已不存在。');
        }
        $fields = $this->editor->fields($problem);
        $linked = XmuProblemArchive::linkedSamples($problem);
        $admin = $this->access->trialMode($pid, $uid) === 'admin';
        $statementFields = XmuReviewStatement::editable($problem, $fields, $this->access->permissions($pid, $uid, $admin)[2]);
        $canEdit = $statementFields !== null;
        $original = $text = array_intersect_key($statementFields ?? $fields, self::SECTIONS);
        $before = $draft = XmuBuildJobs::draft($task['draft']);
        $lint = $this->lint->lintProblem($problem, $styleOnly);
        $bodyHash = null;
        $reasons = [];
        $revision = json_decode($task['review'] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
        $resume = $revision['resume'] ?? null;
        if ($revision !== null && (($revision['policy'] ?? null) !== self::POLICY
            || (isset($revision['base']) && ($revision['base']['policy'] ?? null) !== self::POLICY)
            || ($resume && !XmuAssistJobs::canResume($resume)))) {
            throw new DomainException('检查规则已更新，请重新检查。');
        }
        if (!empty($revision['guidance']['draftOnly'])) {
            $canEdit = false;
        }
        $base = $resume['candidate'] ?? $revision['base'] ?? null;
        if ($base) {
            $draft = XmuBuildJobs::draft(XmuAssistJobs::encode($base['draft']));
            $reasons = $base['reasons'];
            if (($base['statement'] ?? $original) !== $original) {
                if (!$canEdit) {
                    throw new DomainException('题面已不可修改，请重新检查。');
                }
                $text = $base['statement'];
                $body = XmuReviewStatement::render($problem, $statementFields, $text);
                $lint = $this->lint->lint('html', $body, $styleOnly);
                $bodyHash = hash('sha256', $body);
            }
        }
        if (isset($draft['checker']) && $snapshot['checker'] !== null) {
            throw new DomainException('题目已有比较规则，请先移除草稿特判再验题。');
        }
        $decisions = $revision['guidance']['decisions'] ?? [];
        $secretCount = count($snapshot['cases']) - $snapshot['samples'];
        $private = $secretCount
            ? $this->files->existing(['reportOnly' => true] + $snapshot, $pid, ['keep' => 'all'], $linked) : [];
        $context = [
            'title' => $fields['title'], 'timeMs' => $fields['time_limit'], 'memoryMiB' => $fields['memory_limit'],
            'outputKiB' => $snapshot['problem']['outputlimit'], 'type' => $problem->getProblemstatementType(),
            'linkedSamples' => $linked,
            'sampleNotes' => $statementFields['example'] ?? '',
            'caseCount' => count($snapshot['cases']), 'secretCount' => $secretCount,
            'samples' => $this->samples($pid, $snapshot['samples']),
        ];
        if (isset($revision['guidance'])) {
            $context['revision'] = $revision['guidance'];
        }
        $validateInputs = function (array $next) use ($pid, $snapshot, $linked): void {
            XmuProblemTrial::validatePlan($next, $this->files->existing($snapshot, $pid, $next, $linked));
        };
        $existing = $this->files->existing($snapshot, $pid, $before, $linked);
        $capacity = max(0, 100 - count($existing));
        $manualLimit = min(100, count($before['manual']) + self::MAX_EXTRA_TESTS);
        $privacy = new XmuReviewPrivacy($private);
        $state = compact('text', 'original', 'draft', 'before', 'lint', 'styleOnly', 'reasons', 'bodyHash', 'manualLimit', 'capacity', 'decisions');
        $state['originalTests'] = $secretCount;
        $state['checkerSource'] = $snapshot['checker'] === null ? 'standard' : 'problem';
        $state['invalidInputs'] = $base['invalidInputs'] ?? [];
        if ($resume) {
            if (XmuAssistJobs::canRepair($resume)) {
                $state['legacy'] = !empty($resume['legacy']);
                $state['repair'] = $resume['repair'] ?? [];
                if (XmuAssistJobs::recheckFirst($resume)) {
                    $state['recheckFirst'] = true;
                    $state['review'] = $base['review'] ?? null;
                }
            }
            $state['rounds'] = $resume['rounds'];
            $state['missing'] = $resume['missing'] ?? '';
            $state['comparison'] = $resume['comparison'] ?? null;
        }
        $result = self::repair($state, $canEdit,
            function (array $input) use ($uid, $context, $progress, $privacy, $existing): array {
                $progress('正在检查题目', true);
                $request = $context + $input;
                if ($input['lint']) {
                    $request['lintLocations'] = $this->lint->locations($input['text'], $input['lint']);
                }
                $request = XmuAssistModel::preview($request);
                if (!empty($context['revision']['draftOnly']) && !empty($request['readOnly'])) {
                    throw new DomainException('无法完整核对所选题意，未发送给 AI。');
                }
                if (isset($input['repair']) && (!empty($request['readOnly'])
                    || (isset($input['repair']['manualIndex'])
                        && !empty($request['draft']['manual'][$input['repair']['manualIndex'] - 1]['truncated'])))) {
                    throw new DomainException('题面或待修复数据无法完整送审，未发送给 AI。');
                }
                $backend = $this->config ? $this->config->resolveForWorker($uid) : ['type' => 'codex'];
                $reply = $this->model->review($request, $progress, $backend);
                if ($request['readOnly'] ?? false) {
                    return ['readOnly' => true, 'omitted' => $request['omitted'], 'summary' => $reply['summary'] ?? ''];
                }
                $progress('正在核对修改范围', true);
                unset($reply['readOnly'], $reply['reused']);
                $reply = $privacy->checkedReply($reply, $request, $progress);
                if (($reply['boundary']['source'] ?? '') === 'manual' && is_int($reply['boundary']['index'] ?? null)
                    && !empty($request['draft']['manual'][$reply['boundary']['index'] - 1]['truncated'])) {
                    unset($reply['boundary']);
                }
                $extra = $reply['extraTests'] ?? [];
                if (!isset($input['repair']['manualIndex']) && is_array($extra) && $extra
                    && array_is_list($extra) && count($extra) <= $input['extraTestLimit']) {
                    $reply['extraTests'] = self::reusePoints($extra, $existing, $progress);
                    $reply['reused'] = count($reply['extraTests']) < count($extra);
                }
                return $reply;
            },
            function (array $next) use ($problem, $statementFields): array {
                $body = XmuReviewStatement::render($problem, $statementFields, $next);
                $lint = $this->lint->lint('html', $body, $styleOnly);
                return compact('lint', 'styleOnly') + ['bodyHash' => hash('sha256', $body)];
            },
            function (array $next, bool $legacy = false) use ($pid, $snapshot, $linked, $before, $progress): array {
                $progress($legacy ? '正在复现上次验题问题' : '正在验题', true);
                return $this->verify($pid, $snapshot, $next, $before, $linked, $progress);
            }, $validateInputs);
        if ($result['runOriginal'] ?? false) {
            return $result;
        }
        ['text' => $text, 'draft' => $draft, 'trial' => $trial, 'lint' => $lint, 'styleOnly' => $styleOnly, 'reasons' => $reasons, 'comparison' => $comparison,
            'passed' => $passed, 'rounds' => $rounds, 'summary' => $summary, 'questions' => $questions,
            'pauseReason' => $pauseReason, 'invalidInputs' => $invalidInputs] = $result;
        $statement = $original !== $text;
        $trialPassed = $trial['passed'];
        $evidence = $trial['evidence'] ?? 'none';
        $policy = self::POLICY;
        $confirmations = $result['confirmations'];
        foreach ($text as $key => $value) {
            if ($value !== $original[$key] && !XmuReviewStatement::formattingOnly($original[$key], $value)) {
                $confirmations[] = 'statement';
                break;
            }
        }
        $checks = [$lint ? '题面检查有 ' . count($lint) . ' 项提醒' : '题面检查通过'];
        if ($trial['passed']) {
            $checks[] = "复测通过，{$trial['samples']} 组样例、{$trial['tests']} 个正式点"
                . ($trial['trials'] ? "、{$trial['trials']} 份对拍程序" : '');
            if ($invalidInputs) {
                $checks[] = '输入校验器已拒绝空输入及 ' . count($invalidInputs) . ' 组非法输入。';
            }
            if (isset($trial['checkerTests'])) {
                $checks[] = "草稿特判通过 {$trial['checkerTests']} 组自测。";
            }
            if (isset($trial['bounds'])) {
                ['variables' => $total, 'min' => $min, 'max' => $max] = $trial['bounds'];
                $checks[] = "校验器报告正式点命中下界 {$min}/{$total}，上界 {$max}/{$total}。";
            }
            if (isset($trial['original'])) {
                $checks[] = "另行核对原题全部 {$trial['original']} 个测试点。";
            }
        } elseif (($trial['kind'] ?? '') === 'comparison') {
            $checks = [];
        } else {
            $checks[] = (($trial['phase'] ?? '') === 'original' ? '原题数据未通过，' : '复测未通过，') . $trial['error'];
        }
        if (!empty($result['notice'])) {
            $checks[] = $result['notice'];
        }
        $missing = $result['missing'];
        if ($missing && $missing !== $pauseReason) {
            $checks[] = $missing;
        }
        $changes = self::changes($original, $text, $before, $draft, $reasons, $invalidInputs,
            isset($state['repair']) ? $resume['changes'] ?? null : null);
        if (!empty($result['rechecked'])) {
            $prior = array_map(static fn(array $change) => array_diff_key($change, ['repaired' => true, 'previous' => true]),
                $resume['changes']);
            if (!$changes || $changes !== $prior || array_diff($resume['confirmations'], $confirmations)) {
                throw new DomainException(self::RETRY_REASONS['format']);
            }
        }
        if (!$statement && $lint && !$styleOnly && $passed) {
            $checks[] = '程序复测通过，原题面仍需处理。';
        }
        $bodyHash = $result['bodyHash'];
        $eligible = $result['eligible'];
        $review = $result['review'] ?? null;
        $result = compact('policy', 'passed', 'trialPassed', 'statement', 'rounds', 'summary', 'questions', 'canEdit',
            'lint', 'styleOnly', 'checks', 'changes', 'pauseReason', 'evidence', 'confirmations', 'comparison', 'missing');
        if (isset($trial['checkerTests'])) {
            $result['checkerTests'] = $trial['checkerTests'];
        }
        if (!$questions && (!$trialPassed || $missing)) {
            $result['repair'] = self::repairTarget($trial, $before, $draft, $missing);
            if (($result['repair']['source'] ?? '') === 'tests'
                && !isset($result['repair']['manualIndex'])
                && (count($draft['manual']) >= $manualLimit || self::newPoints($draft) >= $capacity)) {
                $result['repair'] = [];
            }
        }
        if (!empty($result['repair']) || ($changes && ($eligible || $questions))) {
            $result['candidate'] = ['statement' => $text, 'draft' => $draft, 'reasons' => $reasons, 'invalidInputs' => $invalidInputs,
                'bodyHash' => $statement ? $bodyHash : null, 'review' => $review];
            if (!$canEdit && $decisions) {
                $result['candidate']['decisions'] = $decisions;
            }
        }
        return $result;
    }
}
