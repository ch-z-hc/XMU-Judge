<?php declare(strict_types=1);

namespace App\Service;

/** 普通 pass-fail 题的验题。编译、隔离运行和取消检查由调用方提供。 */
final class XmuProblemTrial
{
    private const FILE_LIMIT = 8 * 1024 * 1024;
    private const PACKAGE_LIMIT = 32 * 1024 * 1024;
    public const OUTPUT_LIMIT = 64 * 1024 * 1024;
    // 增量包和验题报告在同一条 SQL 中保存，给 64 MiB 的数据库包预留空间。
    public const GENERATED_LIMIT = 60 * 1024 * 1024;

    public static function checkerSpec(mixed $spec): array
    {
        $valid = static fn(mixed $text, int $limit) => is_string($text) && strlen($text) <= $limit
            && !str_contains($text, "\0") && preg_match('/\S/u', $text);
        if (!is_array($spec) || ($spec['lang'] ?? null) !== 'cpp' || !$valid($spec['code'] ?? null, 128 * 1024)) {
            throw self::checkerError('草稿判题器需要不超过 128 KiB 的 C++ 源码。');
        }
        $cases = $spec['tests'] ?? null;
        if (!is_array($cases) || !array_is_list($cases) || !$cases || count($cases) > 3) {
            throw self::checkerError('草稿判题器需要 1 至 3 组自测。');
        }
        $tests = [];
        $distinct = false;
        foreach ($cases as $case) {
            $test = [];
            foreach (['input', 'answer', 'alternative', 'wrong', 'reason'] as $key) {
                $text = is_array($case) ? $case[$key] ?? null : null;
                if (!$valid($text, $key === 'reason' ? 1500 : 8192)) {
                    throw self::checkerError('判题器自测需要输入、参考答案、另一份合法输出、错误输出和说明，每份数据最多 8 KiB，说明最多 1500 字节。');
                }
                $test[$key] = $text;
            }
            $input = str_replace(["\r\n", "\r"], "\n", $test['input']);
            $test['input'] = str_ends_with($input, "\n") ? $input : $input . "\n";
            if (strlen($test['input']) > 8192) {
                throw self::checkerError('判题器自测输入含行尾换行最多 8 KiB。');
            }
            $distinct = $distinct || !self::same($test['answer'], $test['alternative']);
            $tests[] = $test;
        }
        if (!$distinct) {
            throw self::checkerError('判题器自测至少要有一组在默认比较规则下不同的合法输出。');
        }
        return ['lang' => 'cpp', 'code' => $spec['code'], 'tests' => $tests];
    }

    private static function checkerError(string $message, string $kind = 'checker_invalid'): XmuTrialException
    {
        return new XmuTrialException($message, ['source' => 'checker'], ['kind' => $kind]);
    }

    /** 自测独立于题目测试点，先于任何隐藏点运行，不进入报告的结果矩阵。 */
    private static function testChecker(array $tests, callable $checker, callable $solution, callable $execute,
                                        callable $progress, int $outputBytes): void
    {
        foreach ($tests as $i => $test) {
            $label = '判题器自测 ' . ($i + 1);
            $input = $test['input'];
            $answer = $test['answer'];
            $other = $test['alternative'];
            $result = $execute($solution, "正在用标程核对{$label}", $input);
            $output = $result['output'];
            if ($result['status'] !== 'ok' || strlen($output) > $outputBytes
                || !mb_check_encoding($output, 'UTF-8') || str_contains($output, "\0")) {
                throw self::checkerError("{$label} 的标程运行失败或输出无效。");
            }
            foreach ([[$answer, $answer], [$answer, $other], [$other, $answer], [$answer, $output]] as [$expected, $actual]) {
                $progress("正在核对{$label} 的合法输出");
                if (!$checker($input, $expected, $actual)) {
                    throw self::checkerError("{$label} 拒绝了参考答案、另一份合法输出或标程输出。");
                }
            }
            $invalid = ['错误输出' => $test['wrong'], '空输出' => '', '无效格式' => "???\n",
                '多余数字' => $answer . "\n0\n", '多余字符' => $answer . "\n???\n"];
            foreach ($invalid as $what => $actual) {
                $progress("正在核对{$label} 的{$what}");
                if ($checker($input, $answer, $actual)) {
                    throw self::checkerError("{$label} 未拒绝{$what}。");
                }
            }
        }
    }

    private static function comparison(?callable $checker): \Closure
    {
        return static function (array $case, array &$result) use ($checker): bool {
            if ($checker === null) {
                return self::same($result['output'], $case['output']);
            }
            $reason = null;
            $passed = $checker($case['input'], $case['output'], $result['output'], $reason);
            if (!$passed && $reason !== null) {
                $result['checkerReason'] = $reason;
            }
            return $passed;
        };
    }

