<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\Problem;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;

/** 只向模型提供当前题的出题资料。判断是否通过以本机题面检查和原比较器复测为准。 */
final class XmuProblemReview
{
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

    /** 大文件只送有明确长度标注的预览。完整数据从未经过模型，复测直接读原文件。 */
    private function previews(int $pid, int $count): array
    {
        $limit = max(64, min(6000, intdiv(26000, max(1, $count))));
        $points = $this->db->fetchAllAssociative(
            "SELECT t.ranknumber AS number, t.sample, OCTET_LENGTH(c.input) AS inputBytes,
                    OCTET_LENGTH(c.output) AS outputBytes, LEFT(c.input, $limit) AS input, LEFT(c.output, $limit) AS output
               FROM testcase t JOIN testcase_content c USING (testcaseid)
              WHERE t.probid = ? AND t.deleted = 0 ORDER BY t.sample DESC, t.ranknumber LIMIT 256", [$pid]
        );
        foreach ($points as &$point) {
            foreach (['input', 'output'] as $part) {
                $value = $point[$part] ?? '';
                $point[$part] = mb_scrub($value, 'UTF-8') . ($point[$part . 'Bytes'] > $limit ? '…（已截断）' : '');
            }
        }
        return $points;
    }

    private function verify(int $pid, array $snapshot, array $draft, bool $linked, callable $progress): array
    {
        if (trim($draft['solution']['code']) === '') {
            return ['passed' => false, 'error' => '缺少标程', 'target' => ['source' => 'solution']];
        }
        $originalTests = count($snapshot['cases']) - $snapshot['samples'];
        $run = fn(array $plan) => $this->files->trial($snapshot, $pid, $plan, $linked, $this->sandbox, $this->trial, $progress)['report'];
        try {
            $report = $run($draft);
            $result = self::assessment($report, $draft, $originalTests);
            // “不沿用”只影响草稿。检查整道题时，标程和校验器还须单独通过原始测试点。
            if ($result['passed'] && $originalTests && $draft['keep'] !== 'all') {
                $progress('正在核对原题全部数据', true);
                $all = $run(['keep' => 'all', 'seeds' => '', 'manual' => [], 'trials' => [],
                    'generator' => ['code' => '']] + $draft);
                if (!$all['passed']) {
                    return ['error' => '原题数据未通过，' . $all['message']] + self::assessment($all, $draft, $originalTests);
                }
                $result['original'] = count($all['rows']);
            }
            return $result;
        } catch (XmuTrialException $e) {
            return ['passed' => false, 'error' => mb_substr($e->getMessage(), 0, 1500), 'target' => $e->target];
        }
    }

    public static function assessment(array $report, array $draft, int $originalTests): array
    {
        $samples = count(array_filter($report['rows'], static fn(array $r) => $r['sample']));
        $result = ['passed' => $report['passed'], 'samples' => $samples, 'tests' => count($report['rows']) - $samples,
            'trials' => count($draft['trials'])];
        if (!$report['passed']) {
            $result['error'] = $report['message'] ?? implode("\n", $report['issues']);
            $target = $result['target'] = $report['target'] ?? [];
            $result['expected'] = $report['expected'] ?? [];
            $column = ($target['source'] ?? '') === 'trial' ? $target['index'] : 0;
            if (($target['source'] ?? '') !== 'data') {
                foreach ($report['rows'] as $row) {
                    $verdict = $row['results'][$column]['verdict'] ?? 'AC';
                    if ($verdict !== 'AC' && $verdict !== $report['expected'][$column]
                        && (!$row['sample'] || $report['expected'][$column] === 'AC')) {
                        $result['example'] = $row;
                        break;
                    }
                }
            }
        } elseif (!$originalTests
            && !array_filter($draft['manual'], static fn(array $c) => !$c['sample'] && trim($c['output']) !== '')
            && !array_filter($draft['trials'], static fn(array $t) => $t['expected'] === 'ac'
                && trim($t['code']) !== trim($draft['solution']['code']))) {
            $result['passed'] = false;
            $result['error'] = '缺少可独立核对的正式点。请补充有独立答案的手填数据或另一份正解。';
            $result['target'] = ['source' => 'data'];
        }
        return $result;
    }

