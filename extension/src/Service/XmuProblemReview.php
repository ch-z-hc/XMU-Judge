<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\Problem;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;

/** 只向模型提供当前题的出题资料。判断是否通过以本机题面检查和原比较器复测为准。 */
final class XmuProblemReview
{
    public const POLICY = 3;
    public const MAX_ROUNDS = 8;
    private const MAX_EXTRA_TESTS = 10;
    public const SECTIONS = ['description' => '题目描述', 'input_format' => '输入格式',
        'output_format' => '输出格式', 'limit_and_hint' => '数据范围与提示'];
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
                $generated = array_column($report['rows'], 'inputHash', 'label');
                $nearLimit = XmuReviewEvidence::nearTimeLimit($report, (float)$snapshot['problem']['timelimit']);
                if ($generated || $nearLimit) {
                    $progress($nearLimit ? '正在复核临界耗时' : '正在复核生成数据', true);
                    $repeat = $run($plan);
                    $regenerated = array_column($repeat['rows'], 'inputHash', 'label');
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

    private static function editable(array $before, bool $canEdit, array $trial, array $decisions): array
    {
        $keys = [];
        $missed = ($trial['kind'] ?? '') === 'missed_verdict';
        if (!$missed) {
            $keys[] = 'solution';
        }
        if ($canEdit) {
            $keys = array_merge($keys, $missed ? array_unique(array_column($decisions, 'path')) : array_keys(self::SECTIONS));
        }
        foreach (['validator', 'generator'] as $role) {
            if ($missed && $role === 'validator') {
                continue;
            }
            if (trim($before[$role]['code']) === ''
                || (($trial['kind'] ?? '') === 'CE' && ($trial['target']['source'] ?? '') === $role)) {
                $keys[] = $role;
            }
        }
        // 已有无参构造必须保留。新增第一行参数会让它消失。
        if (trim($before['seeds']) !== '' || trim($before['generator']['code']) === '') {
            $keys[] = 'seeds';
        }
        return $keys;
    }

    /** 只接受列出的文字字段和额外的手填点。语言、预期判定、沿用范围和已有输入输出不能被模型修改。 */
    public static function propose(array $reply, array $text, array $draft, bool $canEdit,
                                   array $trial = [], array $decisions = [], ?array $before = null): array
    {
        $editable = self::editable($before ?? $draft, $canEdit, $trial, $decisions);
        $validText = static fn($s, int $max) => is_string($s) && strlen($s) <= $max && !str_contains($s, "\0");
        if (!$validText($reply['summary'] ?? null, 3000) || !is_array($reply['questions'] ?? null)
            || !is_array($reply['changes'] ?? null) || !is_array($reply['extraTests'] ?? null)
            || !array_is_list($reply['questions']) || count($reply['questions']) > 4
            || !array_is_list($reply['changes']) || !array_is_list($reply['extraTests'])
            || count($reply['changes']) > 16 || count($reply['extraTests']) > self::MAX_EXTRA_TESTS) {
            throw new DomainException('建议格式无效或修改过多。');
        }
        $questions = [];
        foreach ($reply['questions'] as $item) {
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
        $originalText = $text;
        $wordings = [];
        foreach ($decisions as $decision) {
            $wordings[$decision['path']][] = $decision['answer']['wording'];
        }
        $reasons = [];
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
            } elseif ($path === 'seeds') {
                $base = rtrim($draft['seeds'], "\r\n");
                if ($value !== $draft['seeds'] && $base !== '' && !str_starts_with($value, $base . "\n")
                    && !str_starts_with($value, $base . "\r\n")) {
                    throw new DomainException('生成参数仅可在原有行之后追加。');
                }
                $draft['seeds'] = $value;
            } else {
                $draft[$path]['code'] = $value;
                if ($path === 'validator' && XmuReviewEvidence::emptyValidator($draft[$path])) {
                    throw new DomainException('校验器没有检查输入。请保留题目的输入约束。');
                }
            }
            $reasons[$path] = $change['reason'];
        }
        foreach ($wordings as $path => $sentences) {
            if (!XmuReviewStatement::revisionOnly($originalText[$path], $text[$path], $sentences)) {
                throw new DomainException('请在所选分栏的句子之间完整补入选定改句，保留其他定义和约束。');
            }
        }
        if (isset($reasons['validator']) && ($reply['extraTests'] || isset($reasons['seeds']) || isset($reasons['generator']))) {
            throw new DomainException('修改校验器与改动生成器、追加参数或补点须分轮复测。');
        }
        if (isset($reasons['seeds']) && trim($draft['generator']['code']) === '') {
            throw new DomainException('不可单独追加缺少生成器的参数。');
        }
        foreach ($reply['extraTests'] as $case) {
            foreach (['input', 'output', 'reason'] as $part) {
                if (!$validText($case[$part] ?? null, 8192) || trim($case[$part]) === '') {
                    throw new DomainException('新增测试点需要小规模输入、独立答案及说明。');
                }
            }
            $reasons['manual.' . count($draft['manual'])] = $case['reason'];
            $draft['manual'][] = ['input' => $case['input'], 'output' => $case['output'], 'sample' => false];
        }
        $draft = XmuBuildJobs::draft(XmuAssistJobs::encode($draft));
        return compact('text', 'draft', 'reasons', 'questions');
    }

