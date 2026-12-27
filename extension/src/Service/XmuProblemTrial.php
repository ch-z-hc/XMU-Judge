<?php declare(strict_types=1);

namespace App\Service;

use DomainException;

/** 普通 pass-fail 题的试判。编译、隔离运行和取消检查由调用方提供。 */
final class XmuProblemTrial
{
    private const FILE_LIMIT = 8 * 1024 * 1024;
    private const TOTAL_LIMIT = 32 * 1024 * 1024;

    /**
     * @param callable(array, string): callable(string, array, float, int): array $compile
     * @param callable(string): void $progress
     * @return array{cases: list<array{input:string,output:string,sample:bool}>, report: array}
     */
    public function run(array $draft, array $existing, float $seconds, int $memoryMiB, callable $compile,
                        callable $progress, int $outputBytes = self::FILE_LIMIT): array
    {
        $build = static function (array $spec, string $label) use ($compile, $progress): callable {
            if (trim($spec['code'] ?? '') === '' || !in_array($spec['lang'] ?? '', ['cpp', 'cpp23', 'py3'], true)) {
                throw new DomainException("请为「{$label}」填写代码并选择支持的语言。");
            }
            $progress("正在编译{$label}");
            return $compile($spec, $label);
        };
        $execute = static function (callable $program, string $step, string $input, array $args = [])
            use ($progress, $seconds, $memoryMiB): array {
            $progress($step);
            return $program($input, $args, $seconds, $memoryMiB);
        };

        // 每个阶段只保留一个运行器，避免同时占用多个隔离槽。
        $plans = self::plans($draft, $existing);
        $rows = $cases = $seen = [];
        $sampleNo = $secretNo = $total = 0;
        foreach ($plans as $plan) {
            $sample = $plan['sample'];
            $label = $sample ? '样例 ' . ++$sampleNo : '正式点 ' . ++$secretNo;
            $where = $label;
            if (isset($plan['seed'])) {
                $generator ??= $build($draft['generator'], '生成器');
                $line = $plan['seed'];
                $args = $plan['args'];
                $where .= $args ? '（参数 ' . self::brief($line) . '）' : '（无参数）';
                $result = $execute($generator, "正在生成{$label}", $line . "\n", $args);
                self::requireSuccess($result, "{$where}的生成器");
                $input = $result['output'];
            } else {
                $input = $plan['input'];
            }
            self::checkFile($input, "{$label} 的输入");
            if (preg_match('/^\s*$/uD', $input)) {
                throw new DomainException("{$where}，输入不能为空。");
            }
            $key = hash('sha256', self::tokens($input));
            if (isset($seen[$key])) {
                throw new DomainException("{$where}，输入与{$seen[$key]} 重复。");
            }
            $seen[$key] = $label;
            $output = $plan['output'] ?? null;
            if ($output !== null) {
                self::checkFile($output, "{$label} 的答案");
            }
            $total += strlen($input) + strlen($output ?? '');
            if ($total > self::TOTAL_LIMIT) {
                throw new DomainException("加入{$label} 后，测试数据总计超过 32 MiB。");
            }
            $cases[] = compact('input', 'output', 'sample');
            $rows[] = ['label' => $label, 'sample' => $sample, 'results' => []];
        }
        unset($generator, $result, $plans);

        if (trim($draft['validator']['code'] ?? '') !== '') {
            $validator = $build($draft['validator'], '校验器');
            foreach ($cases as $i => $case) {
                $label = $rows[$i]['label'];
                $result = $execute($validator, "正在校验{$label}", $case['input']);
                self::requireSuccess($result, "{$label} 的校验器");
            }
            unset($validator, $result);
        }

        $programs = ['标程'];
        $solution = $build($draft['solution'] ?? [], '标程');
        foreach ($cases as $i => $case) {
            $label = $rows[$i]['label'];
            $result = $execute($solution, "正在用标程核对{$label}", $case['input']);
            self::requireSuccess($result, "{$label} 的标程");
            $answer = $result['output'];
            self::checkFile($answer, "{$label} 的标程输出");
            if (strlen($answer) > $outputBytes) {
                throw new DomainException("{$label} 的标程超出题目输出限制。");
            }
            if ($case['output'] === null) {
                $total += strlen($answer);
                if ($total > self::TOTAL_LIMIT) {
                    throw new DomainException("生成{$label} 的答案后，测试数据总计超过 32 MiB。");
                }
                $cases[$i]['output'] = $answer;
            } elseif (!self::same($answer, $case['output'])) {
                throw new DomainException("{$label} 的答案与标程输出不一致。\n预期 " . self::excerpt($case['output'])
                    . "\n实际 " . self::excerpt($answer));
            }
            $rows[$i]['results'][] = self::cell($result, 'AC');
        }
        unset($solution, $result, $answer);

        $issues = [];
        foreach ($draft['trials'] ?? [] as $trial) {
            $expected = strtoupper($trial['expected'] ?? '');
            $name = '对拍程序 ' . count($programs);
            if (!in_array($expected, ['AC', 'WA', 'TLE'], true)) {
                throw new DomainException("请为{$name} 选择预期结果。");
            }
            $programs[] = "{$name}（预期 {$expected}）";
            $program = $build($trial, $name);
            $firstFailure = null;
            $hit = false;
            foreach ($cases as $i => $case) {
                $label = $rows[$i]['label'];
                $result = $execute($program, "正在用{$name} 检查{$label}", $case['input']);
                $verdict = self::verdict($result, $case['output'], $outputBytes);
                $rows[$i]['results'][] = self::cell($result, $verdict);
                if ($verdict !== 'AC') {
                    $firstFailure ??= "{$label} 得到 {$verdict}";
                }
                if (!$case['sample'] && $verdict === $expected) {
                    $hit = true;
                }
            }
            unset($program, $result);
            if ($expected === 'AC' && $firstFailure !== null) {
                $issues[] = "{$name} 预期全部通过，{$firstFailure}。";
            } elseif ($expected !== 'AC' && !$hit) {
                $issues[] = "{$name} 未在任何正式点得到预期的 {$expected}。";
            }
        }
        $report = ['passed' => !$issues, 'issues' => $issues, 'programs' => $programs, 'rows' => $rows];
        return compact('cases', 'report');
    }

