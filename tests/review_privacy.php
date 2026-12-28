<?php declare(strict_types=1);

use App\Service\XmuReviewPrivacy;

require_once __DIR__ . '/../extension/src/Service/XmuReviewPrivacy.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function blocked(callable $operation, string $marker): void
{
    try {
        $operation();
    } catch (DomainException $error) {
        check($error->getCode() === XmuReviewPrivacy::MATCHED && !str_contains($error->getMessage(), $marker),
            '命中原因错误或原文进入了提示');
        return;
    }
    throw new RuntimeException('未拦截隐藏点片段');
}

$boundaries = [
    '1 2 3 4 5 6 7', '0 0 0 0 0 0 0', '-1 -1 -1 -1 -1', '9 0 1 0 1 -1 9', '87 75 63 51 39 27',
    '2147483647 2147483647 2147483647 2147483647 2147483647', str_repeat('字', 14),
    '1000000000000', '1000000000000000000', '1099511627776', '-9223372036854775808',
    '9223372036854775807', 'aaaaaaaaaaaa', '测试数据应符合题意', str_repeat('0 ', 65536),
    "L 0.500000000000000\nL 1.000000000000", '2.2500000000000', '0.000000000000',
    'cout << "L 0.500000000000000\n";', 'p = 1.000000000000L;', '"0.125000000000",',
    '0.000000000000001', '0.999999999999999', '0.000000000100000', '0.999999999900000',
    'A 6 2 3 4 5 6 7', 'O 7 3 4 5 6 7 8 9',
];
$marker = 'SECRET_TOKEN_9f3a81c2';
$reads = $progress = 0;
$loader = static function () use (&$reads, $boundaries, $marker): array {
    ++$reads;
    return ['input' => implode("\n", $boundaries), 'output' => "$marker\n"];
};
$cases = [['sample' => true, 'load' => static fn() => throw new RuntimeException('不应加载样例')],
    ['sample' => false, 'load' => $loader]];
$tick = static function () use (&$progress): void { ++$progress; };
$job = new XmuReviewPrivacy($cases);
$job->inspect(['extraTests' => $boundaries], [], $tick);
$job->inspect(['summary' => $marker], ['samples' => [$marker]], $tick);
check(!$reads && !$progress, '常见边界或已知原文触发了扫描');

$safe = 'UNSEEN_CONSTANT_2026';
for ($i = 0; $i < 8; ++$i) {
    $job->inspect(['changes' => [['value' => $safe]]], [], $tick);
}
check($reads === 1 && $progress === 1, '重复建议反复加载或扫描');
$job->inspect(['summary' => 'SECOND_CONSTANT_2026'], [], $tick);
check($reads === 1 && $progress === 2, '新特征未核对或未复用已载入的小文件');
for ($i = 0; $i < 2; ++$i) {
    blocked(fn() => $job->inspect(['questions' => [['options' => [['impact' => $marker]]]]], []), $marker);
}
check($reads === 1, '拒收后重复读取了缓存中的文件');
$context = ['extraTestLimit' => 3];
$good = ['input' => '3', 'output' => '6', 'reason' => '奇数'];
$bad = ['reason' => $marker] + $good;
$reply = ['extraTests' => [$bad, $good], 'changes' => [['path' => 'generator', 'value' => 'print(5)']]];
$filtered = $job->checkedReply($reply, $context, $tick);
check($filtered['extraTests'] === [$good] && $filtered['changes'] === $reply['changes']
    && !str_contains(serialize($filtered), $marker), '边界数据命中时未隔离整项或丢弃了其余材料');