    /** 私有提交只对照已保存的答案，不能生成答案或保留输入、输出和运行日志。 */
    public static function submission(array $cases, array $problem, callable $program, ?callable $checker,
                                      callable $progress): array
    {
        if (!in_array(false, array_column($cases, 'sample'), true)) {
            throw new \DomainException('本题还没有正式数据。');
        }
        $compare = self::comparison($checker);
        $limit = min((int)$problem['outputlimit'] * 1024, self::OUTPUT_LIMIT);
        $result = 'correct';
        $rows = [];
        foreach ($cases as $index => $point) {
            $progress();
            $case = isset($point['load']) ? $point['load']() : $point;
            if (!isset($case['input'], $case['output'])) {
                throw new \DomainException('测试数据不完整。');
            }
            $run = $program($case['input'], [], (float)$problem['timelimit'], (int)ceil($problem['memlimit'] / 1024));
            $verdict = match (self::verdict($run, $case, $limit, $compare)) {
                'AC' => 'correct', 'WA' => 'wrong-answer', 'TLE' => 'timelimit',
                'OLE' => 'output-limit', 'RE' => 'run-error',
            };
            if ($result === 'correct') {
                $result = $verdict;
            }
            $rows[] = ['ranknumber' => $index + 1, 'runtime' => $run['ms'] / 1000,
                'memory' => $run['kb'], 'runresult' => $verdict];
            unset($case, $run);
        }
        return ['result' => $result, 'cases' => $rows];
    }

