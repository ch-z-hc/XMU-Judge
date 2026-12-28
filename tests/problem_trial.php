<?php declare(strict_types=1);

use App\Service\{XmuBuildFiles, XmuBuildJobs, XmuProblemReview, XmuProblemTrial, XmuReviewEvidence, XmuTrialException};

require_once __DIR__ . '/../extension/src/Service/XmuBuildJobs.php';
require_once __DIR__ . '/../extension/src/Service/XmuProblemArchive.php';
require_once __DIR__ . '/../extension/src/Service/XmuProblemReview.php';
require_once __DIR__ . '/../extension/src/Service/XmuReviewEvidence.php';
require_once __DIR__ . '/../extension/src/Service/XmuBuildFiles.php';
require_once __DIR__ . '/../extension/src/Service/XmuTrialException.php';
require_once __DIR__ . '/../extension/src/Service/XmuProblemTrial.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $run, string $reason, ?array $target = null): DomainException
{
    try {
        $run();
    } catch (DomainException $e) {
        check(str_contains($e->getMessage(), $reason), "缺少失败原因或位置，预期包含「{$reason}」");
        check(strlen($e->getMessage()) < 1024 && mb_check_encoding($e->getMessage(), 'UTF-8'), '错误摘要过长或编码无效');
        if ($target) {
            check($e instanceof XmuTrialException && $e->target == $target, "未定位到原始字段「{$reason}」");
        }
        return $e;
    }
    throw new RuntimeException("未拒绝「{$reason}」");
}

function program(string $code, string $expected = 'ac'): array
{
    return ['lang' => 'py3', 'code' => $code, 'expected' => $expected];
}

function point(string $input, bool $sample = false, string $output = ''): array
{
    return compact('input', 'output', 'sample');
}

// 使用模拟运行器，默认回显输入。测试过程不执行任何用户程序。
function trial(array $draft, array $existing = [], array $runs = [], ?callable $progress = null, int $limit = 8388608,
               ?callable $checker = null, bool $reportOnly = false): array
{
    $draft += ['solution' => ['lang' => 'cpp', 'code' => 'echo']];
    $compile = static function (array $spec, string $label, array $target) use ($runs): callable {
        if ($spec['code'] === 'compile-error') {
            throw new XmuTrialException("{$label} 编译失败", $target);
        }
        $mock = $runs[$spec['code']] ?? static fn(string $input) => $input;
        return static function (string $input, array $args, float $seconds, int $memory) use ($mock): array {
            check($seconds === 1.25 && $memory === 256, '时空限制未传给运行器');
            $result = $mock($input, $args);
            return (is_string($result) ? ['output' => $result] : $result)
                + ['status' => 'ok', 'output' => '', 'ms' => 8, 'kb' => 1024, 'detail' => ''];
        };
    };
    return (new XmuProblemTrial())->run($draft, $existing, 1.25, 256, $compile, $progress ?? static fn() => null, $limit,
        $checker, $reportOnly);
}

function mismatch(array $result, string $reason, ?array $target = null): array
{
    $report = $result['report'];
    check(!$result['cases'] && !$report['passed'] && str_contains($report['message'], $reason), "标程应停止并报告「{$reason}」");
    check(count($report['rows']) === 1 && $report['rows'][0]['results'][0]['verdict'] === 'WA', '未保留标程失败的测试点');
    if ($target) {
        check($report['target'] == $target, '标程与答案不一致时未定位到原始字段');
    }
    return $report;
}

// 私有提交复用原题判定，但不能把验题的输入输出预览、差异或运行日志返回给提交者。
$limits = ['timelimit' => 1.25, 'memlimit' => 262144, 'outputlimit' => 1];
$private = [point("sample\n", true, 'Yes'), ['sample' => false, 'load' => static fn() => point('hidden-in', false, 'hidden-answer')]];
$judge = static function (array $run, ?callable $checker = null) use ($private, $limits): array {
    return XmuProblemTrial::submission($private, $limits,
        static function (string $input, array $args, float $seconds, int $memory) use ($run): array {
            check(!$args && $seconds === 1.25 && $memory === 256, '私有提交未采用题目限制');
            return ($input === "sample\n" ? ['output' => " YES\t\n"] : $run)
                + ['status' => 'ok', 'ms' => 7, 'kb' => 2048, 'detail' => 'hidden-stderr'];
        }, $checker, static fn() => null);
};
$accepted = $judge(['output' => "HIDDEN-ANSWER\n"]);
check($accepted === ['result' => 'correct', 'cases' => [
    ['ranknumber' => 1, 'runtime' => 0.007, 'memory' => 2048, 'runresult' => 'correct'],
    ['ranknumber' => 2, 'runtime' => 0.007, 'memory' => 2048, 'runresult' => 'correct'],
]], '私有提交未核对全部题目数据或返回了多余信息');
foreach (['wrong-answer' => ['output' => 'hidden-wrong'], 'timelimit' => ['status' => 'tle'],
          'run-error' => ['status' => 're'], 'output-limit' => ['output' => str_repeat('x', 1025)]] as $expected => $run) {
    $judged = $judge($run);
    check($judged['result'] === $expected && $judged['cases'][1]['runresult'] === $expected
        && !str_contains(serialize($judged), 'hidden'), '私有提交判定或数据保护错误');
}
$strict = $judge(['output' => 'hidden-answer'], static fn($input, $answer, $actual) => $answer === $actual);
check($strict['result'] === 'wrong-answer' && array_column($strict['cases'], 'runresult') === ['wrong-answer', 'correct'],
    '未沿用已绑定的比较器或错误忽略先前失败');
$never = static fn() => throw new RuntimeException('无正式数据或答案缺失时不应执行代码');
rejects(fn() => XmuProblemTrial::submission([$private[0]], $limits, $never, null, $never), '正式数据');
rejects(fn() => XmuProblemTrial::submission([['sample' => false, 'input' => 'x']], $limits, $never, null, static fn() => null),
    '测试数据不完整');

