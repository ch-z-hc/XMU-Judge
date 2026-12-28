<?php declare(strict_types=1);

use App\Service\{XmuAssistJobs, XmuAssistModel, XmuBuildJobs, XmuProblemReview, XmuProblemTrial, XmuReviewEvidence,
    XmuReviewPrivacy, XmuTrialException};

foreach (['XmuAssistJobs', 'XmuAssistModel', 'XmuBuildJobs', 'XmuProblemReview', 'XmuProblemTrial',
          'XmuReviewEvidence', 'XmuReviewPrivacy', 'XmuReviewStatement', 'XmuTrialException'] as $name) {
    require_once __DIR__ . "/../extension/src/Service/$name.php";
}

function checkRepair(bool $valid, string $message): void
{
    if (!$valid) {
        throw new RuntimeException($message);
    }
}

$empty = ['lang' => 'py3', 'code' => ''];
$draft = XmuBuildJobs::draft(XmuAssistJobs::encode([
    'solution' => ['lang' => 'py3', 'code' => 'print(0)'], 'validator' => $empty, 'generator' => $empty,
    'manual' => [['input' => '2', 'output' => '', 'sample' => false]], 'trials' => [], 'keep' => 'all', 'seeds' => '',
]));
$point = ['input' => '3', 'output' => '6', 'reason' => '三的两倍'];
$reply = static function (array $edits = [], array $extraTests = []): array {
    $changes = [];
    foreach ($edits as $path => $value) {
        $changes[] = compact('path', 'value') + ['reason' => '修改'];
    }
    return compact('changes', 'extraTests') + ['summary' => '检查', 'questions' => []];
};
$failure = ['passed' => false, 'error' => '答案有误', 'kind' => 'WA', 'target' => ['source' => 'solution']];
$ok = ['passed' => true, 'evidence' => 'original'];
$never = static fn() => throw new RuntimeException('不应执行此回调');
$repair = static function (callable $ask, callable $verify, array $extra = []) use ($draft, $failure, $never): array {
    return XmuProblemReview::repair($extra + ['draft' => $draft, 'trial' => $failure, 'text' => [],
        'manualLimit' => 10, 'lint' => [], 'reasons' => []], false, $ask, $never, $verify,
        static fn($d) => XmuProblemTrial::validatePlan($d, []));
};

foreach (['sample', 'manual', 'extraTests', 'generator', 'seeds', 'keep', 'unknown'] as $source) {
    $target = ['source' => $source === 'extraTests' ? 'manual' : $source, 'index' => $source === 'extraTests' ? 2 : 1];
    $row = ['input' => 'DATA_IN', 'output' => 'DATA_OUT', 'sample' => $source === 'sample', 'target' => $target,
        'results' => [['verdict' => 'WA', 'difference' => 'DATA_DIFF', 'detail' => 'DATA_ACTUAL', 'diffToken' => 1]]];
    $report = ['passed' => false, 'message' => "不一致\nDATA_DIFF", 'expected' => ['AC'], 'target' => $target, 'rows' => [$row]];
    foreach ([0, 5] as $count) {
        $info = XmuReviewEvidence::assessment($report, $draft, $count, $draft);
        $example = $info['example'];
        if (in_array($source, ['keep', 'unknown'], true)) {
            checkRepair(!str_contains(serialize($info), 'DATA_') && $example['result']['diffToken'] === 1, '隐藏或未知来源泄露');
        } else {
            checkRepair(($example['result']['difference'] ?? '') === 'DATA_DIFF' && $example['result']['detail'] === 'DATA_ACTUAL'
                && $example['input'] === 'DATA_IN' && $example['output'] === 'DATA_OUT', "$source 未返回可见点的差异");
        }
    }
}