    /**
     * @param callable(array, string, array, int): callable(string, array, float, int): array $compile
     * @param callable(string): void $progress
     * @param null|callable(string,string,string,?string=):bool $checker 输入、预期答案、程序输出，可选回填拒绝类别。
     * @return array{cases: list<array{input:string,output:string,sample:bool}>, report: array, additions?: array}
     */
    public function run(array $draft, array $existing, float $seconds, int $memoryMiB, callable $compile,
                        callable $progress, int $outputBytes = self::FILE_LIMIT, ?callable $checker = null,
                        bool $reportOnly = false, ?array $recovery = null): array
    {
        $outputBytes = min($outputBytes, self::OUTPUT_LIMIT);
        $build = static function (array $spec, string $label, array $target) use ($compile, $progress, $outputBytes): callable {
            if (trim($spec['code'] ?? '') === '' || !in_array($spec['lang'] ?? '', ['cpp', 'cpp23', 'py3'], true)) {
                throw new XmuTrialException("请为「{$label}」填写代码并选择支持的语言。", $target);
            }
            $progress("正在编译{$label}");
            $limit = in_array($target['source'], ['solution', 'trial'], true) ? $outputBytes : self::FILE_LIMIT;
            return $compile($spec, $label, $target, $limit);
        };
        $execute = static function (callable $program, string $step, string $input, array $args = [])
            use ($progress, $seconds, $memoryMiB): array {
            $progress($step);
            return $program($input, $args, $seconds, $memoryMiB);
        };

        $checkerTests = [];
        if (array_key_exists('checker', $draft)) {
            $checkerTests = self::checkerSpec($draft['checker'])['tests'];
            if (!$checker) {
                throw self::checkerError('草稿判题器未就绪，无法验题。', 'checker_failed');
            }
            $reportOnly = true;
            $judge = $checker;
            $checker = static function (string $input, string $expected, string $actual, ?string &$reason = null) use ($judge): bool {
                try {
                    return $judge($input, $expected, $actual, $reason);
                } catch (\DomainException) {
                    throw self::checkerError('草稿判题器运行失败或未返回有效判定。', 'checker_failed');
                }
            };
        }
        $compare = self::comparison($checker);
        // 每个阶段只保留一个作者程序，题目比较器始终在另一个独立隔离槽运行。
        $plans = $recovery ?? self::plans($draft, $existing);
        $rows = $cases = $seen = $retained = $reused = $generatorHashes = $reusedSeeds = [];
        $sampleNo = $secretNo = $addedBytes = $retainedBytes = 0;
        foreach ($plans as $plan) {
            $i = count($rows);
            $target = $plan['target'];
            $sample = $plan['sample'];
            $label = $sample ? '样例 ' . ++$sampleNo : '正式点 ' . ++$secretNo;
            $rows[] = compact('label', 'sample', 'target') + ['results' => []];
            if (isset($plan['load'])) {
                if (!$sample && isset($plan['inputDigest'])) {
                    $retained[$plan['inputDigest']] = $i;
                }
                $cases[] = ['load' => $plan['load'], 'sample' => $sample];
                continue;
            }
            $where = $label;
            if (isset($plan['seed'])) {
                $generator ??= $build($draft['generator'], '生成器', ['source' => 'generator']);
                $line = $plan['seed'];
                $args = $plan['args'];
                $where .= $args ? '（参数 ' . self::brief($line) . '）' : '（无参数）';
                $result = $execute($generator, "正在生成{$label}", $line . "\n", $args);
                if ($result['status'] === 'ole') {
                    $result['outputLimitBytes'] = self::FILE_LIMIT;
                }
                self::requireSuccess($result, "{$where}的生成器", ['source' => 'generator'], $rows[$i]);
                $input = $result['output'];
                $generatorHashes[] = $rows[$i]['inputHash'] = hash('sha256', $input);
            } else {
                $input = $plan['input'];
                if ($recovery && in_array($target['source'], ['seeds', 'generator'], true)) {
                    $rows[$i]['inputHash'] = hash('sha256', $input);
                }
            }
            self::checkFile($input, "{$label} 的输入", $target);
            if (preg_match('/^\s*$/uD', $input)) {
                throw new XmuTrialException("{$where}，输入不能为空。", $target);
            }
            $key = self::inputKey($input);
            if (isset($plan['seed'])) {
                // 生成器可以命中原题边界。只在逐字节相同时保留原正式点及其答案，手填点和重复参数仍报错。
                $old = $seen[$key] ?? ($retained ? $retained[md5($input)] ?? null : null);
                if ($old !== null && $rows[$old]['target']['source'] === 'keep'
                    && ($cases[$old]['input'] ?? $cases[$old]['load']()['input']) === $input) {
                    if (isset($reused[$key])) {
                        throw new XmuTrialException("{$where}，输入与另一组生成参数重复。", $target);
                    }
                    $reused[$key] = true;
                    if (isset($target['index'])) {
                        $reusedSeeds[] = $target['index'];
                    }
                    array_pop($rows);
                    --$secretNo;
                    continue;
                }
            }
            if (isset($seen[$key])) {
                $other = $rows[$seen[$key]];
                throw self::duplicate("{$where}，输入与{$other['label']} 重复。", $target, $other['target']);
            }
            $seen[$key] = count($cases);
            $output = $plan['output'] ?? null;
            if ($output !== null) {
                self::checkFile($output, "{$label} 的答案", ['field' => 'output'] + $target);
            }
            $bytes = strlen($input) + strlen($output ?? '');
            if (in_array($target['source'], ['keep', 'sample'], true)) {
                $retainedBytes += $bytes;
            } else {
                $addedBytes += $bytes;
                self::checkBatchSize($addedBytes, "加入{$label} 后", $target);
            }
            $cases[] = compact('input', 'output', 'sample');
        }
        unset($generator, $result, $plans, $plan, $input, $output);

        // 同一份程序复用一次隔离编译。先运行允许展示诊断的点，避免先前隐藏输入影响后续可见输出。
        $order = array_keys($cases);
        if ($draft['aiReview'] ?? false) {
            usort($order, static fn(int $a, int $b) =>
                ($rows[$a]['target']['source'] === 'keep') <=> ($rows[$b]['target']['source'] === 'keep'));
        }
        $bounds = null;
        if (trim($draft['validator']['code'] ?? '') !== '') {
            $spec = $draft['validator'];
            $validator = $build($spec, '校验器', ['source' => 'validator']);
            $probe = !empty($draft['verifyMaterials']) && !$recovery;
            if ($probe || (!empty($draft['aiReview']) && !empty($draft['invalidInputs']))) {
                // 在接触原题数据之前单独自测。非法输入不进入测试点或判题结果。
                foreach (['', ...array_column($draft['invalidInputs'] ?? [], 'input')] as $index => $input) {
                    $label = $index ? "非法样例 {$index}" : '空输入';
                    $result = $execute($validator, "正在检查校验器能否拒绝{$label}", $input);
                    $rejected = $result['status'] === 're' && ($result['exitCode'] ?? 0) > 0
                        && !($spec['lang'] === 'py3' && str_contains($result['detail'] ?? '', 'Traceback (most recent call last):'));
                    if ($probe) {
                        $rejectsEmpty = $rejected;
                        break;
                    }
                    if ($rejected) {
                        continue;
                    }
                    $accepted = $result['status'] === 'ok';
                    throw new XmuTrialException($accepted ? "校验器未拒绝{$label}。" : "校验器检查{$label}时运行失败。",
                        ['source' => 'validator'], ['kind' => $accepted ? 'invalid_accepted' : 'invalid_failed', 'invalidIndex' => $index]);
                }
            }
            $testlib = in_array($spec['lang'], ['cpp', 'cpp23'], true)
                && preg_match('/^\h*#\h*include\h*(?:"testlib\.h"|<testlib\.h>)/m', $spec['code']);
            if ($testlib && preg_match('/\bvalidator\s*\.\s*setTestOverviewLogFileName\s*\(\s*"stdout"\s*\)/', $spec['code'])) {
                $bounds = [];
            }
            foreach ($checkerTests as $i => $test) {
                $label = '判题器自测 ' . ($i + 1);
                if ($execute($validator, "正在校验{$label} 的输入", $test['input'])['status'] !== 'ok') {
                    throw self::checkerError("{$label} 的输入未通过校验器。");
                }
            }
            foreach (self::readCases($cases, $order) as $i => $case) {
                $label = $rows[$i]['label'];
                $rows[$i]['inputBytes'] = strlen($case['input']);
                $result = $execute($validator, "正在校验{$label}", $case['input']);
                if ($result['status'] === 're' && ($result['exitCode'] ?? 0) > 0) {
                    $target = $rows[$i]['target'];
                    $origin = match ($target['source']) {
                        'seeds' => "（生成参数第 {$target['index']} 行）",
                        'manual' => "（手填数据 {$target['index']}）",
                        default => '',
                    };
                    $detail = self::brief($result['detail'] ?? '');
                    $diagnostics = self::diagnostics('validator_rejected', $result, $rows[$i]);
                    if ($testlib && ($reason = self::validatorReason($case['input'], $result))) {
                        $diagnostics['validatorReason'] = $reason;
                    }
                    throw new XmuTrialException("{$label}{$origin} 的输入未通过校验器检查。"
                        . ($detail === '' ? '' : "\n{$detail}"), $target, $diagnostics);
                }
                self::requireSuccess($result, "{$label} 的校验器", ['source' => 'validator'], $rows[$i]);
                if ($bounds !== null && !$case['sample']) {
                    $bounds = self::mergeBounds($bounds, $result['output'], $spec['code']);
                }
            }
            unset($validator, $result, $case);
        }

        $programs = ['标程'];
        $largeAnswer = false;
        $solution = $build($draft['solution'] ?? [], '标程', ['source' => 'solution']);
        if ($checkerTests) {
            self::testChecker($checkerTests, $checker, $solution, $execute, $progress, $outputBytes);
        }
        foreach (self::readCases($cases, $order) as $i => $case) {
            $label = $rows[$i]['label'];
            $rows[$i]['inputBytes'] = strlen($case['input']);
            if (isset($cases[$i]['load'])) {
                $retainedBytes += strlen($case['input']) + strlen($case['output']);
            }
            if ($seen && isset($cases[$i]['load'])) {
                $duplicate = $seen[self::inputKey($case['input'])] ?? null;
                if ($duplicate !== null) {
                    throw self::duplicate("{$rows[$duplicate]['label']}，输入与{$label} 重复。", $rows[$duplicate]['target']);
                }
            }
            $result = $execute($solution, "正在用标程核对{$label}", $case['input']);
            if ($result['status'] === 'ok' && strlen($result['output']) > $outputBytes) {
                $result['status'] = 'ole';
            }
            if ($result['status'] === 'ole') {
                $result['outputLimitBytes'] = $outputBytes;
            }
            self::requireSuccess($result, "{$label} 的标程", ['source' => 'solution'], $rows[$i]);
            $answer = $result['output'];
            self::checkFile($answer, "{$label} 的标程输出", ['source' => 'solution'], self::OUTPUT_LIMIT);
            if ($case['output'] === null) {
                $addedBytes += strlen($answer);
                self::checkBatchSize($addedBytes, "生成{$label} 的答案后", $rows[$i]['target']);
                $largeAnswer = $largeAnswer || strlen($answer) > self::FILE_LIMIT;
                $case['output'] = $cases[$i]['output'] = $answer;
            } elseif ($checkerTests && $answer !== $case['output'] && !$checker($case['input'], $answer, $case['output'])) {
                throw self::checkerError("草稿判题器拒绝了{$label} 的已有答案。");
            }
            $rows[$i]['input'] = self::excerpt($case['input']);
            $rows[$i]['output'] = self::excerpt($case['output']);
            if (!$compare($case, $result)) {
                $cell = self::cell($result, 'WA', $case['output'], $checker !== null);
                $rows[$i]['results'][] = $cell;
                $message = $checker ? "{$label} 的标程输出未通过题目比较器。" : "{$label} 的答案与标程输出不一致。\n" . $cell['difference'];
                // 只展示出错点及有限预览。此时尚未验证整套数据，不能下载或应用。
                return ['cases' => [], 'report' => [
                    'passed' => false, 'issues' => [], 'programs' => $programs, 'expected' => ['AC'],
                    'message' => $message, 'rows' => [$rows[$i]], 'target' => ['field' => 'output'] + $rows[$i]['target'],
                ]];
            }
            $rows[$i]['results'][] = self::cell($result, 'AC');
        }
        unset($solution, $result, $answer, $case);

        $issues = $misses = [];
        $correction = $missedTarget = null;
        $expectations = ['AC'];
        foreach ($draft['trials'] ?? [] as $trial) {
            $expected = strtoupper($trial['expected'] ?? '');
            $name = '对拍程序 ' . count($programs);
            $target = ['source' => 'trial', 'index' => count($programs)];
            if (!in_array($expected, ['AC', 'WA', 'TLE'], true)) {
                throw new XmuTrialException("请为{$name} 选择预期结果。", $target);
            }
            $programs[] = "{$name}（预期 {$expected}）";
            $expectations[] = $expected;
            $program = $build($trial, $name, $target);
            $firstFailure = null;
            $allOfficialPassed = true;
            $hit = false;
            foreach (self::readCases($cases, $order) as $i => $case) {
                $label = $rows[$i]['label'];
                $result = $execute($program, "正在用{$name} 检查{$label}", $case['input']);
                $verdict = self::verdict($result, $case, $outputBytes, $compare);
                $rows[$i]['results'][] = self::cell($result, $verdict, $case['output'], $checker !== null);
                if ($verdict !== 'AC') {
                    if ($firstFailure === null || $i < $firstFailure) {
                        $firstFailure = $i;
                    }
                    if (!$case['sample']) {
                        $allOfficialPassed = false;
                    }
                }
                if (!$case['sample'] && $verdict === $expected) {
                    $hit = true;
                }
            }
            unset($program, $result, $case);
            if ($expected === 'AC' && $firstFailure !== null) {
                $failed = $rows[$firstFailure];
                $verdict = $failed['results'][$target['index']]['verdict'];
                $issues[] = "{$name} 预期全部通过，{$failed['label']} 得到 {$verdict}。";
                $correction ??= $target;
            } elseif ($expected !== 'AC' && !$hit && !$recovery && ($draft['originalReview'] ?? false) !== true) {
                // 错解必须在草稿正式点上命中。另跑原题数据时只记录错解结果。
                $misses[] = "{$name} 未在任何正式点得到预期的 {$expected}。";
                $missedTarget ??= $allOfficialPassed ? ['source' => 'data', 'trialIndex' => $target['index']] : $target;
            }
        }
        // 先核对正解冲突，再决定能否补点，程序顺序仍与结果矩阵一致。
        $issues = array_merge($issues, $misses);
        $correction ??= $missedTarget;
        $report = ['passed' => !$issues, 'issues' => $issues, 'programs' => $programs, 'expected' => $expectations, 'rows' => $rows];
        if (!empty($draft['verifyMaterials'])) {
            $report['rejectsEmpty'] = $rejectsEmpty ?? false;
            $report['reusedSeeds'] = $reusedSeeds;
        }
        if ($generatorHashes && ($draft['aiReview'] ?? false)) {
            $report['generatorHashes'] = $generatorHashes;
        }
        if ($bounds) {
            $report['bounds'] = ['variables' => count($bounds), 'min' => array_sum(array_column($bounds, 'min')),
                'max' => array_sum(array_column($bounds, 'max'))];
        }
        if ($correction) {
            $report['target'] = $correction;
        }
        if (!$reportOnly && ($largeAnswer || $retainedBytes + $addedBytes > self::PACKAGE_LIMIT)) {
            $reportOnly = $report['incremental'] = true;
        }
        $verified = ['cases' => $reportOnly ? [] : $cases, 'report' => $report];
        if ($reportOnly && !$issues && !$checkerTests && empty($draft['aiReview'])) {
            // 只保留本轮新增正式点的完整字节。原题文件仍逐点加载，不缓存到报告里。
            foreach ($rows as $i => $row) {
                if (!$row['sample'] && $row['target']['source'] !== 'keep') {
                    $verified['additions'][$i] = $cases[$i];
                }
            }
        }
        return $verified;
    }