    /**
     * @param array{text:array,draft:array,trial:array,lint:array,bodyHash:?string,reasons:array,manualLimit:int} $current
     * @param callable(array, int): array $ask
     * @param callable(array): array{lint:array,bodyHash:string} $inspect
     * @param callable(array, int): array $verify
     * @param callable(array): void $validateExtra
     */
    public static function repair(array $current, bool $canEdit, callable $ask, callable $inspect,
                                  callable $verify, callable $validateExtra): array
    {
        $before = $current['before'] ?? $current['draft'];
        $questions = [];
        $summary = $pauseReason = $retry = '';
        $idle = 0;
        $attempts = [];
        $seen = [];
        $version = static fn(array $state) => hash('sha256', XmuAssistJobs::encode([$state['text'], $state['draft']]));
        $passes = static fn(array $state) => $state['trial']['passed'] && (!$canEdit || !$state['lint']);
        if (!$passes($current)) {
            $seen[$version($current)] = true;
        }
        $passed = false;
        $rechecked = false;
        $rounds = 0;
        while ($rounds < self::MAX_ROUNDS) {
            $draft = $current['draft'];
            $remaining = max(0, $current['manualLimit'] - count($draft['manual']));
            $capacity = $current['capacity'] ?? 100;
            $space = max(0, $capacity - self::newPoints($draft));
            $remaining = min($remaining, $space);
            $trial = $current['trial'];
            $editable = self::editable($before, $canEdit, $trial, $current['decisions'] ?? []);
            $hasGenerator = trim($draft['generator']['code']) !== '';
            $seedRoom = $space || ($hasGenerator && trim($draft['seeds']) === '');
            $canGenerate = $seedRoom && $hasGenerator && in_array('seeds', $editable, true);
            $pauseReason = XmuReviewEvidence::pause($trial, $remaining, $canGenerate);
            $kind = $trial['kind'] ?? '';
            if ($kind === 'validator_rejected') {
                $source = $trial['caseSource'] ?? $trial['target']['source'] ?? '';
                $roles = in_array($source, ['seeds', 'generator'], true) ? ['generator', 'validator'] : ['validator'];
                $editable = [];
                foreach ($roles as $role) {
                    if (trim($before[$role]['code']) === '' && trim($draft[$role]['code']) !== '') {
                        $editable[] = $role;
                    }
                }
                if ($editable) {
                    $pauseReason = '';
                    $remaining = 0;
                }
            }
            // 自拟反例只允许重新推导一次。锁住该点和所有验题工具，有独立依据时不据此倒改标程。
            if (!$rechecked && $kind === 'WA' && ($trial['example']['caseSource'] ?? '') === 'extraTests'
                && XmuReviewEvidence::source($before, $draft, $current['originalTests'] ?? 0) === 'self_consistent_only') {
                $rechecked = true;
                $pauseReason = '';
                $editable = ['solution'];
                $remaining = 0;
                $retry = '请按题面定义独立核算该反例。只有确认标程有误时才修正标程，否则保持原稿并说明分歧。';
            }
            if ($pauseReason !== '') {
                break;
            }
            ++$rounds;
            $summary = '';
            $input = array_intersect_key($current, array_flip(['text', 'draft', 'lint', 'trial']));
            unset($input['draft']['base']);
            $input['allowExtraTests'] = $remaining > 0;
            $input['editable'] = $seedRoom ? $editable : array_values(array_diff($editable, ['seeds']));
            $input['extraTestLimit'] = $remaining;
            $input['freeSlots'] = $space;
            if ($retry !== '') {
                $input['retry'] = $retry;
            }
            try {
                $reply = $ask($input, $rounds);
            } catch (DomainException $error) {
                if ($error->getCode() !== XmuReviewPrivacy::MATCHED) {
                    throw $error;
                }
                if (++$idle >= 2 || $rounds === self::MAX_ROUNDS) {
                    $pauseReason = '建议未通过隐藏数据检查，请核对后重试。';
                    break;
                }
                $retry = '本轮建议未采用。请仅使用公开题面、样例和当前草稿中的信息重新修正。';
                continue;
            }
            if (is_string($reply['summary'] ?? null)
                && preg_match('/^(?:疑似原题数据冲突|疑似比较器冲突|时空限制冲突)/u', $reply['summary'])) {
                $pauseReason = mb_substr($reply['summary'], 0, 500);
                break;
            }
            try {
                $proposal = self::propose($reply, $current['text'], $draft, $canEdit, $trial, $current['decisions'] ?? [], $before);
                if (array_diff(array_column($reply['changes'], 'path'), $input['editable'])) {
                    throw new DomainException('本轮只能修改 editable 中列出的字段。');
                }
                if (count($reply['extraTests']) > $remaining) {
                    throw new DomainException($remaining ? "本次还可新增 {$remaining} 个测试点。" : '本轮不允许新增测试点。');
                }
                if (self::newPoints($proposal['draft']) > $capacity) {
                    throw new DomainException("含生成数据在内，本轮还可新增 {$space} 个测试点。");
                }
                if ($proposal['text'] !== $current['text']) {
                    $proposal += $inspect($proposal['text']);
                }
            } catch (DomainException $e) {
                $retry = $e->getMessage() . ' 本轮建议未采用。请根据当前版本重新修正。';
                if (++$idle >= 2 || $rounds === self::MAX_ROUNDS) {
                    $pauseReason = $e->getMessage();
                    break;
                }
                continue;
            }

            // 只撤回未通过构造或输入检查的新增点，能暴露程序错误的反例必须保留。
            $invalid = '';
            $restoreSeeds = null;
            $questions = $proposal['questions'];
            if ($reply['extraTests']) {
                try {
                    $validateExtra($proposal['draft']);
                } catch (XmuTrialException $e) {
                    $invalid = $e->getMessage();
                    if ($e->target['source'] === 'seeds' && $draft['seeds'] !== $proposal['draft']['seeds']) {
                        $restoreSeeds = $draft['seeds'];
                    }
                }
            }
            $signature = $version($proposal);
            if (!$invalid && $signature !== $version($current) && isset($seen[$signature]) && !$questions) {
                $pauseReason = '改稿回到了之前未通过的版本。';
                break;
            }
            if (!$invalid && $proposal['draft'] !== $draft) {
                $trial = $proposal['trial'] = $verify($proposal['draft'], $rounds);
                if ($reply['extraTests'] && ($trial['target']['source'] ?? '') === 'manual'
                    && ($trial['target']['index'] ?? 0) > count($draft['manual'])
                    && in_array($trial['kind'] ?? '', ['validator_rejected', 'plan'], true)) {
                    $invalid = $trial['error'];
                }
                $newValidatorRejected = ($trial['kind'] ?? '') === 'validator_rejected'
                    && trim($before['validator']['code']) === '' && $proposal['draft']['validator'] !== $draft['validator'];
                if (!$newValidatorRejected && $proposal['draft']['seeds'] !== $before['seeds']
                    && self::badNewSeed($trial, $before['seeds'])) {
                    // 先前的编译错误可能遮住坏参数，直到下一轮才有机会运行。
                    $restoreSeeds = self::badNewSeed($trial, $draft['seeds']) ? $draft['seeds'] : $before['seeds'];
                    $invalid = $trial['error'];
                }
            }
            if ($invalid !== '') {
                if ($restoreSeeds !== null) {
                    $invalid .= ' 新增参数已撤回。';
                    $proposal['draft']['seeds'] = $restoreSeeds;
                    unset($proposal['reasons']['seeds']);
                } else {
                    $invalid .= ' 本轮新增测试点已撤回。';
                    $proposal['draft']['manual'] = $draft['manual'];
                    $proposal['reasons'] = array_filter($proposal['reasons'],
                        static fn($key) => !str_starts_with($key, 'manual.'), ARRAY_FILTER_USE_KEY);
                }
                $signature = $version($proposal);
                if ($signature !== $version($current) && isset($seen[$signature])) {
                    $pauseReason = '撤回新增数据后回到了之前未通过的版本。';
                    break;
                }
                $proposal['trial'] = $proposal['draft'] === $draft ? $current['trial'] : $verify($proposal['draft'], $rounds);
            }
            $changed = $proposal['draft'] !== $draft || $proposal['text'] !== $current['text'];
            $proposal['reasons'] += $current['reasons'];
            if ($restoreSeeds === $before['seeds']) {
                unset($proposal['reasons']['seeds']);
            }
            $current = $proposal + $current;
            if ($invalid === '') {
                $summary = trim($reply['summary']);
            }
            if ($questions) {
                $pauseReason = '需要先确定题意。';
                break;
            }
            $passed = $passes($current) && $invalid === '';
            if ($passed) {
                break;
            }

            $seen[$signature] = true;
            $idle = $changed ? 0 : $idle + 1;
            if ($idle >= 2) {
                $pauseReason = $invalid ?: '连续两轮没有有效修改。';
                break;
            }
            $trial = $current['trial'];
            $failure = XmuReviewEvidence::failureKey($trial, $current['lint'], $invalid);
            $attempts[$failure] = ($attempts[$failure] ?? 0) + 1;
            $lintOnly = $trial['passed'] && $current['lint'] && $invalid === '';
            if ($attempts[$failure] >= ($lintOnly ? 2 : 3)) {
                $pauseReason = $lintOnly ? '题面检查仍有相同提醒，请核对。' : ($invalid ?: '三次修复后仍出现相同错误。');
                break;
            }
            $retry = $invalid . '根据最新的 trial 和 lint 修正当前版本，保留已通过的修改。不要改写已有答案或弱化校验。'
                . ($idle || $attempts[$failure] > 1 ? '前次修复没有解决问题，请换一种方法。' : '');
        }
        if (!$passed && $pauseReason === '') {
            $pauseReason = '已达到本次自动修复的轮数上限。';
        }
        $eligible = $passed;
        $evidence = $current['trial']['evidence'] ?? 'none';
        $confirmations = self::draftChecks($before, $current['draft'], $evidence);
        $passed = $eligible && XmuAssistJobs::independentlyVerified($evidence, $confirmations);
        return compact('passed', 'eligible', 'rounds', 'summary', 'questions', 'pauseReason', 'confirmations') + $current;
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
        if ($evidence === 'reference') {
            $checks[] = 'reference';
        }
        return $checks;
    }