$draft = [
    'generator' => program('generate'), 'validator' => program('validate'),
    'seeds' => " \r\n 1\tab; | \$x  \r\n\n0",
    'manual' => [point("a\r\nb"), point('Sample', true, "\tSAMPLE\r")],
    'trials' => [program('good'), program('wrong', 'wa'), program('slow', 'tle')],
];
$existing = [point("A\r\nB", false, 'a b'), point('saved', true, "SAVED\n")];
$generated = $checked = $steps = [];
$result = trial($draft, $existing, [
    'generate' => static function (string $stdin, array $argv) use (&$generated): string {
        $generated[] = [$stdin, $argv];
        return "gen $stdin";
    },
    'validate' => static function (string $input, array $args) use (&$checked): string {
        check(!$args, '校验器不应收到生成器参数');
        $checked[] = $input;
        return 'INVALID'; // 只依据退出状态，不解析校验器的标准输出。
    },
    'good' => static fn(string $text) => "\t" . strtoupper($text) . " \v\f\n",
    'wrong' => static fn() => 'wrong',
    'slow' => static fn(string $text) => $text === "gen 0\n" ? ['status' => 'tle'] : $text,
], static function (string $step) use (&$steps): void { $steps[] = $step; });
$report = $result['report'];
check($report['passed'] && !$report['issues'] && count($report['programs']) === 4, '合法对拍应通过');
check($report['expected'] === ['AC', 'AC', 'WA', 'TLE'], '结果矩阵缺少对应预期');
check($generated === [[" 1\tab; | \$x  \n", ['1', 'ab;', '|', '$x']], ["0\n", ['0']]], '参数行或 argv 被改写');
check($result['cases'] === [
    $existing[1], point("Sample\n", true, "\tSAMPLE\r"), $existing[0], point("a\nb\n", false, "a\nb\n"),
    point("gen  1\tab; | \$x  \n", false, "gen  1\tab; | \$x  \n"), point("gen 0\n", false, "gen 0\n"),
], '样例优先，保留原答案和已有输入，自动补齐空答案');
check($checked === array_column($result['cases'], 'input'), '漏校验样例、已有点或生成点');
check(array_column($report['rows'], 'sample') === [true, true, false, false, false, false], '矩阵顺序错误');
check(array_column($report['rows'][5]['results'], 'verdict') === ['AC', 'AC', 'WA', 'TLE'], '正式点结果错误');
check($report['rows'][0]['results'][0] === ['verdict' => 'AC', 'ms' => 8, 'kb' => 1024], '标程统计错误');
check($report['rows'][0]['results'][2]['verdict'] === 'WA', '错解无需通过样例');
check($report['rows'][0]['results'][2]['detail'] === 'wrong', '对拍未显示错解实际输出');
check($report['rows'][2]['target'] === ['source' => 'keep'] && $report['rows'][2]['inputBytes'] === 4
    && !isset($report['rows'][2]['inputHash']), '沿用正式点来源或大小错误');
check($report['rows'][5]['target'] === ['source' => 'seeds', 'index' => 4]
    && $report['rows'][5]['inputHash'] === hash('sha256', "gen 0\n"), '生成点未保留参数行和实际输入摘要');
$recheck = ['originalReview' => true, 'keep' => 'all', 'manual' => [], 'seeds' => '', 'solution' => program('echo'),
    'generator' => program(''), 'validator' => program(''), 'trials' => [program('other'), program('wrong', 'wa'), program('slow', 'tle')]];
$baseline = trial($recheck, $existing)['report'];
$orderDraft = [
    'solution' => program('main'), 'validator' => program('inputCheck'), 'trials' => [program('oracle')],
    'generator' => program('gen'), 'seeds' => '1', 'manual' => [point('manual')],
];
foreach ([false, true] as $aiReview) {
    $calls = $mock = [];
    foreach (['main', 'oracle', 'inputCheck'] as $role) {
        $mock[$role] = static function (string $input) use ($role, &$calls): string {
            $calls[$role][] = trim($input);
            return $input;
        };
    }
    $ordered = trial($orderDraft + compact('aiReview'), [point('hidden', false, 'hidden'), point('public', true, 'public')], $mock);
    $expected = $aiReview ? ['public', 'manual', '1', 'hidden'] : ['public', 'hidden', 'manual', '1'];
    foreach ($calls as $order) {
        check($order === $expected, 'AI 复测须先运行可展示的点，常规验题沿用原顺序');
    }
    check(count($calls) === 3 && $ordered['report']['passed'] && array_column($ordered['report']['rows'], 'label')
        === ['样例 1', '正式点 1', '正式点 2', '正式点 3'], '执行顺序变化影响验题程序、测试点编号或结果');
    $first = trial($orderDraft + compact('aiReview'), [point('hidden', false, 'hidden')],
        ['oracle' => static fn() => 'incorrect'])['report'];
    check(!$first['passed'] && str_contains($first['issues'][0], '正式点 1 得到 WA'), '错误位置与结果矩阵首个冲突不符');
}
$invalid = [['input' => "0\n"], ['input' => "101\n"]];
$probeDraft = ['aiReview' => true, 'invalidInputs' => $invalid, 'validator' => program('validate'),
    'manual' => [point('1')], 'trials' => [program('oracle')]];
$rejectedInput = ['status' => 're', 'exitCode' => 3];
$checked = $solved = [];
$validate = static function (string $input, array $args) use (&$checked, $rejectedInput): array|string {
    check(!$args, '非法输入自测不应收到参数');
    $checked[] = $input;
    return in_array($input, ['', "0\n", "101\n"], true) ? $rejectedInput : '';
};
$solve = static function (string $input) use (&$solved): string {
    $solved[] = $input;
    return $input;
};
$probeResult = trial($probeDraft, $existing, ['validate' => $validate, 'echo' => $solve, 'oracle' => $solve]);
$valid = [$existing[1]['input'], "1\n", $existing[0]['input']];
check($checked === ['', "0\n", "101\n", ...$valid] && $solved === [...$valid, ...$valid]
    && $probeResult['report']['passed'] && count($probeResult['report']['rows']) === 3
    && array_column($probeResult['cases'], 'input') === [$valid[0], $valid[2], $valid[1]],
    '非法输入只能先交新校验器自测，不得进入标程、对拍、报告或题包');
$target = ['source' => 'validator'];
$acceptAll = rejects(fn() => trial($probeDraft), '空输入', $target);
check($acceptAll->diagnostics['kind'] === 'invalid_accepted' && $acceptAll->diagnostics['invalidIndex'] === 0,
    '未拦截接受空输入的校验器');
foreach ([['status' => 'ok'], ['status' => 'tle'], ['status' => 'ole'], ['status' => 're', 'exitCode' => -11],
          ['status' => 're', 'exitCode' => 1, 'detail' => "Traceback (most recent call last):\nValueError: private"]] as $bad) {
    $fault = rejects(fn() => trial($probeDraft, [], [
        'validate' => fn($s) => $s === "101\n" ? $bad : $rejectedInput,
    ]), '非法样例 2', $target);
    $kind = $bad['status'] === 'ok' ? 'invalid_accepted' : 'invalid_failed';
    check($fault->diagnostics['kind'] === $kind && $fault->diagnostics['invalidIndex'] === 2
        && !str_contains($fault->getMessage(), 'private'), '误判非法输入自测或泄露运行信息');
}
check(trial(['aiReview' => false] + $probeDraft)['report']['passed'], '普通验题不得运行反向自测');

