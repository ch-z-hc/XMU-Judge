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
$complete = ['validator', 'generator', 'tests', 'trial.wa', 'trial.ac'];
$code = ['validator' => 'assert 1 <= int(input()) <= 100', 'generator' => 'print(input())', 'seeds' => "5\n9",
    'trial.wa' => 'print(int(input())+1)', 'trial.ac' => 'n=int(input());print(n+n)'];
$invalid = [['input' => '0', 'reason' => '小于下界'], ['input' => "101\r\n", 'reason' => '超过上界']];
$generated = ['invalidInputs' => $invalid] + $reply($code, [$point]);
$authored = ['solution' => ['lang' => 'py3', 'code' => 'print(2*int(input()))'],
    'manual' => [['input' => '2', 'output' => '4', 'sample' => false]]] + $draft;
$seen = [];
$all = $repair(static function ($request) use ($generated, $complete, &$seen) {
    $seen[] = 'model';
    checkRepair($request['generate'] === $complete && !in_array('solution', $request['editable'], true)
        && $request['trialLanguages'] === ['trial.wa' => 'py3', 'trial.ac' => 'py3']
        && in_array('seeds', $request['editable'], true) && $request['extraTestLimit'] === 1, '未按剩余容量规划生成项');
    return $generated;
}, static function ($next) use ($authored, $code, &$seen) {
    $seen[] = 'verify';
    checkRepair(array_column($next['invalidInputs'], 'input') === ["0\n", "101\n"] && count($next['manual']) === 2
        && $next['solution'] === $authored['solution'] && $next['manual'][0] === $authored['manual'][0],
        '非法输入混入正式点或覆盖原有程序和数据');
    $compile = static fn($program) => static function ($input) use ($program, $code) {
        $n = (int)$input;
        if ($program['code'] === $code['validator'] && ($n < 1 || $n > 100)) {
            return ['status' => 're', 'exitCode' => 1];
        }
        $output = match ($program['code']) {
            $code['generator'] => $input,
            $code['trial.wa'] => (string)($n + 1),
            default => (string)(2 * $n),
        };
        return ['status' => 'ok', 'ms' => 1, 'kb' => 1, 'output' => $output];
    };
    $report = (new XmuProblemTrial())->run(['aiReview' => true] + $next, [], 1, 128, $compile, static fn() => null)['report'];
    checkRepair($report['passed'] && count($report['rows']) === 4 && $report['expected'] === ['AC', 'WA', 'AC'],
        '生成器、手填点与两种对拍未共同验题');
    return XmuReviewEvidence::assessment($report, $next, 0, $authored);
}, ['generate' => $complete, 'draft' => $authored, 'capacity' => 4, 'manualLimit' => 2]);
checkRepair($seen === ['model', 'verify'] && $all['eligible'] && !$all['passed'] && !$all['missing']
    && $all['confirmations'] === ['answers', 'validator', 'generator', 'trials'] && !isset($all['draft']['invalidInputs'])
    && $all['trial']['evidence'] === 'manual', '生成项目未经核对、重复请求或非法样例进入个人草稿');

foreach ([false, true] as $reverse) {
    $both = ['trial.wa' => $code['trial.wa'], 'trial.ac' => 'print( 0 ) # 同一份标程'];
    $same = $repair(static fn() => $reply($reverse ? array_reverse($both) : $both), $never, ['generate' => $complete]);
    checkRepair($same['runOriginal'] && $same['message'], '对拍程序顺序导致同一份标程被当作新正解');
}
$cards = ['trials' => [['lang' => 'cpp23', 'code' => '', 'expected' => 'ac'],
    ['lang' => 'py3', 'code' => 'slow', 'expected' => 'tle']]] + $draft;
$filled = $repair(static function ($request) use ($reply, $code) {
    checkRepair($request['trialLanguages']['trial.ac'] === 'cpp23', '未保留空对拍卡片的语言');
    return $reply(['trial.wa' => $code['trial.wa'], 'trial.ac' => 'int main(){return 1;}']);
}, static fn() => $ok, ['generate' => ['trial.wa', 'trial.ac'], 'draft' => $cards]);
checkRepair(array_column($filled['draft']['trials'], 'expected') === ['ac', 'tle', 'wa']
    && $filled['draft']['trials'][1] === $cards['trials'][1]
    && XmuReviewEvidence::source($cards, $filled['draft'], 0) === 'none', '新增正解冒充独立证据或覆盖已有对拍');

