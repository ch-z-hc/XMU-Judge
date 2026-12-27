<?php declare(strict_types=1);

use App\Service\{XmuProblemTrial, XmuTrialException};

require_once __DIR__ . '/../extension/src/Service/XmuTrialException.php';
require_once __DIR__ . '/../extension/src/Service/XmuProblemTrial.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $run, string $reason, ?array $target = null): void
{
    try {
        $run();
    } catch (DomainException $e) {
        check(str_contains($e->getMessage(), $reason), "缺少失败原因或位置，预期包含「{$reason}」");
        check(strlen($e->getMessage()) < 1024 && mb_check_encoding($e->getMessage(), 'UTF-8'), '错误摘要过长或编码无效');
        if ($target) {
            check($e instanceof XmuTrialException && $e->target == $target, "未定位到原始字段「{$reason}」");
        }
        return;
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
function trial(array $draft, array $existing = [], array $runs = [], ?callable $progress = null, int $limit = 8388608): array
{
    $draft += ['solution' => ['lang' => 'cpp', 'code' => 'echo']];
    $compile = static function (array $spec, string $label) use ($runs): callable {
        if ($spec['code'] === 'compile-error') {
            throw new DomainException("{$label} 编译失败");
        }
        $mock = $runs[$spec['code']] ?? static fn(string $input) => $input;
        return static function (string $input, array $args, float $seconds, int $memory) use ($mock): array {
            check($seconds === 1.25 && $memory === 256, '时空限制未传给运行器');
            $result = $mock($input, $args);
            return (is_string($result) ? ['output' => $result] : $result)
                + ['status' => 'ok', 'output' => '', 'ms' => 8, 'kb' => 1024, 'detail' => ''];
        };
    };
    return (new XmuProblemTrial())->run($draft, $existing, 1.25, 256, $compile, $progress ?? static fn() => null, $limit);
}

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
try {
    trial(['manual' => [point('1', true, $prefix . '1'), point('2')]], [], ['echo' => fn() => $prefix . '2']);
    throw new RuntimeException('标程未核对手填答案');
} catch (DomainException $e) {
    check(str_contains($e->getMessage(), '第 401 项，预期 1，实际 2'), '未定位标程与样例输出的差异');
    check(substr_count($e->getMessage(), '预期') === 1 && substr_count($e->getMessage(), '实际') === 1, '摘要重复打印输出');
}
// 整理成「样例在前」后，仍然用原来的字段序号。手填样例与已经保存的样例使用不同编辑入口。
$eight = array_map(static fn(int $i) => point((string)$i, true, $i === 8 ? '7' : (string)$i), range(1, 8));
rejects(fn() => trial(['manual' => [point('9')]], $eight), '样例 8 的答案',
    ['source' => 'sample', 'index' => 8, 'field' => 'output']);
rejects(fn() => trial(['manual' => [point('2'), point('3', true, '4')]], [point('1', true, '1')]), '样例 2 的答案',
    ['source' => 'manual', 'index' => 2, 'field' => 'output']);
rejects(fn() => trial(['manual' => [point('2', true), point('3', false, '4')]], [point('1', false, '1')]), '正式点 2 的答案',
    ['source' => 'manual', 'index' => 2, 'field' => 'output']);
$invalid = ['manual' => [point('a')], 'generator' => program('gen'), 'seeds' => "1\r\n \n\n0", 'validator' => program('v')];
rejects(fn() => trial($invalid, [], ['v' => fn(string $input) => trim($input) === '0'
    ? ['status' => 're', 'exitCode' => 3, 'detail' => 'FAIL bad value'] : '']), '生成参数第 4 行',
    ['source' => 'seeds', 'index' => 4]);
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
rejects(fn() => trial($two, [], [], static function (): void { throw new DomainException('已取消'); }), '已取消');
rejects(fn() => trial(['manual' => [point('s', true)]]), '正式测试点');
rejects(fn() => trial($two + ['solution' => program('')]), '标程');
rejects(fn() => trial($two + ['trials' => [program('bad', 're')]]), '预期结果');
rejects(fn() => trial($two + ['seeds' => '0']), '生成器');
rejects(fn() => trial(['manual' => [point("1\n 2", true)]], [point("1\t2", false, '1 2')]), '重复');
rejects(fn() => trial($gen + $two, [], ['generate' => fn() => " s\t"]), '样例 1 重复');
rejects(fn() => trial($gen, [], ['generate' => fn() => " \r\n\t"]), '不能为空');
rejects(fn() => trial(['manual' => [point("\0")]]), 'UTF-8');
rejects(fn() => trial($gen, [], ['generate' => fn() => "\xff"]), 'UTF-8');
rejects(fn() => trial($two, [], ['echo' => fn() => "\0"]), 'UTF-8');
rejects(fn() => trial($two, [], ['echo' => fn() => ['status' => 'tle']]), '样例 1 的标程运行超时');
rejects(fn() => trial($two + ['validator' => program('v')], [], [
    'v' => fn(string $text) => $text === "s\n" ? '' : ['status' => 're', 'detail' => "非正整数\n" . str_repeat('错', 999)],
]), '正式点 1 的校验器运行失败，非正整数');
rejects(fn() => trial(['generator' => program('g'), 'seeds' => 'seed 9'], [], [
    'g' => fn() => ['status' => 'ole'],
]), '参数 seed 9');
rejects(fn() => trial([], [point('answer')]), '答案与标程输出不一致');
rejects(fn() => trial($two + ['solution' => program('echo')], [point('1 23', true, '12 3')]), '样例 1');
foreach ([['1', '1.0'], ['É', 'é'], ['ab', 'a b']] as [$input, $answer]) {
    rejects(fn() => trial(['manual' => [point($input, false, $answer)]]), '答案与标程输出不一致');
}

$hundred = array_map(static fn(int $i) => point((string)$i), range(1, 100));
check(count(trial(['manual' => $hundred])['cases']) === 100, '恰好 100 点应通过');
rejects(fn() => trial($gen + ['manual' => $hundred]), '100');
$large = str_repeat('x', 8 * 1024 * 1024);
$full = [point($large, true, $large), point(str_repeat('y', strlen($large)), false, str_repeat('y', strlen($large)))];
check(trial([], $full)['report']['passed'], '恰好 8 MiB 单文件及 32 MiB 合计应通过');
rejects(fn() => trial(['manual' => [point($large)]]), '8 MiB');
rejects(fn() => trial($two, [], ['echo' => fn() => $large . 'x']), '8 MiB');
check(!trial($two + ['trials' => [program('big', 'wa')]], [], ['big' => fn() => $large . 'x'])['report']['passed'],
    '输出过大的对拍程序不能视作 WA');
rejects(fn() => trial($two, $full), '32 MiB');
rejects(fn() => trial(['manual' => [point('1'), point('2')]], [$full[0]], ['echo' => fn() => $large]), '32 MiB');

echo "试判逻辑离线回归通过。\n";
