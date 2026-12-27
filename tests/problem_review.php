<?php declare(strict_types=1);

use App\Service\{XmuAssistJobs, XmuBuildJobs, XmuProblemReview};

foreach (['XmuBuildJobs', 'XmuAssistJobs', 'XmuProblemReview'] as $service) {
    require_once __DIR__ . "/../extension/src/Service/$service.php";
}

function ensure(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

function rejected(callable $test, string $reason): void
{
    try {
        $test();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException($reason);
}

$text = array_fill_keys(array_keys(XmuProblemReview::SECTIONS), '原文');
$empty = ['lang' => 'py3', 'code' => ''];
$draft = XmuBuildJobs::draft(XmuAssistJobs::encode([
    'solution' => ['lang' => 'py3', 'code' => 'print(0)'],
    'generator' => $empty, 'validator' => $empty, 'seeds' => '', 'keep' => 'all',
    'manual' => [['input' => '2', 'output' => '', 'sample' => false]],
    'trials' => [['expected' => 'wa', 'code' => 'print(3)', 'lang' => 'py3']],
]));
$reply = ['summary' => '检查', 'concerns' => [], 'changes' => [], 'extraTests' => []];
$edit = static fn(string $path, string $value = '新值') => ['path' => $path, 'value' => $value, 'reason' => '修正'];
$propose = static fn(array $changes, bool $editable = true, array $extra = []) => XmuProblemReview::propose(
    ['changes' => $changes, 'extraTests' => $extra] + $reply, $text, $draft, $editable
);
$point = ['input' => '3', 'output' => '6', 'reason' => '小规模独立答案'];
$proposal = $propose([$edit('description'), $edit('solution', 'print(2*int(input()))'), $edit('trials.0.code')], true, [$point]);
ensure($proposal['text']['description'] === '新值' && $proposal['draft']['trials'][0]['expected'] === 'wa', '变更未按字段处理');
ensure($proposal['draft']['manual'][0] === $draft['manual'][0] && !$proposal['draft']['manual'][1]['sample'], '不能改动旧数据或公开新增数据');
ensure($text['description'] === '原文' && $draft['solution']['code'] === 'print(0)', '原稿被修改');
foreach (['title', 'time_limit', 'memory_limit', 'keep', 'base', 'sample', 'check', 'manual.0.output',
          'trials.0.expected', 'trials.1.code', 'trials.00.code', 'solution.lang', 'trials.0.code.extra'] as $key) {
    rejected(fn() => $propose([$edit($key)]), "不允许修改 $key");
}
rejected(fn() => $propose([$edit('description')], false), '不能修改锁定的题面');
rejected(fn() => $propose([$edit('solution'), $edit('solution')]), '拒绝重复编辑');
foreach (["\0", " \n", str_repeat('X', 131073)] as $code) {
    rejected(fn() => $propose([$edit('solution', $code)]), '拒绝异常程序');
}
rejected(fn() => $propose([], true, [['output' => ''] + $point]), '新增点必须提供答案');
rejected(fn() => $propose([], true, array_fill(0, 11, $point)), '拒绝一次添加过多数据');

$row = static fn(bool $sample, string ...$verdicts) =>
    ['sample' => $sample, 'results' => array_map(static fn($verdict) => compact('verdict'), $verdicts)];
$report = ['passed' => true, 'rows' => [$row(false, 'AC', 'WA')]];
$assess = static fn(array $draft, int $original = 0) => XmuProblemReview::assessment($report, $draft, $original)['passed'];
ensure(!$assess($draft), '未提供独立答案时不能自证通过');
ensure($assess($proposal['draft']) && $assess($draft, 1), '可用手填答案或原数据核对');
$second = $draft;
$second['trials'][] = $draft['solution'] + ['expected' => 'ac'];
ensure(!$assess($second), '重复标程不能作为独立正解');
$second['trials'][1]['code'] = 'print(2*int(input()))';
ensure($assess($second), '独立正解应可用作对拍');
$bad = ['passed' => false, 'issues' => ['第二份程序未通过'], 'target' => ['source' => 'trial', 'index' => 2],
    'expected' => ['AC', 'WA', 'AC'], 'rows' => [$row(false, 'AC', 'WA', 'AC'), $row(false, 'AC', 'AC', 'WA')]];
$review = XmuProblemReview::assessment($bad, $second, 2);
ensure(!$review['passed'] && $review['example'] === $bad['rows'][1], '预期 WA 不应掩盖真正的错误');
$bad['target'] = ['source' => 'data'];
ensure(!isset(XmuProblemReview::assessment($bad, $second, 2)['example']), '未区分错解时不能给出无关反例');
echo "单题检查的修改范围、独立答案与反例定位测试通过。\n";