    /** 仅恢复旧报告的增量。输入有完整摘要，答案有截断或空值歧义时留给标程重建。 */
    public static function recover(array $draft, array $rows, callable $generate): array
    {
        $plans = $cases = [];
        foreach (self::plans($draft, []) as $plan) {
            $target = $plan['target'];
            $plans[$target['source']][$target['index'] ?? 0] = $plan;
        }
        foreach ($rows as $i => $row) {
            $target = $row['target'];
            $source = $target['source'];
            $index = $target['index'] ?? 0;
            $plan = $plans[$source][$index] ?? null;
            if (!$plan || $plan['sample'] || $plan['target'] !== $target) {
                throw new \DomainException('新增正式点与草稿不一致。');
            }
            unset($plans[$source][$index]);
            $input = $plan['input'] ?? $row['input'];
            if (isset($plan['seed']) && hash('sha256', $input) !== $row['inputHash']) {
                $result = $generate($plan['seed'], $plan['args']);
                self::requireSuccess($result, '生成器', ['source' => 'generator'], $row);
                $input = $result['output'];
            }
            $output = $plan['output'] ?? null;
            if ($output === null && $row['output'] !== '（空）' && strlen($row['output']) <= 640
                && !str_ends_with($row['output'], '…')) {
                $output = $row['output'];
            }
            if (strlen($input) !== $row['inputBytes'] || self::excerpt($input) !== $row['input']
                || (isset($plan['seed']) && hash('sha256', $input) !== $row['inputHash'])
                || ($output !== null && self::excerpt($output) !== $row['output'])) {
                throw new \DomainException('新增正式点与原报告不一致。');
            }
            $cases[$i] = compact('input', 'output', 'target') + ['sample' => false];
        }
        return $cases;
    }