$overview = <<<'CPP'
#include "testlib.h"
int main() {
    validator.setTestOverviewLogFileName("stdout");
    inf.readInt(1, 100, "n");
    inf.readInt(1, 100, "m");
}
CPP;
$overviewDraft = ['validator' => ['code' => $overview, 'lang' => 'cpp'], 'manual' => [point('first'), point('second')]];
$overviewLog = static fn(string $s) => match (trim($s)) {
    'first' => "\"m\": max-value-hit\n\"n\": min-value-hit max-value-hit\n",
    'second' => "\"m\":\n\"n\": min-value-hit\n",
    default => "\"m\": min-value-hit\n",
};
$coverage = trial($overviewDraft, [$existing[1]], [$overview => $overviewLog])['report'];
check($coverage['passed'] && $coverage['bounds'] === ['variables' => 2, 'min' => 1, 'max' => 2]
    && !str_contains(json_encode($coverage), 'value-hit'), '边界只按正式点变量去重统计，不应计入样例或保留日志');
foreach (['', "\n", "\"m\": min-value-hit", "\"m\": min-value-hit\nnoise\n", "\"m\":\n\"m\":\n",
          "\"m\": max-value-hit min-value-hit\n", "\"hidden\": min-value-hit\n", str_repeat('x', 4097)] as $log) {
    $hidden = trial($overviewDraft + ['aiReview' => true], $existing, [
        $overview => static fn($input) => $input === $existing[0]['input'] ? $log : $overviewLog($input),
    ])['report'];
    check($hidden['passed'] && !isset($hidden['bounds']) && !str_contains(json_encode($hidden), 'hidden'),
        '缺失、不合法或混杂的校验器输出不能影响验题、暴露隐藏数据或展示片面统计');
}
foreach ([program($overview), ['lang' => 'cpp', 'code' => '#include "testlib.h"']] as $handwritten) {
    $normal = trial(['validator' => $handwritten] + $overviewDraft, [], [$handwritten['code'] => $overviewLog])['report'];
    check($normal['passed'] && !isset($normal['bounds']), '未启用 testlib 正式点统计时忽略标准输出');
}
check($baseline['passed'] && array_column($baseline['rows'][1]['results'], 'verdict') === ['AC', 'AC', 'AC', 'AC'],
    '核对原数据时应记录所有错解结果，无需再次命中');
$broken = trial($recheck, $existing, ['other' => fn() => 'bad'])['report'];
check(!$broken['passed'] && $broken['target'] === ['source' => 'trial', 'index' => 1], '核对原数据时必须复测其余正解');
$external = XmuBuildJobs::draft(json_encode($recheck + ['aiReview' => true, 'invalidInputs' => $invalid], JSON_THROW_ON_ERROR));
check(!isset($external['aiReview']) && !isset($external['invalidInputs']), '客户端不能指定校验器自测内容');
$sampleOnly = [$existing[1]];
$replayed = trial($recheck, $sampleOnly)['report'];
check($replayed['passed'] && count($replayed['rows']) === 1 && count($replayed['rows'][0]['results']) === 4,
    '原题只有样例时也应复核全部程序');
mismatch(trial($recheck, $sampleOnly, ['echo' => fn() => 'bad']), '样例 1', ['source' => 'sample', 'index' => 1, 'field' => 'output']);
rejects(fn() => trial($recheck), '正式测试点', ['source' => 'data']);
rejects(fn() => trial($external, $sampleOnly), '正式测试点', ['source' => 'data']);
$missed = trial($external, $existing)['report'];
check(!isset($external['originalReview']) && count($missed['issues']) === 2
    && $missed['target'] === ['source' => 'data', 'trialIndex' => 2], '外部草稿不能跳过错解预期检查');
$next = trial($external, $existing, ['wrong' => fn() => 'bad'])['report'];
check($next['target'] === ['source' => 'data', 'trialIndex' => 3] && str_starts_with($next['issues'][0], '对拍程序 3 '),
    '错解命中后应定位到下一份漏测的程序');
$mixed = trial(['trials' => [program('wrong', 'wa'), program('other'), program('slow', 'tle')]], $existing,
    ['other' => fn() => 'bad'])['report'];
check($mixed['target'] === ['source' => 'trial', 'index' => 2] && str_starts_with($mixed['issues'][0], '对拍程序 2 ')
    && count($mixed['issues']) === 3 && array_column($mixed['rows'][1]['results'], 'verdict') === ['AC', 'AC', 'WA', 'AC'],
    '正解冲突应优先于错解未命中，同时保留各程序的结果和位置');
$prefix = str_repeat('0 ', 400);
foreach ([
    [$prefix . '1', $prefix . '2', '第 401 项，预期 1，实际 2'],
    ["Ab\t \n1", "aB\r2", '第 2 项，预期 1，实际 2'],
    ['a', 'A b', '第 2 项，预期 （已结束），实际 b'],
    ['1 2', '1', '第 2 项，预期 2，实际 （已结束）'],
    ['1', '', '第 1 项，预期 1，实际 （已结束）'],
    ['ab', 'a b', '第 1 项，预期 ab，实际 a'],
    ['例 一', '例 二', '第 2 项，预期 一，实际 二'],
] as [$answer, $actual, $detail]) {
    $mismatch = trial(['manual' => [point('1')], 'trials' => [program('wrong', 'wa')]], [],
        ['echo' => static fn() => $answer, 'wrong' => static fn() => $actual]);
    check($mismatch['report']['rows'][0]['results'][1]['difference'] === $detail, "首处差异定位有误，预期 $detail");
}
rejects(fn() => XmuProblemTrial::validatePlan(['manual' => [point("a\nb")]], [point("a\tb", true)]), '重复',
    ['source' => 'manual', 'index' => 1, 'field' => 'input']);
XmuProblemTrial::validatePlan(['manual' => [point('A b')]], [point('a b', true)]);
$failed = mismatch(trial(['manual' => [point('1', true, $prefix . '1'), point('2')]], [], ['echo' => fn() => $prefix . '2']),
    '第 401 项，预期 1，实际 2');
check(substr_count($failed['message'], '预期') === 1 && substr_count($failed['message'], '实际') === 1, '摘要重复打印输出');
check($failed['rows'][0]['results'][0]['diffToken'] === 401, '大文件首处差异缺少分词序号');
check($failed['rows'][0]['input'] === "1\n" && strlen($failed['rows'][0]['output']) < 650
    && strlen($failed['rows'][0]['results'][0]['detail']) < 650, '失败点缺失或保留了过长预览');
// 整理成「样例在前」后，仍然用原来的字段序号。手填样例与已经保存的样例使用不同编辑入口。
$eight = array_map(static fn(int $i) => point((string)$i, true, $i === 8 ? '7' : (string)$i), range(1, 8));
mismatch(trial(['manual' => [point('9')]], $eight), '样例 8 的答案',
    ['source' => 'sample', 'index' => 8, 'field' => 'output']);
mismatch(trial(['manual' => [point('2'), point('3', true, '4')]], [point('1', true, '1')]), '样例 2 的答案',
    ['source' => 'manual', 'index' => 2, 'field' => 'output']);
mismatch(trial(['manual' => [point('2', true), point('3', false, '4')]], [point('1', false, '1')]), '正式点 2 的答案',
    ['source' => 'manual', 'index' => 2, 'field' => 'output']);