foreach (['validator' => 'validator_rejected', 'generator' => 'RE'] as $role => $kind) {
    $calls = 0;
    $repairTool = $repair(static function ($req) use ($role, $reply, &$calls) {
        checkRepair(++$calls === 1 && in_array($role, $req['editable'], true), "AI 无法补充 $role 或发生重复请求");
        return $reply([$role => 'broken']);
    }, static fn() => [
        'kind' => $kind, 'target' => ['source' => $role === 'validator' ? 'sample' : 'generator'],
    ] + $failure);
    checkRepair(!$repairTool['eligible'] && !$repairTool['passed'] && $repairTool['rounds'] === 1,
        "新建的 $role 未通过时不得采纳或自动重试");
    $fixed = $repair(static fn() => $reply([$role => 'fixed']), static fn() => $ok);
    checkRepair($fixed['eligible'] && !$fixed['passed'] && $fixed['confirmations'] === [$role],
        "新建的 $role 未要求人工核对");
    $locked = $repair(static fn() => $reply([$role => 'rewrite']), $never,
        ['draft' => [$role => ['lang' => 'py3', 'code' => 'existing']] + $draft]);
    checkRepair($locked['runOriginal'] && $locked['message'], '不能用旧诊断解锁用户已有的程序');
}

$unfilled = ['draft' => array_replace($draft, ['solution' => $empty, 'manual' => []])];
$calls = [];
$created = $repair(static function ($request) use (&$calls, $reply, $point) {
    checkRepair($request['draft']['solution']['code'] === '' && !isset($request['trial']), '空标程不能伪造失败报告');
    $calls[] = 'model';
    return $reply(['solution' => 'print(2*int(input()))'], [$point]);
}, static function ($next) use (&$calls) {
    $calls[] = 'verify';
    checkRepair(count($next['manual']) === 1 && $next['solution']['code'] !== '', '没有复测补全的候选稿');
    return ['passed' => true, 'evidence' => 'self_consistent_only'];
}, $unfilled);
checkRepair($calls === ['model', 'verify'] && $created['eligible'] && !$created['passed']
    && $created['confirmations'] === ['answers'], '空输入补全后必须验题，答案仍需本人核对');
try {
    $repair(static fn() => $reply(), $never, $unfilled);
    throw new RuntimeException('仍缺标程却启动了验题');
} catch (DomainException $e) {
    checkRepair(str_contains($e->getMessage(), '标程'), '缺少明确的空标程提示');
}

$conflict = ['example' => ['caseSource' => 'extraTests', 'target' => ['source' => 'manual', 'index' => 2]]] + $failure;
$blocked = $repair(static fn() => $reply([], [$point]), static fn() => $conflict);
checkRepair(!$blocked['eligible'] && $blocked['pauseReason'] && $blocked['draft']['solution'] === $draft['solution'],
    '补点与标程冲突后不能倒改原稿或自动重试');

$marker = 'DO_NOT_DISPLAY_2b94a02';
$guard = new XmuReviewPrivacy([['input' => $marker, 'output' => '2', 'sample' => false]]);
$attempts = 0;
$private = $repair(static function ($req) use ($guard, $marker, &$attempts) {
    ++$attempts;
    $guard->inspect(['summary' => $marker], $req);
    throw new RuntimeException('包含隐藏数据的建议未被拒收');
}, $never);
checkRepair($attempts === 1 && !str_contains(serialize($private), $marker) && $private['runOriginal']
    && $private['message'], '拒收后重复发送、暴露隐藏数据或没有保留原稿');
$cancel = new DomainException('取消', 409);
try {
    $repair(static fn() => throw $cancel, $never);
    throw new RuntimeException('取消后仍在重试');
} catch (DomainException $e) {
    checkRepair($e === $cancel, '非检测命中异常被吞掉');
}

$context = ['samples' => [], 'draft' => $draft, 'text' => ['description' => '求两倍。'],
    'trial' => ['target' => ['source' => 'trial', 'index' => 1], 'stderr' => 'PRIVATE_REFERENCE']];
$context['draft']['trials'] = [
    ['expected' => 'ac', 'lang' => 'py3', 'code' => 'PRIVATE_REFERENCE'],
    ['expected' => 'wa', 'lang' => 'py3', 'code' => 'print(0)'],
];
$context['draft']['manual'][0]['input'] = '5' . str_repeat('界', 86000);
$preview = XmuAssistModel::preview($context);
$first = $preview['draft']['manual'][0];
checkRepair(strlen($first['input']) <= 6000 && mb_check_encoding($first['input'], 'UTF-8') && $first['truncated']
    && $first['inputBytes'] === strlen($context['draft']['manual'][0]['input']) && $first['inputBytes'] > 250 * 1024,
    '手填大点未正确截断或破坏了实际草稿');