    /** 仅汇总 testlib 具名范围。任一正式点缺失或混入其他输出时，整题不显示统计。 */
    private static function mergeBounds(array $bounds, string $log, string $code): ?array
    {
        if ($log === '' || strlen($log) > 4096 || !str_ends_with($log, "\n")) {
            return null;
        }
        $seen = [];
        foreach (explode("\n", substr($log, 0, -1)) as $line) {
            if (!preg_match('/^"([A-Za-z_]{1,32})":( min-value-hit)?( max-value-hit)?$/D', $line, $match, PREG_UNMATCHED_AS_NULL)) {
                return null;
            }
            $name = $match[1];
            if (isset($seen[$name]) || (!isset($bounds[$name]) && (count($bounds) >= 64 || !str_contains($code, '"' . $name . '"')))) {
                return null;
            }
            $seen[$name] = true;
            $bounds[$name] = [
                'min' => !empty($bounds[$name]['min']) || $match[2] !== null,
                'max' => !empty($bounds[$name]['max']) || $match[3] !== null,
            ];
        }
        return $bounds;
    }

    /** 大题沿用的数据每次只读一组，内存占用不随整题文件大小增长。 */
    private static function readCases(array $cases, array $order): \Generator
    {
        foreach ($order as $index) {
            $case = $cases[$index];
            yield $index => isset($case['load']) ? ['sample' => $case['sample']] + $case['load']() : $case;
        }
    }