    private static function plans(array $draft, array $existing): array
    {
        // 已有输入和答案原样核对，只有手填数据需要处理浏览器的换行。
        $plans = $existing;
        foreach ($draft['manual'] ?? [] as $case) {
            $input = str_replace(["\r\n", "\r"], "\n", $case['input']);
            $plans[] = [
                'input' => str_ends_with($input, "\n") ? $input : $input . "\n",
                'output' => ($case['output'] ?? '') === '' ? null : $case['output'],
                'sample' => $case['sample'],
            ];
        }
        $seeds = $draft['seeds'] ?? '';
        self::checkFile($seeds, '生成器参数');
        $generate = trim($draft['generator']['code'] ?? '') !== '';
        $group = 0;
        // 逐行检查，整批参数合法后再编译。拆分时保留原行作为标准输入。
        for ($line = strtok($seeds, "\r\n"); $line !== false; $line = strtok("\r\n")) {
            if (!preg_match('/\S/u', $line)) {
                continue;
            }
            if (!$generate) {
                throw new DomainException('请填写生成器代码或清空生成器参数。');
            }
            if (++$group > 100) {
                throw new DomainException('生成器参数不能超过 100 组。');
            }
            $args = preg_split('/\s+/u', $line, 101, PREG_SPLIT_NO_EMPTY);
            if (count($args) > 100) {
                throw new DomainException("生成器第 {$group} 组参数超过 100 项。");
            }
            foreach ($args as $arg) {
                if (mb_strlen($arg, 'UTF-8') > 1024) {
                    throw new DomainException("生成器第 {$group} 组中有参数超过 1024 个字符。");
                }
            }
            $plans[] = ['seed' => $line, 'args' => $args, 'sample' => false];
        }
        if ($generate && !$group) {
            $plans[] = ['seed' => '', 'args' => [], 'sample' => false];
        }
        if (count($plans) > 100) {
            throw new DomainException('样例与正式测试点合计不能超过 100 组。');
        }
        if (!in_array(false, array_column($plans, 'sample'), true)) {
            throw new DomainException('请至少提供一个正式测试点。');
        }
        usort($plans, static fn(array $a, array $b) => $b['sample'] <=> $a['sample']);
        return $plans;
    }

    private static function checkFile(string $text, string $label): void
    {
        if (strlen($text) > self::FILE_LIMIT) {
            throw new DomainException("{$label}超过单文件上限 8 MiB。");
        }
        if (!mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")) {
            throw new DomainException("{$label}必须是无空字符的 UTF-8 文本。");
        }
    }

    private static function tokens(string $text): string
    {
        return trim(preg_replace('/[\x09-\x0d ]+/', ' ', $text), ' ');
    }

    private static function same(string $a, string $b): bool
    {
        // 默认比较器忽略 ASCII 大小写和空白差异，保留分词边界，不做浮点近似。
        return $a === $b || strcasecmp(self::tokens($a), self::tokens($b)) === 0;
    }

    private static function verdict(array $result, string $answer, int $outputBytes): string
    {
        if ($result['status'] !== 'ok') {
            return strtoupper($result['status']);
        }
        $output = $result['output'];
        if (strlen($output) > min($outputBytes, self::FILE_LIMIT)) {
            return 'OLE';
        }
        if (!mb_check_encoding($output, 'UTF-8') || str_contains($output, "\0")) {
            return 'RE';
        }
        return self::same($output, $answer) ? 'AC' : 'WA';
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

    private static function requireSuccess(array $result, string $where): void
    {
        if ($result['status'] !== 'ok') {
            $reason = match ($result['status']) {
                'tle' => '运行超时',
                'ole' => '输出超限',
                default => '运行失败',
            };
            $detail = self::brief($result['detail'] ?? '');
            throw new DomainException($where . $reason . ($detail === '' ? '。' : "，{$detail}"));
        }
    }

    private static function cell(array $result, string $verdict): array
    {
        $cell = ['verdict' => $verdict, 'ms' => $result['ms'], 'kb' => $result['kb']];
        if ($verdict === 'WA') {
            $cell['detail'] = self::excerpt($result['output']);
        } elseif ($verdict !== 'AC' && ($result['detail'] ?? '') !== '') {
            $cell['detail'] = self::brief($result['detail']);
        }
        return $cell;
    }
}
