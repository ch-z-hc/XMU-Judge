<?php declare(strict_types=1);

namespace App\Service;

/** 模型只能看到复测结论和定位信息，原题正式点和程序运行日志留在本机。 */
final class XmuReviewEvidence
{
    public const RULE = 1;

    /** 仅在正式验题结束时核对本次 AI 依据和实际判定。新增点在确认写入前不能替原题满足要求。 */
    public static function qualification(array $snapshot, array $draft, array $report, array $review): array
    {
        $missing = [];
        $private = isset($draft['checker']) || !empty($report['privateChecker']);
        $mode = $review['comparison'] ?? '';
        if (($review['policy'] ?? null) !== XmuProblemReview::POLICY
            || ($private ? !in_array($mode, ['custom', 'existing'], true)
                : $mode !== ($snapshot['checker'] === null ? 'standard' : 'existing'))) {
            $missing[] = '本轮 AI 检查';
        }
        if (empty($report['rejectsEmpty']) || self::emptyValidator($draft['validator'])) {
            $missing[] = '输入校验器';
        }
        $ac = false;
        foreach ($draft['trials'] as $trial) {
            if ($trial['expected'] === 'ac' && self::different($trial, $draft['solution'])) {
                $ac = true;
                break;
            }
        }
        if (!$ac) {
            $missing[] = '对拍正解';
        }
        $expected = array_merge(['AC'], array_map('strtoupper', array_column($draft['trials'], 'expected')));
        $needed = $official = array_diff($expected, ['AC']);
        $valid = ($report['passed'] ?? null) === true && ($report['expected'] ?? null) === $expected;
        $retained = $samples = $tests = 0;
        $points = ['seeds' => array_fill_keys($report['reusedSeeds'] ?? [], true)];
        foreach ($report['rows'] as $row) {
            $source = $row['target']['source'];
            $current = !$row['sample'] && ($source === 'keep' || !empty($row['previous']));
            $retained += (int)$current;
            $samples += (int)$row['sample'];
            $tests += (int)!$row['sample'];
            if (!$row['sample'] && isset($row['target']['index'])
                && ($source === 'manual' || ($source === 'seeds' && isset($row['inputHash'])))) {
                $points[$source][$row['target']['index']] = $current;
            }
            foreach ($expected as $i => $want) {
                $actual = $row['results'][$i]['verdict'] ?? null;
                if (!$actual || ($want === 'AC' && $actual !== 'AC')) {
                    $valid = false;
                }
                if (!$row['sample'] && $want === $actual) {
                    unset($needed[$i]);
                    if ($current) {
                        unset($official[$i]);
                    }
                }
            }
        }
        if (!$valid || !$tests || trim($draft['solution']['code']) === '') {
            $missing[] = '标程与完整验题结果';
        }
        if (!in_array('WA', $expected, true) || in_array('WA', $needed, true)) {
            $missing[] = '典型错解';
        }
        if (in_array('TLE', $needed, true)) {
            $missing[] = '慢解命中';
        }
        $seeds = [];
        foreach (preg_split('/\r\n?|\n/', $draft['seeds']) as $i => $line) {
            if (preg_match('/\S/u', $line)) {
                $seeds[] = $i + 1;
            }
        }
        if (!$seeds || trim($draft['generator']['code']) === '' || array_diff($seeds, array_keys($points['seeds']))) {
            $missing[] = '生成器和参数';
        }
        $boundary = $review['boundary'] ?? [];
        $source = $boundary['source'] ?? '';
        $indices = $boundary['indices'] ?? [];
        $covered = $source === 'keep' ? $retained > 0 : $indices && !array_diff($indices, array_keys($points[$source] ?? []));
        if (!$covered) {
            $missing[] = '边界数据';
        }
        $current = !$missing && !$private && !$official && $retained > 0
            && $samples === $snapshot['samples'] && $retained + $samples === count($snapshot['cases'])
            && !array_diff($indices, array_keys(array_filter($points[$source] ?? [])));
        return ['rule' => self::RULE, 'comparison' => $mode] + compact('missing', 'current');
    }