    private static function duplicate(string $message, array $target, array $other = []): XmuTrialException
    {
        // 生成器排在手填点之后。保留原表单定位，另记可供本机核对的手填序号。
        $manual = $target['source'] === 'manual' ? $target : $other;
        $details = ($manual['source'] ?? '') === 'manual' ? ['duplicateManualIndex' => $manual['index']] : [];
        return new XmuTrialException($message, $target, $details);
    }

    /** 在排队前检查已知输入，生成器的实际输出仍由隔离验题再次核对。 */
    public static function validatePlan(array $draft, array $existing): void
    {
        $seen = [];
        $sample = $test = 0;
        foreach (self::plans($draft, $existing) as $plan) {
            $label = $plan['sample'] ? '样例 ' . ++$sample : '正式点 ' . ++$test;
            if (isset($plan['seed']) || isset($plan['load'])) {
                continue;
            }
            self::checkFile($plan['input'], "{$label} 的输入", $plan['target']);
            if (preg_match('/^\s*$/uD', $plan['input'])) {
                throw new XmuTrialException("{$label} 的输入不能为空。", $plan['target']);
            }
            $key = self::inputKey($plan['input']);
            if (isset($seen[$key])) {
                throw self::duplicate("{$label} 的输入与{$seen[$key]} 重复。请检查手填数据或调整沿用范围。", $plan['target']);
            }
            $seen[$key] = $label;
        }
    }