$filtered = $job->checkedReply(['extraTests' => [$bad]] + $reply, $context, $tick);
check(!$filtered['extraTests'] && $filtered['changes'] === $reply['changes'], '拦截边界数据后丢失程序');
blocked(fn() => $job->checkedReply(['extraTests' => [$bad]], $context, $tick), $marker);
blocked(fn() => $job->checkedReply(['summary' => $marker] + $reply, $context, $tick), $marker);
blocked(fn() => $job->checkedReply($reply, ['repair' => ['manualIndex' => 1]] + $context, $tick), $marker);
blocked(fn() => $job->checkedReply(['changes' => [['value' => $marker]]] + $reply, $context, $tick), $marker);
foreach (['invalidInputs' => 'validator', 'checkerTests' => 'checker'] as $field => $path) {
    $mixed = [$field => [$bad, $good], 'extraTests' => [$bad],
        'changes' => [['path' => $path, 'value' => 'safe()']]];
    $filtered = $job->checkedReply($mixed, $context, $tick);
    check($filtered[$field] === [$good] && !$filtered['extraTests'] && !str_contains(serialize($filtered), $marker),
        '自测和边界同时命中时应逐组剔除，保留安全自测');
    blocked(fn() => $job->checkedReply([$field => [$bad]] + $mixed, $context, $tick), $marker);
}
foreach ([$safe, 'test.03/hidden-92!x', '8746039712356', '312 145 587 241 832', '1 9 2 5 6 3 8 4 7 0',
          '0.135792468013579', '987654321.500000000000', '500000000000000', 'a1.500000000000',
          '0.123456789012345', '0.000000000125730', '0.999999999888881', '7.000000000000id',
          '6 2 3 7 4 6 5', '6 102 103 104 105 106 107',
          '1 2 3 4 5 6 7 8 9 1 3 5', '务必确保这个长句子不会出现在外部请求中'] as $token) {
    $case = ['sample' => false, 'input' => "41\n$token\n", 'output' => 'yes'];
    blocked(fn() => XmuReviewPrivacy::check(['summary' => $token], [], [$case]), $token);
}
$many = array_map(static fn(int $i) => "CONSTANT_NUMBER_$i", range(1, 150));
$many[] = $marker;
$stream = static function () use ($marker): iterable {
    yield ['sample' => false, 'input' => '3', 'output' => '5'];
    yield ['sample' => false, 'input' => $marker, 'output' => '6'];
};
blocked(fn() => XmuReviewPrivacy::check(['changes' => $many], [], $stream()), $marker);

// 大点的首轮读取只保留字节集合。有可能匹配的新增数字不能跳过。
$bigReads = 0;
$number = '8746039712356';
$large = new XmuReviewPrivacy([['sample' => false, 'load' => static function () use (&$bigReads, $number): array {
    ++$bigReads;
    return ['input' => str_repeat('0', 32 * 1024 * 1024), 'output' => $number];
}]]);
$large->inspect(['summary' => $safe], []);
$large->inspect(['summary' => 'ANOTHER_STRING_2026'], []);
check($bigReads === 1, '字节集合已排除的新特征仍重复读取大文件');
blocked(fn() => $large->inspect(['extraTests' => [['output' => $number]]], []), $number);
check($bigReads === 2, '大文件未按需重新核对');

$cancel = static fn() => throw new DomainException('已取消检查。');
foreach ([
    fn() => $job->inspect(['summary' => "\xff"], []),
    fn() => $job->inspect(['summary' => $marker], [], $cancel),
    fn() => XmuReviewPrivacy::check(['summary' => $marker], [], [['sample' => false, 'load' => $cancel]]),
    fn() => XmuReviewPrivacy::check(['summary' => $marker], [], [['sample' => false, 'input' => '0']]),
] as $operation) {
    try {
        $operation();
    } catch (DomainException $error) {
        check($error->getCode() !== XmuReviewPrivacy::MATCHED, '取消、数据缺失或匹配失败不应让模型重试');
        continue;
    }
    throw new RuntimeException('检查不完整时错误放行');
}
blocked(fn() => $job->inspect(['summary' => $marker], []), $marker);

echo "AI 建议中的常见边界、隐藏特征拦截和单任务扫描复用测试通过。\n";