$invalid = ['manual' => [point('a')], 'generator' => program('gen'), 'seeds' => "1\r\n \n\n0", 'validator' => program('v')];
$rejected = rejects(fn() => trial($invalid, [], ['v' => fn(string $input) => trim($input) === '0'
    ? ['status' => 're', 'exitCode' => 3, 'detail' => 'FAIL bad value'] : '']), '生成参数第 4 行',
    ['source' => 'seeds', 'index' => 4]);
check($rejected->diagnostics['kind'] === 'validator_rejected' && $rejected->diagnostics['caseSource'] === 'seeds'
    && $rejected->diagnostics['caseIndex'] === 4 && !str_contains(json_encode($rejected->diagnostics), 'bad value'),
    '校验器拒绝应保留位置，但不能复制其错误输出到诊断字段');
$strict = ['lang' => 'cpp', 'code' => '#include "testlib.h"'];
foreach ([["21\r\n", 'Expected EOLN', 'crlf'], ['21', 'Expected EOLN', 'missing_final_newline'],
          ["21 \n", 'Expected EOLN', 'whitespace'], [" 21\n", 'Unexpected white-space - token expected', 'whitespace'],
          ["21\n", 'Integer parameter [name=secret] equals to 21, violates the range [1, 10]', 'range'],
          ["secret\n", 'Expected integer, but "secret" found', 'format'],
          ["21\n", 'secret', null], ["21\r\n", "secret\nFAIL Expected EOLN", null]] as [$input, $reason, $expected]) {
    $error = rejects(fn() => trial(['validator' => $strict], [point($input)], [
        $strict['code'] => fn() => ['status' => 're', 'exitCode' => 3, 'detail' => "FAIL {$reason} (stdin, line 1)"],
    ]), '未通过校验器检查', ['source' => 'keep']);
    check(($error->diagnostics['validatorReason'] ?? null) === $expected
        && !str_contains(json_encode($error->diagnostics), 'secret'), '校验失败的分类不准确或泄露了原始诊断');
}
rejects(fn() => trial($invalid, [], ['v' => fn() => ['status' => 're', 'exitCode' => 1]]), '未通过校验器检查',
    ['source' => 'manual', 'index' => 1, 'field' => 'input']);
rejects(fn() => trial($invalid, [], ['v' => fn() => ['status' => 're', 'exitCode' => -11]]), '校验器运行失败',
    ['source' => 'validator']);
rejects(fn() => trial($invalid, [], ['v' => fn() => ['status' => 'tle']]), '校验器运行超时', ['source' => 'validator']);
rejects(fn() => trial(['seeds' => "1\n\n1"] + $invalid), '重复', ['source' => 'seeds', 'index' => 3]);
check(!trial(['manual' => [point('1')], 'trials' => [program('wrong', 'wa')]], [],
    ['wrong' => static fn() => '1234'], limit: 3)['report']['passed'], '输出超限不算错解命中');
try {
    trial(['manual' => [point('1', false, '1')]], [], ['echo' => static fn() => '   1'], limit: 3);
    throw new RuntimeException('未检查标程输出限制');
} catch (DomainException $e) {
    check(str_contains($e->getMessage(), '输出限制'), '超限标程应有明确原因');
}
check(count($steps) >= 6 * 5, '缺少取消检查');

$gen = ['generator' => program('generate'), 'seeds' => " \r\n\t\n"];
$once = trial($gen, [], ['generate' => static function (string $stdin, array $args): string {
    check($stdin === "\n" && !$args, '默认生成不应带参数');
    return '0';
}]);
check($once['cases'] === [point('0', false, '0')], '未填参数时应生成一次且保留原字节');

$maxArgs = array_fill(0, 100, str_repeat('例', 1024));
$limitDraft = ['generator' => ['code' => 'generate', 'lang' => 'cpp23'], 'seeds' => implode(' ', $maxArgs)];
$limit = trial($limitDraft, [], ['generate' => static function (string $stdin, array $args) use ($maxArgs): string {
    check($args === $maxArgs, '参数上限按字符计数');
    return '1';
}]);
check($limit['report']['passed'], 'C++23 或 100 项中文参数被拒绝');
foreach ([
    '第 2 组参数超过 100 项' => "1\n" . str_repeat('a ', 101),
    '1024 个字符' => str_repeat('字', 1025),
    '100 组' => str_repeat("1\n", 101),
    'UTF-8' => "1\nx\0y",
] as $reason => $seeds) {
    rejects(fn() => trial(['seeds' => $seeds] + $gen, [], [], static function (): void {
        throw new RuntimeException('全部参数应在编译前完成检查');
    }), $reason);
}

$two = ['manual' => [point('s', true), point('t')]];
$timed = rejects(fn() => trial([], [point('fixed', false, 'answer')], ['echo' => fn() =>
    ['status' => 'tle', 'ms' => 1255, 'kb' => 4096, 'timeout' => 'cpu', 'wallMs' => 1304]]), '超时', ['source' => 'solution']);
check($timed->diagnostics == ['kind' => 'TLE', 'label' => '正式点 1', 'caseSource' => 'keep', 'inputBytes' => 5,
    'ms' => 1255, 'kb' => 4096, 'timeout' => 'cpu', 'wallMs' => 1304], '标程超时应保留实际耗时、内存和来源');
$timed = trial($two + ['trials' => [program('slow', 'tle')]], [], ['slow' => fn() =>
    ['status' => 'tle', 'ms' => 10, 'kb' => 2048, 'timeout' => 'wall', 'wallMs' => 3502]])['report']['rows'][1]['results'][1];
check($timed['timeout'] === 'wall' && $timed['ms'] === 10 && $timed['wallMs'] === 3502, '墙钟超时与 CPU 时间混淆');
$negative = trial($two + ['trials' => [
    program('re', 'wa'), program('ole', 'wa'), program('partial'), program('fake-slow', 'tle'), program('binary', 'wa'),
]], [], [
    're' => static fn(string $s) => $s === "s\n" ? 'wrong' : ['status' => 're', 'detail' => str_repeat('错', 4096)],
    'ole' => static fn() => ['status' => 'ole'],
    'partial' => static fn(string $s) => $s === "s\n" ? 'wrong' : $s,
    'fake-slow' => static fn(string $s) => $s === "s\n" ? ['status' => 'tle'] : 'wrong',
    'binary' => static fn() => "\xff",
])['report'];
check(!$negative['passed'] && count($negative['issues']) === 5, '样例失败、运行错误和输出超限不能代替正式点预期');
check(array_column($negative['rows'][1]['results'], 'verdict') === ['AC', 'RE', 'OLE', 'AC', 'WA', 'RE'],
    '对拍不符时仍须返回完整矩阵');
check(strlen($negative['rows'][1]['results'][1]['detail']) < 512, '运行错误详情未截断');

rejects(fn() => trial($two + ['trials' => [program('compile-error', 'wa')]]), '对拍程序 1 编译失败',
    ['source' => 'trial', 'index' => 1]);