    private static function plans(array $draft, array $existing): array
    {
        // 样例优先排序前记录来源，手填序号与样例或正式点的最终编号可能不同。
        $plans = [];
        $sample = 0;
        foreach ($existing as $case) {
            $case['target'] = $case['sample'] ? ['source' => 'sample', 'index' => $case['sampleNumber'] ?? ++$sample, 'field' => 'input']
                : ['source' => 'keep'];
            $plans[] = $case;
        }
        foreach ($draft['manual'] ?? [] as $i => $case) {
            $input = str_replace(["\r\n", "\r"], "\n", $case['input']);
            $plans[] = [
                'input' => str_ends_with($input, "\n") ? $input : $input . "\n",
                'output' => ($case['output'] ?? '') === '' ? null : $case['output'],
                'sample' => $case['sample'],
                'target' => ['source' => 'manual', 'index' => $i + 1, 'field' => 'input'],
            ];
        }
        $seeds = $draft['seeds'] ?? '';
        self::checkFile($seeds, '生成器参数', ['source' => 'seeds']);
        $seeds = str_replace(["\r\n", "\r"], "\n", $seeds);
        $generate = trim($draft['generator']['code'] ?? '') !== '';
        $group = 0;
        // 按物理行定位，空行不生成数据。避免将数 MiB 的换行一次展开为数组。
        for ($offset = 0, $number = 1; $offset < strlen($seeds); ++$number) {
            $blank = strspn($seeds, "\n", $offset);
            $offset += $blank;
            $number += $blank;
            $line = substr($seeds, $offset, strcspn($seeds, "\n", $offset));
            $offset += strlen($line) + 1;
            if (!preg_match('/\S/u', $line)) {
                continue;
            }
            if (!$generate) {
                throw new XmuTrialException('请填写生成器代码或清空生成器参数。', ['source' => 'generator']);
            }
            $target = ['source' => 'seeds', 'index' => $number];
            if (++$group > 100) {
                throw new XmuTrialException('生成器参数不能超过 100 组。', $target);
            }
            $args = preg_split('/\s+/u', $line, 101, PREG_SPLIT_NO_EMPTY);
            if (count($args) > 100) {
                throw new XmuTrialException("生成器第 {$group} 组参数超过 100 项。", $target);
            }
            foreach ($args as $arg) {
                if (mb_strlen($arg, 'UTF-8') > 1024) {
                    throw new XmuTrialException("生成器第 {$group} 组中有参数超过 1024 个字符。", $target);
                }
            }
            $plans[] = ['seed' => $line, 'args' => $args, 'sample' => false, 'target' => $target];
        }
        if ($generate && !$group) {
            $plans[] = ['seed' => '', 'args' => [], 'sample' => false, 'target' => ['source' => 'generator']];
        }
        $limit = isset($existing[0]['load']) ? max(100, count($existing)) : 100;
        if (count($plans) > $limit) {
            throw new XmuTrialException("样例与正式测试点合计不能超过 {$limit} 组。", $plans[$limit]['target']);
        }
        if (!in_array(false, array_column($plans, 'sample'), true) && !($plans && ($draft['originalReview'] ?? false) === true)) {
            throw new XmuTrialException('请至少提供一个正式测试点。', ['source' => 'data']);
        }
        usort($plans, static fn(array $a, array $b) => $b['sample'] <=> $a['sample']);
        return $plans;
    }

    private static function checkBatchSize(int $bytes, string $stage, array $target): void
    {
        if ($bytes > self::GENERATED_LIMIT) {
            throw new XmuTrialException("{$stage}，新增数据总计超过 " . self::sizeLabel(self::GENERATED_LIMIT) . '。', $target,
                ['batchLimitBytes' => self::GENERATED_LIMIT]);
        }
    }

    private static function checkFile(string $text, string $label, array $target, int $limit = self::FILE_LIMIT): void
    {
        if (strlen($text) > $limit) {
            throw new XmuTrialException("{$label}超过单文件上限 " . self::sizeLabel($limit) . '。', $target);
        }
        if (!mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")) {
            throw new XmuTrialException("{$label}必须是无空字符的 UTF-8 文本。", $target);
        }
    }

    private static function tokens(string $text): string
    {
        return trim(preg_replace('/[\x09-\x0d ]+/', ' ', $text), ' ');
    }

    public static function inputKey(string $input): string
    {
        return hash('sha256', self::tokens($input));
    }

    /** 与 same 共用分词和大小写规则，避免展开数百万项的数组。 */
    private static function difference(string $expected, string $actual): array
    {
        $left = self::tokens($expected);
        $right = self::tokens($actual);
        $limit = min(strlen($left), strlen($right));
        $offset = 0;
        while ($offset + 8192 <= $limit && strcasecmp(substr($left, $offset, 8192), substr($right, $offset, 8192)) === 0) {
            $offset += 8192;
        }
        while ($offset < $limit && strcasecmp($left[$offset], $right[$offset]) === 0) {
            ++$offset;
        }
        $prefix = substr($left, 0, $offset);
        $number = substr_count($prefix, ' ') + 1;
        $space = strrpos($prefix, ' ');
        $start = $space === false ? 0 : $space + 1;
        if ($offset === $limit && (($left[$offset] ?? '') === ' ' || ($right[$offset] ?? '') === ' ')) {
            ++$number;
            $start = $offset + 1;
        }
        $show = static function (string $text) use ($start, $offset): string {
            if (!isset($text[$start])) {
                return '（已结束）';
            }
            $from = max($start, $offset - 32);
            while ($from > $start && (ord($text[$from]) & 0xc0) === 0x80) {
                --$from;
            }
            return ($from > $start ? '…' : '') . self::brief(substr($text, $from, min(512, strcspn($text, ' ', $from))));
        };
        return ['diffToken' => $number, 'difference' => "第 {$number} 项，预期 " . $show($left) . '，实际 ' . $show($right)];
    }