checkRepair(!str_contains(serialize($preview), 'PRIVATE_REFERENCE')
    && $preview['draft']['trials'][1] === $context['draft']['trials'][1]
    && $context['draft']['trials'][0]['code'] === 'PRIVATE_REFERENCE', '对拍正解隔离不完整');
$context['draft']['manual'] = array_fill(0, 100, ['input' => str_repeat("\t", 14000), 'output' => str_repeat("\n", 8000)]);
$context['samples'] = [['input' => 'abc', 'output' => 'abc', 'inputBytes' => 8192]];
$preview = XmuAssistModel::preview($context);
checkRepair(strlen(XmuAssistJobs::encode($preview)) < 220 * 1024 && count($preview['draft']['manual']) === 100
    && $preview['samples'][0]['truncated'] && $preview['draft']['manual'][99]['truncated']
    && $preview['text'] === $context['text'] && $preview['draft']['solution'] === $draft['solution'],
    '大量转义字符的预览没有适应请求限制');

$pdf = ['type' => 'pdf', 'text' => ['description' => "%PDF-1.4\n\x00PRIVATE_PDF"],
    'samples' => [['input' => '1', 'output' => '2']], 'retry' => 'OLD_DIAGNOSTIC'] + $context;
$limited = XmuAssistModel::preview($pdf);
checkRepair($limited['readOnly'] && !$limited['editable'] && !$limited['allowExtraTests']
    && in_array('text', $limited['omitted'], true) && $limited['samples'] === $pdf['samples']
    && !preg_match('/PRIVATE_PDF|PRIVATE_REFERENCE|OLD_DIAGNOSTIC/', serialize($limited)), '只读检查外发原件或旧诊断');
$unchecked = $repair(static fn() => $limited + $reply(['solution' => '猜测题意']), $never);
checkRepair($unchecked['runOriginal'] && str_contains($unchecked['message'], '正文'), '无可读题面时仍接受了 AI 修改');
foreach (['疑似比较器冲突', '时空限制冲突', '程序可能无法运行', '程序与样例不符'] as $risk) {
    $warning = $repair(static fn() => ['summary' => "{$risk}，$marker"] + $limited + $reply(['solution' => '猜测题意']), $never);
    checkRepair($warning['runOriginal'] && $warning['message'] === "AI 未检查题面正文。{$risk}，请核对。"
        && !str_contains(serialize($warning), $marker), '只读检查必须保留风险类别并丢弃模型原话');
}
try {
    $repair(static fn() => $limited + $reply(['solution' => '猜测题意']), $never, $unfilled);
    throw new RuntimeException('缺少正文和标程时仍启动了验题');
} catch (DomainException $e) {
    checkRepair(str_contains($e->getMessage(), '标程'), '缺少正文和标程时未提示补充');
}

$large = $draft;
$large['solution']['code'] = str_repeat('a', 120000);
$large['generator']['code'] = str_repeat('b', 120000);
$before = $large;
$compact = XmuAssistModel::preview(['samples' => [], 'draft' => $large, 'text' => ['description' => '求两倍。']]);
checkRepair($compact['readOnly'] && strlen(XmuAssistJobs::encode($compact)) + 1 <= 220 * 1024
    && $compact['draft']['solution'] === $large['solution'] && !isset($compact['draft']['generator'])
    && in_array('generator', $compact['omitted'], true) && $before === $large, '只读检查截断程序或更改了本地原稿');
$handoff = $repair(static fn() => $compact, $never, ['draft' => $large]);
checkRepair($handoff['runOriginal'] && str_contains($handoff['message'], '部分'), '部分预览不能修改完整原稿');
echo "AI 单次确认、空标程补全、补点冲突、隐私拒收与只读检查测试通过。\n";