rejects(fn() => trial($two + ['solution' => program('compile-error')]), '标程', ['source' => 'solution']);
$outage = new DomainException('验题服务连接中断');
$offline = static fn() => throw $outage;
check(rejects(fn() => (new XmuProblemTrial())->run($two + ['solution' => program('echo')], [], 1, 256, $offline,
    static fn() => null), '连接中断') === $outage, '编译时服务中断不应归为草稿错误');
check(rejects(fn() => trial($two, [], ['echo' => $offline]), '连接中断') === $outage, '运行时服务中断不应归为草稿错误');
rejects(fn() => trial($two, [], [], static function (): void { throw new DomainException('已取消'); }), '已取消');
rejects(fn() => trial(['manual' => [point('s', true)]]), '正式测试点', ['source' => 'data']);
rejects(fn() => trial($two + ['solution' => program('')]), '标程');
rejects(fn() => trial($two + ['trials' => [program('bad', 're')]]), '预期结果');
rejects(fn() => trial($two + ['seeds' => '0']), '生成器');
rejects(fn() => trial(['manual' => [point("1\n 2", true)]], [point("1\t2", false, '1 2')]), '重复');
rejects(fn() => trial($gen + $two, [], ['generate' => fn() => " s\t"]), '样例 1 重复');
$reuse = ['seeds' => "10\n20", 'generator' => program('generate')];
$previous = point("10\n", false, "10\n");
$reused = trial($reuse, [$previous]);
check($reused['report']['passed'] && $reused['cases'] === [$previous, point("20\n", false, "20\n")]
    && array_column($reused['report']['rows'], 'label') === ['正式点 1', '正式点 2']
    && !isset($reused['report']['generatorHashes']), '生成点命中原正式点时应保留原点及答案，后续编号连续');
$lazy = ['sample' => false, 'load' => fn() => $previous, 'inputDigest' => md5($previous['input'])];
$recheck = trial(['aiReview' => true] + $reuse, [$lazy], reportOnly: true);
check($recheck['report']['passed'] && count($recheck['report']['rows']) === 2
    && $recheck['report']['generatorHashes'] === [hash('sha256', "10\n"), hash('sha256', "20\n")],
    '逐点加载时也须复用边界点，复测时按参数顺序核对所有生成结果');
check(empty($recheck['additions']), 'AI 临时复测不得保留待追加数据');
$complete = ['solution' => program('echo'), 'validator' => program('validate'), 'generator' => program('generate'),
    'seeds' => "\n10", 'trials' => [program('correct'), program('wrong', 'wa')], 'verifyMaterials' => true];
$runs = ['validate' => fn($s) => $s === '' ? ['status' => 're', 'exitCode' => 1] : '', 'wrong' => fn() => '0'];
$report = trial($complete, [$lazy], $runs, reportOnly: true)['report'];
$source = ['checker' => null, 'samples' => 0, 'cases' => [$previous]];
$review = ['policy' => XmuProblemReview::POLICY, 'comparison' => 'standard', 'boundary' => ['source' => 'seeds', 'indices' => [2]]];
$proof = static fn(array $data = [], array $result = [], array $evidence = [], array $snapshot = []) =>
    XmuReviewEvidence::qualification($snapshot + $source, $data + $complete, $result + $report, $evidence + $review);
check($report['passed'] && $report['rejectsEmpty'] && $report['reusedSeeds'] === [2] && $proof()['current'],
    '生成参数的边界点精确复刻原数据时未通过');
foreach ([
    [['validator' => program('pass')]], [[], ['rejectsEmpty' => false]],
    [['trials' => [program('echo'), program('wrong', 'wa')]]],
    [['seeds' => '']], [[], ['reusedSeeds' => []]], [[], [], ['boundary' => null]],
    [[], [], ['policy' => 0]], [[], [], [], ['checker' => []]],
    [[], ['expected' => ['AC']]], [[], ['rows' => []]],
] as $failure) {
    $evidence = $proof(...$failure);
    check(!$evidence['current'] && $evidence['missing'], '缺少有效材料或判题依据时仍给出通过');
}
check(!$proof(['checker' => []], [], ['comparison' => 'custom'])['current']
    && $proof([], [], ['comparison' => 'existing'], ['checker' => []])['current'],
    '正式和私有判题器的通过条件混淆');
$extra = ['manual' => [point('12')]] + $complete;
$boundary = ['boundary' => ['source' => 'manual', 'indices' => [1]]];
$extended = trial($extra, [$lazy], $runs, reportOnly: true)['report'];
$pending = $proof($extra, $extended, $boundary);
check(!$pending['missing'] && !$pending['current'], '原题错解命中却把尚未追加的边界点算作正式点');
$extended['rows'][1]['previous'] = true;
check($proof($extra, $extended, $boundary, ['cases' => [$previous, point('12')]])['current'],
    '已追加的手填边界重建后未通过');
unset($extended['rows'][1]['previous']);
$extended['rows'][0]['results'][2]['verdict'] = 'AC';
check(!$proof($extra, $extended)['current'], '错解只在新增点命中却标记原题通过');
$extended['rows'][1]['results'][2]['verdict'] = 'TLE';
check(in_array('典型错解', $proof($extra, $extended)['missing'], true), '超时被当作典型错解命中');
$long = str_repeat('3', 2048) . "\n";
$appendDraft = $reuse + ['manual' => [point($long)], 'keep' => 'all'];
$append = trial($appendDraft, [$lazy], reportOnly: true);
$view = ['cases' => [$previous], 'samples' => 0, 'reportOnly' => true];
$pass = $append['report'] + ['reportOnly' => true];
check(!$append['cases'] && ($append['additions'] ?? null) === [1 => point($long, false, $long), 2 => point("20\n", false, "20\n")],
    '仅保存新增正式点的完整输入和答案，不能复用预览、遗漏长文本或重复生成沿用点');
check(XmuBuildFiles::additions($view, $appendDraft, $pass) === 2, '未找到旧报告中可追加的正式点');
check(XmuBuildFiles::additions(['testBytes' => 192 * 1024 * 1024] + $view, $appendDraft, $pass) === 2
    && !XmuBuildFiles::additions(['testBytes' => 256 * 1024 * 1024] + $view, $appendDraft, $pass),
    '原题累计限额与单次新增限额混淆');