    private static function same(string $a, string $b): bool
    {
        // 默认比较器忽略 ASCII 大小写和空白差异，保留分词边界，不做浮点近似。
        return $a === $b || strcasecmp(self::tokens($a), self::tokens($b)) === 0;
    }

    private static function verdict(array &$result, array $case, int $outputBytes, callable $compare): string
    {
        if ($result['status'] !== 'ok') {
            return strtoupper($result['status']);
        }
        $output = $result['output'];
        if (strlen($output) > $outputBytes) {
            return 'OLE';
        }
        if (!mb_check_encoding($output, 'UTF-8') || str_contains($output, "\0")) {
            return 'RE';
        }
        return $compare($case, $result) ? 'AC' : 'WA';
    }

    private static function brief(string $text): string
    {
        $prefix = mb_scrub(substr($text, 0, 512), 'UTF-8');
        return mb_strimwidth(trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $prefix)), 0, 160, '…', 'UTF-8');
    }

    public static function excerpt(string $text): string
    {
        return $text === '' ? '（空）' : (strlen($text) <= 640 ? $text : mb_strcut($text, 0, 640, 'UTF-8') . '…');
    }

    /** 仅识别 testlib 的单行报错。错误中的变量、数值和行号留在本机。 */
    private static function validatorReason(string $input, array $result): ?string
    {
        if ($result['exitCode'] !== 3
            || !preg_match('/^FAIL ([^\r\n]+) \(stdin, line [1-9]\d*\)$/D', $result['detail'] ?? '', $match)) {
            return null;
        }
        $reason = $match[1];
        if ($reason === 'Expected EOLN') {
            return match (true) {
                str_contains($input, "\r\n") => 'crlf',
                !str_ends_with($input, "\n") => 'missing_final_newline',
                preg_match('/[ \t]\n/', $input) === 1 => 'whitespace',
                default => 'format',
            };
        }
        return match (true) {
            $reason === 'Unexpected white-space - token expected',
            str_starts_with($reason, 'Unexpected character ') && str_ends_with($reason, ", but ' ' expected") => 'whitespace',
            preg_match('/^(?:Integer|Unsigned integer|Double|Strict double) .+ violates the range \[.+\]$/D', $reason) === 1 => 'range',
            $reason === 'Expected EOF', $reason === 'Expected line',
            preg_match('/^Expected (?:unsigned integer|integer|int32|double|strict double), but ".+" found$/D', $reason) === 1 => 'format',
            default => null,
        };
    }

    private static function diagnostics(string $kind, array $result, array $row): array
    {
        $info = ['kind' => $kind, 'label' => $row['label'], 'caseSource' => $row['target']['source']];
        if (isset($row['target']['index'])) {
            $info['caseIndex'] = $row['target']['index'];
        }
        return $info + array_intersect_key($row, ['inputBytes' => true])
            + array_intersect_key($result, array_flip(['ms', 'kb', 'timeout', 'wallMs', 'exitCode', 'outputLimitBytes']));
    }

    public static function sizeLabel(int $bytes): string
    {
        return match (true) {
            $bytes % 1048576 === 0 => intdiv($bytes, 1048576) . ' MiB',
            $bytes % 1024 === 0 => intdiv($bytes, 1024) . ' KiB',
            default => $bytes . ' 字节',
        };
    }

    private static function requireSuccess(array $result, string $where, array $target, array $row): void
    {
        if ($result['status'] !== 'ok') {
            $reason = match ($result['status']) {
                'tle' => '运行超时',
                'ole' => '超出输出限制 ' . self::sizeLabel($result['outputLimitBytes'] ?? self::FILE_LIMIT),
                default => '运行失败',
            };
            $detail = self::brief($result['detail'] ?? '');
            throw new XmuTrialException($where . $reason . ($detail === '' ? '。' : "，{$detail}"), $target,
                self::diagnostics(strtoupper($result['status']), $result, $row));
        }
    }

    private static function cell(array $result, string $verdict, string $answer = '', bool $custom = false): array
    {
        $cell = ['verdict' => $verdict, 'ms' => $result['ms'], 'kb' => $result['kb']];
        if ($verdict === 'WA') {
            $cell += $custom ? ['difference' => '题目比较器判定为 WA。'] : self::difference($answer, $result['output']);
            if ($custom && isset($result['checkerReason'])) {
                $cell['checkerReason'] = $result['checkerReason'];
            }
            $cell['detail'] = self::excerpt($result['output']);
        } elseif ($verdict !== 'AC' && ($result['detail'] ?? '') !== '') {
            $cell['detail'] = self::brief($result['detail']);
        }
        return $cell + array_intersect_key($result, ['timeout' => true, 'wallMs' => true]);
    }
}