    /** 只接受列出的文字字段和额外的手填点。语言、预期判定、沿用范围和已有输入输出不能被模型修改。 */
    public static function propose(array $reply, array $text, array $draft, bool $canEdit): array
    {
        $validText = static fn($s, int $max) => is_string($s) && strlen($s) <= $max && !str_contains($s, "\0");
        if (!$validText($reply['summary'] ?? null, 3000) || !is_array($reply['questions'] ?? null)
            || !is_array($reply['changes'] ?? null) || !is_array($reply['extraTests'] ?? null)
            || !array_is_list($reply['questions']) || count($reply['questions']) > 4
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
        $reasons = [];
        foreach ($reply['changes'] as $change) {
            $path = $change['path'] ?? '';
            $value = $change['value'] ?? null;
            if (!$validText($path, 60) || isset($reasons[$path]) || !$validText($value, 131072)
                || !$validText($change['reason'] ?? null, 1500) || trim($value) === '') {
                throw new DomainException('建议包含空白、过长或重复的修改。');
            }
            if ($canEdit && isset(self::SECTIONS[$path])) {
                $text[$path] = XmuReviewStatement::normalizeScripts($value);
            } elseif (isset(self::PROGRAMS[$path])) {
                $draft[$path]['code'] = $value;
            } elseif ($path === 'seeds') {
                $draft['seeds'] = $value;
            } elseif (preg_match('/^trials\.([0-4])\.code$/D', $path, $matches) && isset($draft['trials'][$matches[1]])) {
                $draft['trials'][$matches[1]]['code'] = $value;
            } else {
                throw new DomainException('建议包含不允许修改的字段。');
            }
            $reasons[$path] = $change['reason'];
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
        $rounds = 0;
        while ($rounds < self::MAX_ROUNDS) {
            ++$rounds;
            $input = array_intersect_key($current, array_flip(['text', 'draft', 'lint', 'trial']));
            $remaining = max(0, $current['manualLimit'] - count($current['draft']['manual']));
            $input['allowExtraTests'] = $remaining > 0;
            if ($retry !== '') {
                $input['retry'] = $retry;
            }
            $reply = $ask($input, $rounds);
            try {
                $proposal = self::propose($reply, $current['text'], $current['draft'], $canEdit);
                if (count($reply['extraTests']) > $remaining) {
                    throw new DomainException($remaining ? "本次还可新增 {$remaining} 个测试点。" : '本轮不允许新增测试点。');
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

            // 只撤回尚未通过输入检查的本轮新增点，不能删掉暴露了程序错误的反例。
            $invalid = '';
            if ($reply['extraTests']) {
                try {
                    $validateExtra($proposal['draft']);
                } catch (XmuTrialException $e) {
                    $invalid = $e->getMessage() . ' 本轮新增测试点已撤回。';
                    $proposal['draft']['manual'] = $current['draft']['manual'];
                    $proposal['reasons'] = array_filter($proposal['reasons'],
                        static fn($key) => !str_starts_with($key, 'manual.'), ARRAY_FILTER_USE_KEY);
                }
            }
            $questions = $proposal['questions'];
            $changed = $proposal['draft'] !== $current['draft'] || $proposal['text'] !== $current['text'];
            $signature = $version($proposal);
            if ($changed && isset($seen[$signature]) && !$questions) {
                $pauseReason = '改稿回到了之前未通过的版本。';
                break;
            }
            if ($proposal['draft'] !== $current['draft']) {
                $proposal['trial'] = $verify($proposal['draft'], $rounds);
            }
            $proposal['reasons'] += $current['reasons'];
            $current = $proposal + $current;
            if ($invalid !== '') {
                $summary = '';
            } elseif ($changed || $summary === '' || $questions) {
                $summary = $reply['summary'];
            }
            $passed = $passes($current) && $invalid === '';
            if ($passed || ($questions && $canEdit)) {
                if (!$passed) {
                    $pauseReason = '需要先确定题意。';
                }
                break;
            }

            $seen[$signature] = true;
            $idle = $changed ? 0 : $idle + 1;
            if ($idle >= 2) {
                $pauseReason = $invalid ?: '连续两轮没有有效修改。';
                break;
            }
            $trial = $current['trial'];
            $failure = hash('sha256', XmuAssistJobs::encode([$invalid, $current['lint'], $trial['error'] ?? '',
                $trial['target'] ?? [], $trial['example']['input'] ?? '', array_column($trial['example']['results'] ?? [], 'detail')]));
            $attempts[$failure] = ($attempts[$failure] ?? 0) + 1;
            if ($attempts[$failure] >= 3) {
                $pauseReason = $invalid ?: '三次修复后仍出现相同错误。';
                break;
            }
            $retry = $invalid . '根据最新的 trial 和 lint 修正当前版本，保留已通过的修改。不要改写已有答案或弱化校验。'
                . ($idle || $attempts[$failure] > 1 ? '前次修复没有解决问题，请换一种方法。' : '');
        }
        if (!$passed && $pauseReason === '') {
            $pauseReason = '已达到本次自动修复的轮数上限。';
        }
        return compact('passed', 'rounds', 'summary', 'questions', 'pauseReason') + $current;
    }

    private function changes(array $original, array $text, array $before, array $draft, array $reasons): array
    {
        $changes = [];
        $record = static function (string $path, string $label, string $old, string $new) use (&$changes, $reasons): void {
            if ($old !== $new) {
                $changes[] = ['label' => $label, 'before' => $old, 'after' => $new,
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
        foreach ($draft['trials'] as $index => $trial) {
            $record("trials.$index.code", '对拍程序 ' . ($index + 1), $before['trials'][$index]['code'], $trial['code']);
        }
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
        $editable = [...array_keys(self::PROGRAMS), 'seeds'];
        foreach (array_keys($draft['trials']) as $i) {
            $editable[] = "trials.$i.code";
        }
        if ($canEdit) {
            $editable = array_merge($editable, array_keys(self::SECTIONS));
        }
        $context = [
            'title' => $fields['title'], 'timeMs' => $fields['time_limit'], 'memoryMiB' => $fields['memory_limit'],
            'outputKiB' => $snapshot['problem']['outputlimit'], 'type' => $problem->getProblemstatementType(),
            'compare' => $snapshot['problem']['special_compare'] ?: 'compare',
            'compareArgs' => $snapshot['problem']['special_compare_args'], 'linkedSamples' => $linked,
            'sampleNotes' => $statementFields['example'] ?? '',
            'editable' => $editable, 'caseCount' => count($snapshot['cases']),
            'testPreviews' => $this->previews($pid, count($snapshot['cases'])),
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
        $trial = $this->verify($pid, $snapshot, $draft, $linked, $progress);
        $initial = $trial;
        $manualLimit = isset($context['revision']) && $trial['passed'] ? count($draft['manual'])
            : min(100, count($before['manual']) + self::MAX_EXTRA_TESTS);
        $result = self::repair(compact('text', 'draft', 'lint', 'reasons', 'bodyHash', 'trial', 'manualLimit'), $canEdit,
            function (array $input, int $round) use ($context, $progress): array {
                $step = $round === 1 ? '正在检查题目' : '正在根据报错修复';
                $progress("第 {$round} 轮，{$step}", true);
                $reply = $this->model->review($context + $input, $progress);
                $progress("第 {$round} 轮，正在核对修改范围", true);
                return $reply;
            },
            function (array $next) use ($problem, $statementFields): array {
                $body = XmuReviewStatement::render($problem, $statementFields, $next);
                return ['lint' => $this->lint->lint('html', $body), 'bodyHash' => hash('sha256', $body)];
            },
            function (array $next, int $round) use ($pid, $snapshot, $linked, $progress): array {
                $progress("第 {$round} 轮，正在复测", true);
                return $this->verify($pid, $snapshot, $next, $linked,
                    static fn(string $step, bool $force = false) => $progress($step === '' ? '' : "第 {$round} 轮，{$step}", $force));
            }, $validateInputs);
        ['text' => $text, 'draft' => $draft, 'trial' => $trial, 'lint' => $lint, 'reasons' => $reasons,
            'passed' => $passed, 'rounds' => $rounds, 'summary' => $summary, 'questions' => $questions,
            'pauseReason' => $pauseReason] = $result;
        $statement = $original !== $text;
        $trialPassed = $trial['passed'];
        $checks = [$lint ? '题面检查有 ' . count($lint) . ' 项提醒' : '题面检查通过'];
        if ($initial['passed'] === false && trim($before['solution']['code']) !== '') {
            $checks[] = '修复前，' . mb_substr($initial['error'], 0, 300);
        }
        if ($trial['passed']) {
            $checks[] = "复测通过，{$trial['samples']} 组样例、{$trial['tests']} 个正式点"
                . ($trial['trials'] ? "、{$trial['trials']} 份对拍程序" : '');
            if (isset($trial['original'])) {
                $checks[] = "标程另通过原题全部 {$trial['original']} 个测试点。";
            }
        } else {
            $checks[] = '复测未通过，' . $trial['error'];
        }
        $changes = $this->changes($original, $text, $before, $draft, $reasons);
        if (!$statement && $lint && $passed) {
            $checks[] = '程序复测通过，原题面仍需处理。';
        }
        $bodyHash = $result['bodyHash'];
        $result = compact('passed', 'trialPassed', 'statement', 'rounds', 'summary', 'questions', 'canEdit',
            'lint', 'checks', 'changes', 'pauseReason');
        if ($changes && ($passed || ($canEdit && $questions))) {
            $result['candidate'] = ['statement' => $text, 'draft' => $draft, 'reasons' => $reasons,
                'bodyHash' => $statement ? $bodyHash : null];
        }
        return $result;
    }
}