foreach ([['passed' => false], ['privateChecker' => true], ['reportOnly' => false],
          ['prepareError' => '复测失败'], ['rows' => array_slice($pass['rows'], 1)]] as $override) {
    check(!XmuBuildFiles::additions($view, $appendDraft, $override + $pass), '不完整、失效或使用草稿判题器的报告不得追加');
}
check(!XmuBuildFiles::additions($view, ['checker' => []] + $appendDraft, $pass), '草稿判题器不得用于追加正式点');
$changed = $pass;
$changed['rows'][1]['sample'] = true;
check(!XmuBuildFiles::additions($view, $appendDraft, $changed), '不能把新增样例作为正式点追加');
$changed = $pass;
$changed['rows'][2]['results'][0]['ms']++;
check(XmuBuildFiles::sameVerification($pass, $changed), '复测不应要求每次耗时相同');
$changed['rows'][2]['inputHash'] = hash('sha256', 'different');
check(!XmuBuildFiles::sameVerification($pass, $changed), '预览相同但生成点完整内容变化时仍应阻止追加');
$rows = array_slice($pass['rows'], 1, null, true);
$restored = XmuProblemTrial::recover($appendDraft, $rows, $offline);
check($restored[1]['input'] === $long && $restored[1]['output'] === null && $restored[2]['output'] === "20\n",
    '完整手填输入和已有摘要的短生成点无需运行程序，仅截断的答案应留待恢复');
$rows[2]['input'] = XmuProblemTrial::excerpt($long);
$rows[2]['inputBytes'] = strlen($long);
$rows[2]['inputHash'] = hash('sha256', $long);
$rows[2]['output'] = '（空）';
$rebuild = static function (string $line, array $args) use ($long): array {
    check($line === '20' && $args === ['20'], '恢复时不得运行已复用的第一组参数');
    return ['status' => 'ok', 'output' => $long];
};
$restored = XmuProblemTrial::recover($appendDraft, $rows, $rebuild);
check($restored[2]['input'] === $long && $restored[2]['output'] === null, '不能将长输入预览或空值标记当成完整字节');
rejects(fn() => XmuProblemTrial::recover($appendDraft, $rows,
    fn() => ['status' => 'ok', 'output' => substr($long, 0, -2) . "4\n"]), '与原报告不一致');
rejects(fn() => trial(['seeds' => "10\n10"] + $reuse, [$previous]), '重复', ['source' => 'seeds', 'index' => 2]);
rejects(fn() => trial($reuse, [point("10 \n", false, "10\n")]), '重复');
rejects(fn() => trial($reuse, [point("10\n", true, "10\n")]), '重复');
rejects(fn() => trial(['manual' => [point("10\n")]], [$previous]), '重复');
$baseline = ['generator' => program(''), 'manual' => [point("2\n")], 'seeds' => ''];
$candidate = ['manual' => [...$baseline['manual'], point("3\n"), point("10 \n")], 'aiReview' => true] + $baseline;
$expected = ['kind' => 'duplicate_input', 'source' => 'tests', 'phase' => 'draft', 'caseSource' => 'extraTests',
    'manualIndex' => 3];
foreach ([[$candidate, [$previous]], [$candidate, [$lazy]], [$candidate, [point("10\n", true, '10')]],
          [['manual' => [point('2'), point('10'), point("10\t")]] + $candidate, []],
          [['generator' => program('gen'), 'seeds' => '10'] + $candidate, []]] as [$proposal, $points]) {
    $error = rejects(fn() => trial($proposal, $points), '重复');
    $duplicate = XmuReviewEvidence::failure($error, 1);
    check(XmuProblemReview::repairTarget($duplicate, $baseline, $proposal) === $expected
        && XmuReviewEvidence::pause($duplicate, 0) === '新增手填数据 3 的输入重复。'
        && XmuProblemReview::repairTarget($duplicate, $proposal, $proposal) === [],
        '输入与沿用原点、同批输入或生成点重复时未准确锁定新增点');
}
$authored = rejects(fn() => trial($baseline, [point('2', false, '2')]), '重复');
check(!XmuProblemReview::repairTarget(XmuReviewEvidence::failure($authored, 1), $baseline, $baseline),
    '原稿手填点重复时不应允许 AI 替换');
mismatch(trial($reuse, [point("10\n", false, 'wrong')]), '答案与标程输出不一致');
rejects(fn() => trial($gen, [], ['generate' => fn() => " \r\n\t"]), '不能为空');
rejects(fn() => trial(['manual' => [point("\0")]]), 'UTF-8');
rejects(fn() => trial($gen, [], ['generate' => fn() => "\xff"]), 'UTF-8');
rejects(fn() => trial($two, [], ['echo' => fn() => "\0"]), 'UTF-8');
rejects(fn() => trial($two, [], ['echo' => fn() => ['status' => 'tle']]), '样例 1 的标程运行超时', ['source' => 'solution']);
rejects(fn() => trial($two + ['validator' => program('v')], [], [
    'v' => fn(string $text) => $text === "s\n" ? '' : ['status' => 're', 'detail' => "非正整数\n" . str_repeat('错', 999)],
]), '正式点 1 的校验器运行失败，非正整数');
rejects(fn() => trial(['generator' => program('g'), 'seeds' => 'seed 9'], [], [
    'g' => fn() => ['status' => 'ole'],
]), '参数 seed 9');
mismatch(trial([], [point('answer')]), '答案与标程输出不一致');
mismatch(trial($two + ['solution' => program('echo')], [point('1 23', true, '12 3')]), '样例 1');
foreach ([['1', '1.0'], ['É', 'é'], ['ab', 'a b']] as [$input, $answer]) {
    mismatch(trial(['manual' => [point($input, false, $answer)]]), '答案与标程输出不一致');
}

$hundred = array_map(static fn(int $i) => point((string)$i), range(1, 100));
check(count(trial(['manual' => $hundred])['cases']) === 100, '恰好 100 点应通过');
$fullProbe = trial(['manual' => $hundred] + $probeDraft, [], ['validate' =>
    fn($s) => in_array($s, ['', "0\n", "101\n"], true) ? $rejectedInput : '']);
check(count($fullProbe['cases']) === 100 && $fullProbe['report']['passed'], '非法输入自测不占正式点名额');
rejects(fn() => trial($gen + ['manual' => $hundred]), '100');
$large = str_repeat('x', 8 * 1024 * 1024);
$full = [point($large, true, $large), point(str_repeat('y', strlen($large)), false, str_repeat('y', strlen($large)))];
check(trial([], $full)['report']['passed'], '恰好 8 MiB 单文件及 32 MiB 合计应通过');
$crossing = trial(['manual' => [point('3')]],
    array_map(static fn($p) => ['sample' => $p['sample'], 'load' => fn() => $p], $full));
check($crossing['report']['incremental'] && $crossing['report']['passed'] && !$crossing['cases']
    && $crossing['additions'] === [2 => point("3\n", false, "3\n")], '跨过整包上限时未切换到增量模式');
rejects(fn() => trial(['manual' => [point($large)]]), '8 MiB');
rejects(fn() => trial($two, [], ['echo' => fn() => $large . 'x']), '8 MiB');
check(!trial($two + ['trials' => [program('big', 'wa')]], [], ['big' => fn() => $large . 'x'])['report']['passed'],
    '输出过大的对拍程序不能视作 WA');
check(trial(['manual' => [point('3')]], $full) === $crossing, '立即读取和逐点加载原数据的增量结果不一致');
$overFull = trial(['manual' => [point('1'), point('2')]], [$full[0]], ['echo' => fn() => $large]);
check($overFull['report']['incremental'] && count($overFull['additions']) === 2, '补齐答案后超过普通包上限应走增量');