    private static function badNewSeed(array $trial, string $seeds): bool
    {
        $target = $trial['target']['source'] ?? '';
        if (($trial['caseSource'] ?? $target) !== 'seeds') {
            return false;
        }
        $kind = $trial['kind'] ?? '';
        if (!in_array($kind, ['plan', 'validator_rejected'], true)
            && !($target === 'generator' && in_array($kind, ['RE', 'TLE', 'OLE'], true))) {
            return false;
        }
        $prefix = rtrim(str_replace(["\r\n", "\r"], "\n", $seeds), "\n");
        $lines = $prefix === '' ? 0 : 1 + substr_count($prefix, "\n");
        return ($trial['caseIndex'] ?? $trial['target']['index'] ?? 0) > $lines;
    }

    private static function newPoints(array $draft): int
    {
        $generated = trim($draft['generator']['code']) === '' ? 0
            : max(1, preg_match_all('/^[^\r\n]*\S[^\r\n]*$/m', str_replace("\r", "\n", $draft['seeds'])));
        return count($draft['manual']) + $generated;
    }

    private function changes(array $original, array $text, array $before, array $draft, array $reasons): array
    {
        $changes = [];
        $record = static function (string $path, string $label, string $old, string $new) use (&$changes, $reasons): void {
            if ($old !== $new) {
                $changes[] = ['path' => $path, 'label' => $label, 'before' => $old, 'after' => $new,
                    'reason' => $reasons[$path], 'prose' => isset(self::SECTIONS[$path])];
            }
        };
        foreach (self::SECTIONS as $key => $label) {
            $record($key, $label, $original[$key], $text[$key]);
        }
        foreach (self::PROGRAMS as $key => $label) {
            $record($key, $label, $before[$key]['code'], $draft[$key]['code']);
        }
        $record('seeds', '生成参数', $before['seeds'], $draft['seeds']);
        foreach ($draft['manual'] as $index => $case) {
            if (!isset($before['manual'][$index])) {
                $record("manual.$index", '新增手填数据 ' . ($index + 1), '', "输入\n{$case['input']}\n预期输出\n{$case['output']}");
            }
        }
        return $changes;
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
        $statementFields = XmuReviewStatement::editable($problem, $fields, $this->access->permissions($pid, $uid, true)[2]);
        $canEdit = $statementFields !== null;
        $original = $text = array_intersect_key($statementFields ?? $fields, self::SECTIONS);
        $before = $draft = XmuBuildJobs::draft($task['draft']);
        $lint = $this->lint->lintProblem($problem);
        $bodyHash = null;
        $reasons = [];
        $revision = json_decode($task['review'] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
        if ($revision !== null && (($revision['policy'] ?? null) !== self::POLICY
            || (isset($revision['base']) && ($revision['base']['policy'] ?? null) !== self::POLICY))) {
            throw new DomainException('检查规则已更新，请重新检查。');
        }
        if (isset($revision['base'])) {
            $base = $revision['base'];
            $draft = XmuBuildJobs::draft(XmuAssistJobs::encode($base['draft']));
            $reasons = $base['reasons'];
            if ($base['statement'] !== $original) {
                if (!$canEdit) {
                    throw new DomainException('题面已不可修改，请重新检查。');
                }
                $text = $base['statement'];
                $body = XmuReviewStatement::render($problem, $statementFields, $text);
                $lint = $this->lint->lint('html', $body);
                $bodyHash = hash('sha256', $body);
            }
        }
        $decisions = $revision['guidance']['decisions'] ?? [];
        $secretCount = count($snapshot['cases']) - $snapshot['samples'];
        $private = $secretCount
            ? $this->files->existing(['reportOnly' => true] + $snapshot, $pid, ['keep' => 'all'], $linked) : [];
        $context = [
            'title' => $fields['title'], 'timeMs' => $fields['time_limit'], 'memoryMiB' => $fields['memory_limit'],
            'outputKiB' => $snapshot['problem']['outputlimit'], 'type' => $problem->getProblemstatementType(),
            'compare' => $snapshot['problem']['special_compare'] ?: 'compare',
            'compareArgs' => $snapshot['problem']['special_compare_args'], 'linkedSamples' => $linked,
            'sampleNotes' => $statementFields['example'] ?? '',
            'caseCount' => count($snapshot['cases']), 'secretCount' => $secretCount,
            'samples' => $this->samples($pid, $snapshot['samples']),
        ];
        if (isset($revision['guidance'])) {
            $context['revision'] = $revision['guidance'];
        }
        // 比较器可能由多道题共用，只在本机参与判定。
        if (!trim(implode('', $text))) {
            throw new DomainException('无法读取正文。请先提供可编辑的文字题面。');
        }
        $validateInputs = function (array $next) use ($pid, $snapshot, $linked): void {
            XmuProblemTrial::validatePlan($next, $this->files->existing($snapshot, $pid, $next, $linked));
        };
        // 固定输入冲突无法靠修改程序解决。缺少正式点则可以让模型补充。
        if ($before['manual']) {
            try {
                $validateInputs(['seeds' => '', 'generator' => ['code' => '']] + $before);
            } catch (XmuTrialException $e) {
                if ($e->target['source'] !== 'data') {
                    throw $e;
                }
            }
        }
        $trial = $this->verify($pid, $snapshot, $draft, $before, $linked, $progress);
        $initial = $trial;
        $capacity = max(0, 100 - count($this->files->existing($snapshot, $pid, $before, $linked)));
        $manualLimit = isset($context['revision']) && $trial['passed'] ? count($draft['manual'])
            : min(100, count($before['manual']) + self::MAX_EXTRA_TESTS);
        $privacy = new XmuReviewPrivacy($private);
        $state = compact('text', 'draft', 'before', 'lint', 'reasons', 'bodyHash', 'trial', 'manualLimit', 'capacity', 'decisions');
        $state['originalTests'] = $secretCount;
        $result = self::repair($state, $canEdit,
            function (array $input, int $round) use ($context, $progress, $privacy): array {
                $step = $round === 1 ? '正在检查题目' : '正在根据报错修复';
                $progress("第 {$round} 轮，{$step}", true);
                $request = $context + $input;
                if ($input['lint']) {
                    $request['lintLocations'] = $this->lint->locations($input['text'], $input['lint']);
                }
                $request = XmuAssistModel::preview($request);
                $reply = $this->model->review($request, $progress);
                $progress("第 {$round} 轮，正在核对修改范围", true);
                $privacy->inspect($reply, $request, $progress);
                return $reply;
            },
            function (array $next) use ($problem, $statementFields): array {
                $body = XmuReviewStatement::render($problem, $statementFields, $next);
                return ['lint' => $this->lint->lint('html', $body), 'bodyHash' => hash('sha256', $body)];
            },
            function (array $next, int $round) use ($pid, $snapshot, $linked, $before, $progress): array {
                $progress("第 {$round} 轮，正在复测", true);
                return $this->verify($pid, $snapshot, $next, $before, $linked,
                    static fn(string $step, bool $force = false) => $progress($step === '' ? '' : "第 {$round} 轮，{$step}", $force));
            }, $validateInputs);
        ['text' => $text, 'draft' => $draft, 'trial' => $trial, 'lint' => $lint, 'reasons' => $reasons,
            'passed' => $passed, 'rounds' => $rounds, 'summary' => $summary, 'questions' => $questions,
            'pauseReason' => $pauseReason] = $result;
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
        if ($initial['passed'] === false && trim($before['solution']['code']) !== '') {
            $checks[] = '修复前，' . mb_substr($initial['error'], 0, 300);
        }
        if ($trial['passed']) {
            $checks[] = "复测通过，{$trial['samples']} 组样例、{$trial['tests']} 个正式点"
                . ($trial['trials'] ? "、{$trial['trials']} 份对拍程序" : '');
            if (isset($trial['original'])) {
                $checks[] = "另行核对原题全部 {$trial['original']} 个测试点。";
            }
        } else {
            $checks[] = (($trial['phase'] ?? '') === 'original' ? '原题数据未通过，' : '复测未通过，') . $trial['error'];
        }
        $changes = $this->changes($original, $text, $before, $draft, $reasons);
        if (!$statement && $lint && $passed) {
            $checks[] = '程序复测通过，原题面仍需处理。';
        }
        $bodyHash = $result['bodyHash'];
        $eligible = $result['eligible'];
        $result = compact('policy', 'passed', 'trialPassed', 'statement', 'rounds', 'summary', 'questions', 'canEdit',
            'lint', 'checks', 'changes', 'pauseReason', 'evidence', 'confirmations');
        if ($changes && ($eligible || ($canEdit && $questions))) {
            $result['candidate'] = ['statement' => $text, 'draft' => $draft, 'reasons' => $reasons,
                'bodyHash' => $statement ? $bodyHash : null];
        }
        return $result;
    }
}