    private static function comparableCode(array $program): string
    {
        $source = $program['code'];
        $quoted = <<<'REGEX'
"(?:[^"\\]++|\\.)*+"|'(?:[^'\\]++|\\.)*+'
REGEX;
        if ($program['lang'] === 'py3') {
            $emptyLine = <<<'REGEX'
~^\h*(?:pass|[ru]?(?:""".*?"""|'''.*?'''))\h*;?\h*(?:#[^\r\n]*)?\r?$~ims
REGEX;
            $source = preg_replace($emptyLine, '', $source) ?? '';
            $comment = '#[^\r\n]*';
        } else {
            $comment = '//[^\r\n]*|/\*.*?\*/';
        }
        // 对直接赋值的局部变量按首次赋值顺序编号。代码不同也不能直接认定算法独立。
        $names = [];
        return preg_replace_callback("~(?:$quoted)(*SKIP)(*F)|$comment|\\s+|\\b([a-zA-Z_]\\w*)(?=(\\s*=(?!=))?)~s",
            static function (array $match) use (&$names): string {
                if (!isset($match[1])) {
                    return '';
                }
                if (isset($match[2])) {
                    $names[$match[1]] ??= "\0" . count($names) . "\0";
                }
                return $names[$match[1]] ?? $match[1];
            }, $source) ?? '';
    }

    public static function emptyValidator(array $program): bool
    {
        $code = self::comparableCode($program);
        return $code === '' || ($program['lang'] === 'py3'
            ? in_array($code, ['exit()', 'exit(0)', 'sys.exit(0)'], true)
            : (bool)preg_match('/^(?:#include[<"][^>"]+[>"])*(?:usingnamespacestd;)?(?:int|signed)main\((?:void)?\)\{(?:return0;)?\}$/D', $code));
    }

    public static function different(array $trial, array $solution): bool
    {
        $a = self::comparableCode($trial);
        $b = self::comparableCode($solution);
        return $a !== '' && $b !== '' && $a !== $b;
    }

    public static function source(array $before, array $draft, int $originalTests): string
    {
        if ($originalTests) {
            return 'original';
        }
        foreach ($before['manual'] as $i => $case) {
            if (!$case['sample'] && trim($case['output']) !== '' && $case === ($draft['manual'][$i] ?? null)) {
                return 'manual';
            }
        }
        foreach ($before['trials'] as $i => $trial) {
            if ($trial['expected'] === 'ac' && $trial === ($draft['trials'][$i] ?? null)
                && self::different($trial, $draft['solution'])) {
                return 'reference';
            }
        }
        return count($draft['manual']) > count($before['manual']) ? 'self_consistent_only' : 'none';
    }

    public static function nearTimeLimit(array $report, float $seconds): bool
    {
        $closeTimeout = [];
        foreach ($report['rows'] as $row) {
            foreach ($row['results'] as $index => $cell) {
                $expected = $report['expected'][$index] ?? 'AC';
                if ($expected === 'AC' && ($cell['ms'] ?? 0) >= $seconds * 1000 * .9) {
                    return true;
                }
                if ($expected === 'TLE' && empty($row['sample']) && ($cell['verdict'] ?? '') === 'TLE') {
                    $closeTimeout[$index] = ($closeTimeout[$index] ?? true)
                        && ($cell['timeout'] ?? '') === 'cpu' && $cell['ms'] <= $seconds * 1000 * 1.1;
                }
            }
        }
        return in_array(true, $closeTimeout, true);
    }

    private static function caseSource(array $target, int $manualCount): string
    {
        return ($target['source'] ?? '') === 'manual' && ($target['index'] ?? 0) > $manualCount
            ? 'extraTests' : ($target['source'] ?? '');
    }

    public static function assessment(array $report, array $draft, int $originalTests, array $before): array
    {
        $samples = count(array_filter($report['rows'], static fn(array $row) => $row['sample']));
        $result = ['passed' => $report['passed'], 'samples' => $samples, 'tests' => count($report['rows']) - $samples,
            'trials' => count($draft['trials'])];
        if ($report['passed']) {
            if (isset($draft['checker'])) {
                if (empty($report['privateChecker']) || empty($report['reportOnly']) || ($report['currentData'] ?? true)
                    || ($report['checkerTests'] ?? null) !== count($draft['checker']['tests'])) {
                    return ['passed' => false, 'kind' => 'checker_failed', 'target' => ['source' => 'checker'],
                        'error' => '未完成草稿判题器自测。'];
                }
                $result['checkerTests'] = $report['checkerTests'];
            }
            if (isset($report['bounds'])) {
                $result['bounds'] = $report['bounds'];
            }
            $result['evidence'] = self::source($before, $draft, $originalTests);
            if ($result['evidence'] === 'none') {
                $result['passed'] = false;
                $result['kind'] = 'missing_reference';
                $result['error'] = '缺少可核对的答案。请填写正式点答案或提供另一份正解。';
                $result['target'] = ['source' => 'data'];
            }
            return $result;
        }

        $target = $result['target'] = $report['target'] ?? [];
        $result['expected'] = $report['expected'] ?? [];
        $result['error'] = explode("\n", $report['message'] ?? implode(' ', $report['issues']))[0];
        $column = ($target['source'] ?? '') === 'trial' ? $target['index'] : 0;
        $expected = $result['expected'][$column] ?? 'AC';
        if (($target['source'] ?? '') === 'data' || $expected !== 'AC') {
            $result['kind'] = 'missed_verdict';
        }
        foreach ($report['rows'] as $row) {
            foreach ($row['results'] as $i => $cell) {
                $result['peak'][$i]['ms'] = max($result['peak'][$i]['ms'] ?? 0, $cell['ms'] ?? 0);
                $result['peak'][$i]['kb'] = max($result['peak'][$i]['kb'] ?? 0, $cell['kb'] ?? 0);
            }
            $cell = $row['results'][$column] ?? [];
            $verdict = $cell['verdict'] ?? 'AC';
            if (isset($result['example']) || ($target['source'] ?? '') === 'data' || $verdict === 'AC'
                || $verdict === $expected || ($row['sample'] && $expected !== 'AC')) {
                continue;
            }
            $result['kind'] ??= $verdict;
            $source = self::caseSource($row['target'] ?? $target, count($before['manual']));
            $example = ['caseSource' => $source] + array_intersect_key($row, array_flip(['label', 'sample', 'target', 'inputBytes']));
            if ($source === 'manual') {
                $example['fixedAnswer'] = trim($before['manual'][($row['target']['index'] ?? 0) - 1]['output'] ?? '') !== '';
            }
            $visible = ($source === 'sample' && $row['sample'])
                || in_array($source, ['manual', 'extraTests', 'seeds', 'generator'], true);
            if ($visible) {
                $example += array_intersect_key($row, ['input' => true, 'output' => true]);
            }
            $keys = ['verdict', 'ms', 'kb', 'timeout', 'wallMs', 'diffToken', 'checkerReason'];
            if ($visible && $verdict === 'WA') {
                $keys[] = 'difference';
                $keys[] = 'detail';
            }
            $example['result'] = array_intersect_key($cell, array_flip($keys));
            $result['example'] = $example;
        }
        if (($target['source'] ?? '') === 'trial' && $expected === 'AC') {
            $result['kind'] = 'reference_conflict';
        }
        return $result;
    }

    public static function failure(XmuTrialException $e, int $manualCount): array
    {
        $diagnostics = $e->diagnostics;
        $duplicate = $diagnostics['duplicateManualIndex'] ?? null;
        if (is_int($duplicate) && $duplicate > $manualCount) {
            return ['passed' => false, 'kind' => 'duplicate_input', 'caseSource' => 'extraTests', 'manualIndex' => $duplicate,
                'error' => "新增手填数据 {$duplicate} 的输入重复。", 'target' => ['source' => 'manual', 'index' => $duplicate]];
        }
        $kind = $diagnostics['kind'] ?? 'plan';
        $source = self::caseSource(['source' => $diagnostics['caseSource'] ?? $e->target['source'],
            'index' => $diagnostics['caseIndex'] ?? $e->target['index'] ?? null], $manualCount);
        $label = $diagnostics['label'] ?? '';
        if ($source === 'extraTests' && isset($diagnostics['caseIndex'])) {
            $number = $diagnostics['caseIndex'];
            $label = "新增手填数据 {$number}（{$label}）";
        }
        $probe = !empty($diagnostics['invalidIndex']) ? "非法样例 {$diagnostics['invalidIndex']}" : '空输入';
        $message = match ($kind) {
            'invalid_accepted' => "输入校验器未拒绝{$probe}。",
            'invalid_failed' => "输入校验器检查{$probe}时运行失败。",
            'validator_rejected' => "{$label} 的输入未通过校验器检查。",
            'TLE' => "{$label} 运行超时。",
            'OLE' => isset($diagnostics['outputLimitBytes'])
                ? "{$label} 的标程超出输出限制 " . XmuProblemTrial::sizeLabel($diagnostics['outputLimitBytes']) . '。'
                : "{$label} 超出输出限制。",
            'RE' => "{$label} 运行失败。",
            default => explode("\n", $e->getMessage())[0],
        };
        return ['passed' => false, 'error' => trim($message), 'target' => $e->target,
            'kind' => $kind, 'caseSource' => $source] + $diagnostics;
    }

    /** 只保留可枚举的失败原因和可见草稿内的定位。 */
    public static function diagnostic(array $trial, array $draft): array
    {
        $kind = $trial['kind'] ?? '';
        $target = $trial['target'] ?? [];
        $source = $target['source'] ?? $trial['source'] ?? '';
        if ($kind === 'plan' && in_array($source, ['seeds', 'generator'], true) && trim($draft['generator']['code'] ?? '') !== '') {
            $kind = 'generator_invalid';
        }
        if ($kind === 'WA' && in_array($source, ['sample', 'keep', 'manual', 'seeds'], true)) {
            $source = 'solution';
        }
        if (in_array($source, ['trial', 'data'], true)) {
            $index = $target['trialIndex'] ?? $target['index'] ?? 0;
            $source = 'trial.' . ($draft['trials'][$index - 1]['expected'] ?? '');
        }
        $source = match ($kind) {
            'invalid_accepted', 'invalid_failed', 'validator_rejected' => 'validator',
            'checker_failed', 'checker_invalid' => 'checker',
            'unstable', 'generator_invalid' => 'generator',
            'reference_conflict' => 'trial.ac',
            'missing_reference', 'duplicate_input' => 'tests',
            'incomplete' => 'materials',
            'missed_verdict' => $source === 'trial.wa' ? $source : 'tests',
            'CE', 'RE', 'TLE', 'OLE', 'WA' => $source,
            default => '',
        };
        if (!in_array($source, ['validator', 'generator', 'checker', 'solution', 'trial.ac', 'trial.wa', 'tests', 'materials'], true)) {
            return [];
        }
        $phase = ($trial['phase'] ?? '') === 'original' ? 'original' : 'draft';
        $result = compact('kind', 'source', 'phase');
        $case = $trial['caseSource'] ?? $trial['example']['caseSource'] ?? '';
        if (in_array($case, ['manual', 'extraTests', 'keep', 'sample', 'seeds', 'generator'], true)) {
            $result['caseSource'] = $case;
        }
        $index = $trial['manualIndex'] ?? $trial['caseIndex'] ?? $trial['example']['target']['index'] ?? null;
        if ($case === 'extraTests' && is_int($index) && $index > 0 && isset($draft['manual'][$index - 1])) {
            $result['manualIndex'] = $index;
        }
        if ($kind === 'duplicate_input' && ($phase !== 'draft' || !isset($result['manualIndex'])
            || ($draft['manual'][$index - 1]['sample'] ?? true) !== false)) {
            return [];
        }
        $outputFailure = $kind === 'OLE' && in_array($source, ['solution', 'generator'], true);
        $limit = $trial['outputLimitBytes'] ?? null;
        if ($outputFailure && is_int($limit) && $limit > 0 && $limit <= XmuProblemTrial::OUTPUT_LIMIT) {
            $result['outputLimitBytes'] = $limit;
        }
        if ($kind === 'generator_invalid' && ($trial['batchLimitBytes'] ?? null) === XmuProblemTrial::GENERATED_LIMIT) {
            $result['batchLimitBytes'] = XmuProblemTrial::GENERATED_LIMIT;
        }
        if (($kind === 'generator_invalid' || ($source === 'generator' && in_array($kind, ['RE', 'TLE', 'OLE'], true))
            || $outputFailure) && $phase === 'draft' && $case === 'seeds') {
            $index = $trial['seedIndex'] ?? $trial['caseIndex'] ?? $target['index'] ?? null;
            if (is_int($index) && $index > 0 && trim(preg_split('/\r\n?|\n/', $draft['seeds'])[$index - 1] ?? '') !== '') {
                $result['seedIndex'] = $index;
            }
        }
        $reason = $trial['validatorReason'] ?? '';
        if ($kind === 'validator_rejected' && in_array($reason, ['crlf', 'missing_final_newline', 'whitespace', 'range', 'format'], true)) {
            $result['validatorReason'] = $reason;
        }
        return $result;
    }

    public static function failureKey(array $trial, array $lint, string $invalid): string
    {
        $kind = $trial['kind'] ?? '';
        $example = $trial['example'] ?? [];
        $error = $kind !== '' && $kind !== 'plan' ? '' : ($trial['error'] ?? '');
        if ($kind === 'CE') {
            $stderr = $trial['stderr'] ?? '';
            $error = preg_match('/^.*?\b(?:\w*error|fatal error):[^\r\n]*/mi', $stderr, $match)
                ? $match[0] : explode("\n", $stderr, 2)[0];
            $error = preg_replace('/:\d+(?::\d+)?\b|line \d+/', '', $error);
        }
        return hash('sha256', XmuAssistJobs::encode([$invalid, $lint, $trial['phase'] ?? '', $trial['target'] ?? [],
            $kind, $error, $trial['caseSource'] ?? $example['caseSource'] ?? '', $trial['label'] ?? $example['label'] ?? '',
            $example['result']['verdict'] ?? '', $example['result']['checkerReason'] ?? '']));
    }

    public static function pause(array $trial, int $remaining, bool $canGenerate = false): string
    {
        $kind = $trial['kind'] ?? '';
        $source = $trial['target']['source'] ?? '';
        if (in_array($kind, ['duplicate_input', 'unstable', 'invalid_accepted', 'invalid_failed', 'checker_invalid', 'checker_failed'], true)) {
            return $trial['error'];
        }
        if ($source === 'checker') {
            return '请核对判题器和自测数据。';
        }
        if ($kind === 'validator_rejected') {
            return $trial['error'] . '请核对输入和题面约束。';
        }
        if (($trial['example']['caseSource'] ?? '') === 'extraTests' && in_array($kind, ['WA', 'reference_conflict'], true)) {
            return 'AI 新增点的答案与程序结果冲突，请先核对新增点的推导。';
        }
        if ($kind === 'reference_conflict') {
            $case = $trial['example']['target'] ?? [];
            if (in_array($case['source'] ?? '', ['keep', 'sample'], true)) {
                return '另一份正解未通过原题数据，请核对正解和原答案。';
            }
            if ($trial['example']['fixedAnswer'] ?? false) {
                return '另一份正解未通过手填数据，请核对正解和手填答案。';
            }
        }
        if ($source === 'trial' && in_array($kind, ['CE', 'plan'], true)) {
            return '请核对对拍程序。';
        }
        if ($kind === 'missed_verdict' && !$remaining && !$canGenerate) {
            return '错解未命中预期，已没有可追加的测试点。';
        }
        if ($kind === 'missing_reference') {
            return $trial['error'];
        }
        return '';
    }
}