$mib = 1024 * 1024;
$oneSeed = ['seeds' => "\n1", 'generator' => program('generate')];
$answer = str_repeat('a', 9 * $mib);
$testOutput = trial($oneSeed + ['trials' => [program('same')]], [], [
    'echo' => fn() => $answer, 'same' => fn() => $answer,
], limit: strlen($answer));
check($testOutput['report']['passed'] && $testOutput['report']['incremental']
    && $testOutput['additions'][0]['output'] === $answer, '标程和正解在题目限制内的大输出未完整保留');
foreach ([['status' => 'ole'], $answer] as $failure) {
    $error = rejects(fn() => trial($oneSeed, [], ['echo' => fn() => $failure], limit: strlen($answer) - 1),
        '输出限制', ['source' => 'solution']);
    $diagnosis = XmuReviewEvidence::diagnostic(XmuReviewEvidence::failure($error, 0), $oneSeed);
    check($diagnosis === ['kind' => 'OLE', 'source' => 'solution', 'phase' => 'draft', 'caseSource' => 'seeds',
        'outputLimitBytes' => strlen($answer) - 1, 'seedIndex' => 2], '超限修复未保留真实限制与参数行');
    check(!isset(XmuReviewEvidence::diagnostic(['phase' => 'original'] + $diagnosis, $oneSeed)['seedIndex']),
        '原题复核不能把隐藏点定位成生成参数');
}
unset($testOutput, $overFull, $failure, $answer);
$seeds = ['seeds' => "1\n2\n\n3"] + $oneSeed;
$answer = str_repeat('x', 20 * $mib - 2);
$largeBatch = trial($seeds, $full, ['echo' => fn($s) => strlen($s) > 2 ? $s : $answer], limit: 32 * $mib);
check(count($largeBatch['additions']) === 3 && $largeBatch['report']['passed'], '应能完整保存 60 MiB 的新增数据');
$error = rejects(fn() => trial($seeds, [], ['echo' => fn($s) => $s === "3\n" ? $answer . 'x' : $answer], limit: 32 * $mib),
    '60 MiB', ['source' => 'seeds', 'index' => 4]);
$diagnosis = XmuReviewEvidence::diagnostic(XmuReviewEvidence::failure($error, 0), $seeds);
check($diagnosis['kind'] === 'generator_invalid' && $diagnosis['seedIndex'] === 4
    && $diagnosis['batchLimitBytes'] === 60 * $mib, '批次超限应指向实际生成行');
unset($answer, $largeBatch);

// 原始内容可容纳时，SQL 转义和同一行的其余字段仍可能超过数据库包限制。
$block = str_repeat('x', 21 * $mib);
$escapes = str_repeat("\0\n\r\\'\"\x1a", 70 * 1024);
check(XmuBuildFiles::fitsSqlPacket($block, $block, $block)
    && !XmuBuildFiles::fitsSqlPacket($block, $block, $block, $escapes), '未合计同一行所有字段及其转义字节');
unset($block, $escapes);
rejects(static fn() => XmuBuildFiles::additionPackage(['reportOnly' => true],
    [point("1\n", false, str_repeat("0\n", 22 * $mib))]), '单个正式点');

unset($full, $large);

// 第 15 组新输入跨过普通题包的 32 MiB，原题与字节相同的重建点都不占新增额度。
$old = array_map(static function (int $n) {
    $input = "old-$n\n";
    return ['sample' => $n === 0, 'load' => fn() => point($input, false, 'ok'), 'inputDigest' => md5($input)];
}, range(0, 49));
$batch = ['seeds' => "old-1\n" . implode("\n", range(1, 15)), 'verifyMaterials' => true,
    'manual' => [point('x'), point('y'), point('z')]] + $oneSeed;
$generated = trial($batch, $old, ['echo' => fn() => 'ok', 'generate' =>
    fn($s) => $s === "old-1\n" ? $s : str_pad($s, 2304 * 1024, 'g')], reportOnly: true);
check($generated['report']['passed'] && $generated['report']['reusedSeeds'] === [1]
    && $generated['report']['rows'][67]['label'] === '正式点 67' && count($generated['additions']) === 18
    && strlen($generated['additions'][67]['input']) === 2304 * 1024, '超过 32 MiB 的生成输入未完整验题');
check(XmuBuildFiles::additionPackage(['reportOnly' => true, 'testBytes' => 88 * $mib, 'problem' => ['outputlimit' => 8192]],
    $generated['additions']) !== '', '超过普通题包上限的新增输入未能单独打包');
unset($generated);
$oversized = ['seeds' => implode("\n", range(1, 8))] + $oneSeed;
$error = rejects(fn() => trial($oversized, [], ['generate' =>
    fn($s) => str_pad($s, $s === "8\n" ? 4 * $mib + 1 : 8 * $mib, 'g')]), '60 MiB', ['source' => 'seeds', 'index' => 8]);
$diagnosis = XmuReviewEvidence::diagnostic(XmuReviewEvidence::failure($error, 0), $oversized);
check($diagnosis['kind'] === 'generator_invalid' && $diagnosis['seedIndex'] === 8
    && $diagnosis['batchLimitBytes'] === 60 * $mib, '输入超限应与生成答案超限一样定位到参数行');
unset($error);

// 大题按点读取，HTTP 预检和报告均不得持有完整原数据。
$loads = 0;
$history = [];
foreach ([true, false, false, false] as $index => $sample) {
    $history[] = ['sample' => $sample, 'load' => static function () use ($index, &$loads): array {
        ++$loads;
        return ['input' => str_repeat((string)$index, 10 * 1024 * 1024), 'output' => "Case $index\n"];
    }];
}
$review = ['validator' => program('validate'), 'trials' => [program('lower', 'wa')]];
XmuProblemTrial::validatePlan($review, $history);
check($loads === 0, '排队前读取了全部原数据');
$comparisons = 0;
$strict = static function (string $input, string $expected, string $actual) use (&$comparisons): bool {
    ++$comparisons;
    check(strlen($input) === 10 * 1024 * 1024 && $expected === "Case $input[0]\n", '比较器接收的数据被截断或错位');
    return $expected === $actual;
};
$result = trial($review, $history, ['echo' => fn($s) => "Case $s[0]\n", 'validate' => fn() => '',
    'lower' => fn($s) => "case $s[0]\n"], checker: $strict, reportOnly: true);
check(!$result['cases'] && $result['report']['passed'] && $comparisons === 8 && $loads === 12,
    '未按原比较器检查标程和错解，或大题报告持有文件');
check(strlen(json_encode($result)) < 10000, '大数据未截断为报告预览');
$wrong = mismatch(trial([], $history, ['echo' => fn($s) => "CASE $s[0]\n"], checker: $strict, reportOnly: true),
    '未通过题目比较器', ['source' => 'sample', 'index' => 1, 'field' => 'output']);