$locked = $repair(static function ($request) use ($reply) {
    checkRepair(!$request['generate'] && !$request['allowExtraTests'] && $request['editable'] === ['solution'],
        '未尊重作者取消的生成项');
    return $reply(['validator' => 'assert int(input())']);
}, $never, ['generate' => []]);
checkRepair($locked['runOriginal'] && $locked['message'], '取消生成后仍添加校验器');
$legacy = $repair(static function ($request) use ($reply, $code) {
    checkRepair(!isset($request['generate']) && $request['allowExtraTests']
        && in_array('generator', $request['editable'], true), '旧页面省略生成项后失去原检查能力');
    return $reply(['generator' => $code['generator'], 'seeds' => $code['seeds']]);
}, static fn() => $ok);
checkRepair($legacy['eligible'] && $legacy['draft']['seeds'] === $code['seeds'], '旧检查不能生成原有建议');
$corrected = $repair(static function ($request) use ($reply) {
    checkRepair(in_array('solution', $request['editable'], true), '默认启用输入校验器后失去原有纠错能力');
    return $reply(['solution' => 'print(int(input())*2)']);
}, static fn() => $ok, ['generate' => ['validator']]);
checkRepair($corrected['eligible'] && str_contains($corrected['summary'], '未生成输入校验器'), '漏项未明确告知');
$partial = $repair(static fn() => $reply(['validator' => $code['validator'], 'generator' => $code['generator'],
    'trial.wa' => $code['trial.wa']]), static fn() => $ok, ['generate' => $complete]);
checkRepair($partial['eligible'] && $partial['confirmations'] === ['trials'] && $partial['draft']['validator'] === $empty
    && $partial['draft']['generator'] === $empty && str_contains($partial['missing'], '生成器'), '不完整工具丢失了其余有效建议');
$full = $repair(static function ($request) use ($invalid, $code, $reply) {
    checkRepair($request['freeSlots'] === 0 && !$request['allowExtraTests']
        && $request['generate'] === ['validator', 'trial.wa', 'trial.ac'], '满数据时生成项错误');
    return ['invalidInputs' => $invalid] + $reply(['validator' => $code['validator']]);
}, static fn() => $ok, ['generate' => $complete, 'capacity' => 1]);
checkRepair($full['eligible'] && $full['confirmations'] === ['validator']
    && str_contains($full['missing'], '典型错解'), '满数据时不能补校验器或未列出缺项');
$custom = ['seeds' => " 34\r\n\r\n56 \n"] + $authored;
$seeded = $repair(static function ($request) use ($reply, $code, $custom) {
    checkRepair($request['draft']['seeds'] === $custom['seeds'] && in_array('generator', $request['editable'], true)
        && !in_array('seeds', $request['editable'], true), '没有沿用已有参数或仍允许改写');
    return $reply(['generator' => $code['generator']]);
}, static function ($candidate) use ($ok) {
    XmuProblemTrial::validatePlan($candidate, []);
    return $ok;
}, ['generate' => ['generator'], 'draft' => $custom, 'capacity' => 3]);
checkRepair($seeded['eligible'] && $seeded['draft']['seeds'] === $custom['seeds'], '未复用已有生成参数');
$rewrite = $repair(static fn() => $reply(['generator' => $code['generator'], 'seeds' => '1']), $never,
    ['generate' => ['generator'], 'draft' => $custom]);
checkRepair($rewrite['runOriginal'] && $rewrite['message'], '新增生成器时改写了用户参数');
foreach (['invalid_accepted', 'invalid_failed'] as $kind) {
    $error = XmuReviewEvidence::failure(new XmuTrialException($marker, ['source' => 'validator'],
        ['kind' => $kind, 'invalidIndex' => 2]), 1);
    checkRepair(str_contains(XmuReviewEvidence::pause($error, 0), '非法样例 2')
        && !str_contains($error['error'], $marker), '非法样例错误未正确定位或外泄');
}
echo "AI 单次确认、生成程序、补点冲突、隐私拒收与只读检查测试通过。\n";