check($wrong['rows'][0]['results'][0]['detail'] === "CASE 0\n", '比较器拒绝时未保留实际输出');
$spj = static function ($input, $expected, $actual, &$reason) {
    $reason = 'missing_output';
    return false;
};
$rejected = trial($two, checker: $spj)['report']['rows'][0]['results'][0];
check($rejected['checkerReason'] === 'missing_output' && !isset($rejected['diffToken']), '比较器拒绝时应保留类别并跳过分词差异');
$alternative = trial([], [point('input', false, 'official')], ['echo' => fn() => 'another'],
    checker: fn($input, $expected, $actual) => $input === 'input' && $expected === 'official' && $actual === 'another',
    reportOnly: true);
check($alternative['report']['passed'] && !$alternative['cases'], '合法的多解被普通文本比较器误拒绝');
$checkerError = new DomainException('比较器异常');
check(rejects(fn() => trial([], [point('ok', false, 'ok')], checker: fn() => throw $checkerError),
    '比较器异常') === $checkerError, '比较器异常不应归为草稿错误');

$checkerTarget = ['source' => 'checker'];
$probe = ['input' => "7\r\n", 'answer' => '1 6', 'alternative' => '2 5', 'wrong' => '0 7', 'reason' => '两项必须为正。'];
$spec = ['lang' => 'cpp', 'code' => 'checker', 'tests' => [$probe]];
$normalized = XmuProblemTrial::checkerSpec($spec);
check($normalized['tests'][0]['input'] === "7\n", '判题器自测输入没有按测试点规则规范化');
foreach ([null, ['lang' => 'py3'] + $spec, ['code' => ' '] + $spec, ['code' => str_repeat('x', 131073)] + $spec,
          ['tests' => []] + $spec, ['tests' => array_fill(0, 4, $probe)] + $spec, ['tests' => [$probe, null]] + $spec] as $bad) {
    rejects(fn() => XmuProblemTrial::checkerSpec($bad), '判题器', $checkerTarget);
}
foreach (['input' => '  ', 'answer' => "nul\0", 'alternative' => "\xff", 'wrong' => str_repeat('x', 8193),
          'reason' => str_repeat('x', 1501)] as $key => $value) {
    rejects(fn() => XmuProblemTrial::checkerSpec(['tests' => [[$key => $value] + $probe]] + $spec), '判题器', $checkerTarget);
}
$equivalent = ['answer' => 'A B', 'alternative' => "a\tb\n"] + $probe;
rejects(fn() => XmuProblemTrial::checkerSpec(['tests' => [$equivalent]] + $spec), '不同', $checkerTarget);
check(count(XmuProblemTrial::checkerSpec(['tests' => [$equivalent, $probe]] + $spec)['tests']) === 2,
    '仅要求至少一组在默认比较器下不同的合法输出');

$split = ['checker' => $spec, 'validator' => program('input'), 'manual' => [point('6'), point('8', false, '1 7')],
    'trials' => [program('other'), program('zero', 'wa')]];
$sample = [point('5', true, '1 4')];
$runs = ['echo' => fn($s) => '2 ' . ((int)$s - 2), 'other' => fn($s) => '3 ' . ((int)$s - 3),
    'zero' => fn($s) => '0 ' . (int)$s, 'input' => fn($s) => (int)$s === 7 ? '' : 'OK'];
$accept = static fn($input, $expected, $actual) => preg_match('/^([1-9]\d*) ([1-9]\d*)\s*$/D', $actual, $m)
    && $m[1] + $m[2] === (int)$input;
$checked = [];
$probeChecker = static function ($input, $expected, $actual) use (&$checked, $accept) {
    $checked[(int)$input][] = [$expected, $actual];
    return $accept($input, $expected, $actual);
};
$splitResult = trial($split, $sample, $runs, checker: $probeChecker);
check(!$splitResult['cases'] && $splitResult['report']['passed'] && count($splitResult['report']['rows']) === 3
    && array_column($splitResult['report']['rows'][1]['results'], 'verdict') === ['AC', 'AC', 'WA']
    && in_array(['2 4', '2 4'], $checked[6], true) && in_array(['2 3', '1 4'], $checked[5], true)
    && in_array(['1 6', '2 5'], $checked[7], true) && in_array(['2 5', '1 6'], $checked[7], true)
    && in_array(['1 6', '0 7'], $checked[7], true), '多解、自测、样例或无答案的正式点未使用草稿判题器');
rejects(fn() => trial($split, $sample, $runs), '判题器', $checkerTarget);
foreach ([fn() => true, fn() => false, fn($i, $e, $a) => $e === $a,
          fn($i, $e, $a) => $a === '' || $accept($i, $e, $a),
          fn($i, $e, $a) => $a === '0 7' || $accept($i, $e, $a),
          fn($i, $e, $a) => preg_match('/^1 6\s+\D+$/D', $a) || $accept($i, $e, $a),
          fn($i, $e, $a) => str_starts_with($a, $e) || $accept($i, $e, $a)] as $bad) {
    $invalid = rejects(fn() => trial($split, $sample, $runs, checker: $bad), '自测', $checkerTarget);
    check($invalid->diagnostics['kind'] === 'checker_invalid', '错误的判题规则不得被采纳');
}
$abnormal = rejects(fn() => trial($split, $sample, $runs,
    checker: fn($i, $e, $a) => $a === '' ? throw new DomainException('private') : $accept($i, $e, $a)),
    '判题器', $checkerTarget);
check($abnormal->diagnostics['kind'] === 'checker_failed' && !str_contains($abnormal->getMessage(), 'private'),
    '判题器异常不能视为正确拒绝，也不得暴露运行日志');
foreach (['input', 'echo'] as $program) {
    rejects(fn() => trial($split, $sample,
        [$program => fn($s) => (int)$s === 7 ? ['status' => 'tle'] : $runs[$program]($s)] + $runs,
        checker: $accept), '自测', $checkerTarget);
}
rejects(fn() => trial($split, [point('5', true, '0 5')], $runs, checker: $accept), '答案', $checkerTarget);
check(!trial($split, $sample, $runs, checker: fn($i, $e, $a) => (int)$i !== 6 && $accept($i, $e, $a))['report']['passed'],
    '标程自己生成的答案也要单独经过判题器');

$genOle = rejects(fn() => trial(['generator' => program('gen'), 'seeds' => "1\n2"], [],
    ['echo' => fn($s) => $s, 'gen' => fn($s) => trim($s) === '2' ? ['status' => 'ole'] : '1']),
    '超出输出限制 8 MiB', ['source' => 'generator']);
check($genOle->diagnostics['kind'] === 'OLE' && $genOle->diagnostics['caseSource'] === 'seeds'
    && $genOle->diagnostics['caseIndex'] === 2 && $genOle->diagnostics['outputLimitBytes'] === 8 * 1024 * 1024,
    '生成器输出超限未记录单文件限额和参数行号');

echo "验题逻辑离线回归通过。\n";
