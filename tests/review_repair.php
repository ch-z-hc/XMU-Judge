<?php declare(strict_types=1);

use App\Service\{XmuAssistJobs, XmuAssistModel, XmuBuildJobs, XmuProblemReview, XmuProblemTrial, XmuReviewEvidence,
    XmuReviewPrivacy, XmuStatementLint, XmuTrialException};

foreach (['XmuAssistJobs', 'XmuAssistModel', 'XmuBuildJobs', 'XmuProblemReview', 'XmuProblemTrial',
          'XmuReviewEvidence', 'XmuReviewPrivacy', 'XmuReviewStatement', 'XmuStatementLint', 'XmuTrialException'] as $name) {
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
    return compact('changes', 'extraTests') + ['summary' => '检查', 'questions' => [], 'checkerTests' => [],
        'comparison' => ['mode' => 'standard', 'reason' => '输出唯一。']];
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

$complete = ['validator', 'generator', 'tests', 'trial.wa', 'trial.ac'];
$code = ['validator' => 'assert 1 <= int(input()) <= 100', 'generator' => 'print(input())', 'seeds' => "5\n9",
    'trial.wa' => 'print(int(input())+1)', 'trial.ac' => 'n=int(input());print(n+n)'];
$invalid = [['input' => '0', 'reason' => '小于下界'], ['input' => "101\r\n", 'reason' => '超过上界']];
$boundary = ['source' => 'manual', 'index' => 1, 'reason' => '第一个手填点覆盖下界。'];
$ready = $draft;
$ready['manual'][0]['output'] = '4';
$ready['generator']['code'] = $code['generator'];
$ready['seeds'] = $code['seeds'];
$ready['validator']['code'] = $code['validator'];
foreach (['wa', 'ac'] as $expected) {
    $ready['trials'][] = ['lang' => 'py3', 'code' => $code['trial.' . $expected], 'expected' => $expected];
}
foreach (['validator' => 'validator_rejected', 'generator' => 'RE'] as $role => $kind) {
    $needs = ['draft' => [$role => $empty] + $ready];
    $fix = static fn(string $value) => ['boundary' => $boundary, 'invalidInputs' => $invalid] + $reply([$role => $value]);
    $calls = 0;
    $repairTool = $repair(static function ($req) use ($role, $fix, &$calls) {
        checkRepair(++$calls === 1 && in_array($role, $req['editable'], true), "AI 无法补充 $role 或发生重复请求");
        return $fix('broken');
    }, static fn() => [
        'kind' => $kind, 'target' => ['source' => $role === 'validator' ? 'sample' : 'generator'],
    ] + $failure, $needs);
    checkRepair(!$repairTool['eligible'] && !$repairTool['passed'] && $repairTool['rounds'] === 1,
        "新建的 $role 未通过时不得采纳或自动重试");
    $fixed = $repair(static fn() => $fix('fixed'), static fn() => $ok, $needs);
    checkRepair($fixed['eligible'] && !$fixed['passed'] && $fixed['confirmations'] === [$role],
        "新建的 $role 未要求人工核对");
    $locked = $repair(static fn() => $fix('rewrite'), $never, ['draft' => $ready]);
    checkRepair($locked['runOriginal'] && $locked['message'], '不能用旧诊断解锁用户已有的程序');
}

$unfilled = ['draft' => array_replace($draft, ['solution' => $empty, 'manual' => []])];
$calls = [];
$created = $repair(static function ($request) use (&$calls, $reply, $point, $code, $invalid) {
    checkRepair($request['draft']['solution']['code'] === '' && !isset($request['trial']), '空标程不能伪造失败报告');
    $calls[] = 'model';
    return ['invalidInputs' => $invalid] + $reply(['solution' => 'print(2*int(input()))'] + $code, [$point]);
}, static function ($next) use (&$calls) {
    $calls[] = 'verify';
    checkRepair(count($next['manual']) === 1 && $next['solution']['code'] !== '', '没有复测补全的候选稿');
    return ['passed' => true, 'evidence' => 'self_consistent_only'];
}, $unfilled);
checkRepair($calls === ['model', 'verify'] && $created['eligible'] && !$created['passed']
    && $created['confirmations'] === ['answers', 'validator', 'generator', 'trials'], '空输入补全后必须验题，答案仍需本人核对');
$noSolution = $repair(static fn() => $reply(), $never, $unfilled);
checkRepair(!$noSolution['eligible'] && str_contains($noSolution['pauseReason'], '标程'), '缺少明确的空标程提示');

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
checkRepair($attempts === 1 && !str_contains(serialize($private), $marker) && !$private['eligible']
    && $private['pauseReason'] === XmuProblemReview::PRIVACY_REJECTED && $private['draft'] === $draft,
    '拒收后重复发送、暴露隐藏数据或没有保留原稿');
$lookalike = $repair(static fn() => ['comparison' => $private['comparison']], $never);
checkRepair($lookalike['pauseReason'] !== $private['pauseReason'] && !$lookalike['eligible'],
    '模型的判题提示不能冒充本机隐私检查结果');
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
    checkRepair($warning['runOriginal'] && $warning['message'] === "AI 未检查题面正文。未补全程序或核对判题方式，沿用原规则。{$risk}，请核对。"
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
$generated = ['invalidInputs' => $invalid] + $reply($code, [$point]);
$authored = ['solution' => ['lang' => 'py3', 'code' => 'print(2*int(input()))'],
    'manual' => [['input' => '2', 'output' => '4', 'sample' => false]]] + $draft;
$seen = [];
$all = $repair(static function ($request) use ($generated, $complete, &$seen) {
    $seen[] = 'model';
    checkRepair($request['generate'] === $complete && in_array('solution', $request['editable'], true)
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
    $same = $repair(static fn() => $reply($reverse ? array_reverse($both) : $both), static fn() => $ok);
    checkRepair(!$same['eligible'] && $same['draft']['solution'] === $draft['solution']
        && $same['draft']['trials'] === [['lang' => 'py3', 'code' => $code['trial.wa'], 'expected' => 'wa']]
        && str_contains($same['missing'], '对拍正解') && !str_contains($same['missing'], '典型错解'),
        '对拍程序顺序导致同一份标程被当作新正解，或丢弃了有效错解');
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

foreach ([[], ['generate' => []], ['generate' => ['validator']]] as $legacy) {
    $mandatory = $repair(static function ($request) use ($reply, $complete) {
        checkRepair($request['generate'] === $complete && $request['needAnswer'] && $request['allowExtraTests'],
            '未按服务端规则自动补齐所有适用项目');
        return $reply();
    }, static fn() => $ok, $legacy);
    checkRepair(!$mandatory['eligible'] && !$mandatory['passed'] && $mandatory['trial']['passed']
        && str_contains($mandatory['missing'], '典型错解') && str_contains($mandatory['missing'], '边界数据'),
        '缺项后未复测原稿，或在缺项时宣告成功');
}
$corrected = $repair(static function ($request) use ($reply) {
    checkRepair(in_array('solution', $request['editable'], true), '默认启用输入校验器后失去原有纠错能力');
    return $reply(['solution' => 'print(int(input())*2)']);
}, static fn() => $ok, ['generate' => ['validator']]);
checkRepair(!$corrected['eligible'] && str_contains($corrected['missing'], '输入校验器')
    && $corrected['draft']['solution']['code'] !== $draft['solution']['code'], '漏项未明确告知或丢失了原纠错建议');
$partial = $repair(static fn() => $reply(['validator' => $code['validator'], 'generator' => $code['generator'],
    'trial.wa' => $code['trial.wa']]), static fn() => $ok, ['generate' => $complete]);
checkRepair(!$partial['eligible'] && $partial['confirmations'] === ['trials'] && $partial['draft']['validator'] === $empty
    && $partial['draft']['generator'] === $empty && str_contains($partial['missing'], '生成器'), '不完整工具丢失了其余有效建议');
$full = $repair(static function ($request) use ($invalid, $code, $reply) {
    checkRepair($request['freeSlots'] === 0 && !$request['allowExtraTests']
        && $request['generate'] === ['validator', 'trial.wa', 'trial.ac'], '满数据时生成项错误');
    return ['invalidInputs' => $invalid] + $reply(array_diff_key($code, array_flip(['generator', 'seeds'])));
}, static fn() => $ok, ['generate' => $complete, 'capacity' => 1]);
checkRepair($full['eligible'] && $full['confirmations'] === ['validator', 'trials']
    && !$full['missing'] && str_contains($full['notice'], '容量'), '满数据时不能补校验器和对拍或未说明容量限制');
$custom = ['seeds' => " 34\r\n\r\n56 \n", 'generator' => $empty] + $ready;
$seeded = $repair(static function ($request) use ($reply, $code, $custom) {
    checkRepair($request['draft']['seeds'] === $custom['seeds'] && in_array('generator', $request['editable'], true)
        && !in_array('seeds', $request['editable'], true), '没有沿用已有参数或仍允许改写');
    return $reply(['generator' => $code['generator']]);
}, static function ($candidate) use ($ok) {
    XmuProblemTrial::validatePlan($candidate, []);
    return $ok;
}, ['generate' => ['generator'], 'draft' => $custom, 'capacity' => 3]);
checkRepair($seeded['eligible'] && $seeded['draft']['seeds'] === $custom['seeds'], '未复用已有生成参数');
$rewrite = $repair(static fn() => $reply(['generator' => $code['generator'], 'seeds' => '1']), static fn() => $ok,
    ['generate' => ['generator'], 'draft' => $custom]);
checkRepair(!$rewrite['eligible'] && $rewrite['draft']['seeds'] === $custom['seeds'], '新增生成器时改写了用户参数');

foreach (['manual', 'generator'] as $source) {
    $existing = $repair(static function ($request) use ($source, $boundary, $reply) {
        checkRepair($request['generate'] === ['tests'] && !$request['needAnswer'], '复查时重复生成已有程序');
        return ['boundary' => ['source' => $source] + $boundary] + $reply();
    }, $never, ['draft' => $ready]);
    checkRepair($existing['runOriginal'] && !$existing['message'], '已有可见覆盖依据时重复增补');
}
foreach ([[], ['index' => 9] + $boundary, ['reason' => ''] + $boundary, ['source' => 'secret'] + $boundary,
          ['source' => 'added'] + $boundary] as $unsupported) {
    $pending = $repair(static fn() => ['boundary' => $unsupported] + $reply(), static fn() => $ok,
        ['draft' => $ready, 'originalTests' => 5]);
    checkRepair(!$pending['eligible'] && str_contains($pending['missing'], '边界数据'), '仅靠隐藏点数量免除边界核对');
}
$public = $ready;
$public['manual'][0]['sample'] = true;
$pending = $repair(static fn() => ['boundary' => $boundary] + $reply(), static fn() => $ok, ['draft' => $public]);
checkRepair(!$pending['eligible'] && str_contains($pending['missing'], '边界数据'), '仅有样例却确认了边界覆盖');
$reuse = (new ReflectionMethod(XmuProblemReview::class, 'reusePoints'))->getClosure(null);
$wrong = ['output' => '42'] + $point;
$loaded = ['sample' => false, 'load' => static fn() => $point];
checkRepair($reuse([$point], [$loaded], static fn() => null) === []
    && $reuse([$wrong], [$loaded], static fn() => null) === [$wrong]
    && $reuse([$point], [['sample' => true] + $point], $never) === [$point]
    && $reuse([$point], [['input' => "3\n", 'sample' => false] + $point], static fn() => null) === [$point],
    '误删不同答案、样例或不同字节的输入');
foreach ([$point, $wrong, ['input' => "3\n"] + $point] as $duplicate) {
    $extra = $reuse([$point, $duplicate], [$loaded], $never);
    $rejected = $repair(static fn() => $reply([], $extra), $never);
    checkRepair($extra === [$point, $duplicate] && !$rejected['eligible'] && !$rejected['passed']
        && $rejected['trial']['kind'] === 'duplicate_input' && $rejected['trial']['manualIndex'] === 3
        && count($rejected['draft']['manual']) === 3, '重复补点被当作原点复用或丢失待修复建议');
}

$tests = [['input' => "2\n", 'answer' => '1 2', 'alternative' => '2 1', 'wrong' => '1 1', 'reason' => '排列不允许重复。']];
$special = ['comparison' => ['mode' => 'custom', 'reason' => '可输出任意排列。'],
    'checkerTests' => $tests, 'boundary' => $boundary] + $reply(['checker' => 'PRIVATE_CHECKER']);
$report = ['passed' => true, 'rows' => [['sample' => false]], 'privateChecker' => true,
    'reportOnly' => true, 'currentData' => false, 'checkerTests' => count($tests)];
$calls = [];
$new = $repair(static function ($request) use (&$calls, $special) {
    $calls[] = 'model';
    checkRepair($request['checkerMode'] === 'auto' && $request['checkerSource'] === 'standard'
        && in_array('checker', $request['editable'], true), '没有自动检查是否需要特判');
    return $special;
}, static function ($candidate) use (&$calls, $report, $ready, $tests) {
    $calls[] = 'verify';
    checkRepair($candidate['checker']['tests'] === $tests && $candidate['manual'] === $ready['manual'],
        '特判自测未进入本地候选稿或混入正式点');
    return XmuReviewEvidence::assessment($report, $candidate, 0, $ready);
}, ['draft' => $ready]);
checkRepair($calls === ['model', 'verify'] && $new['eligible'] && !$new['passed']
    && $new['confirmations'] === ['checker'] && $new['trial']['checkerTests'] === 1, '特判未经人工核对或重复请求');
$privateDraft = $new['draft'];
$preview = XmuAssistModel::preview(['draft' => $privateDraft, 'text' => ['description' => '输出排列'],
    'samples' => [], 'checkerTests' => $tests]);
checkRepair(!isset($preview['draft']['checker']) && !isset($preview['checkerTests'])
    && !str_contains(serialize($preview), 'PRIVATE_CHECKER'), '判题器或自测外发');
foreach ([['draft' => $privateDraft], ['draft' => $ready, 'checkerSource' => 'problem']] as $state) {
    $same = $repair(static function ($request) use ($state, $reply, $boundary) {
        checkRepair($request['checkerMode'] === 'existing' && $request['checkerSource'] === ($state['checkerSource'] ?? 'draft')
            && !in_array('checker', $request['editable'], true) && !isset($request['draft']['checker']),
            '已配置的判题器未保护');
        return ['comparison' => ['mode' => 'existing', 'reason' => '沿用现有规则。'], 'boundary' => $boundary] + $reply();
    }, $never, $state);
    checkRepair($same['runOriginal'], '已配置的判题器无法原样验题');
    $replacement = $repair(static fn() => $special, $never, $state);
    checkRepair(!$replacement['eligible'] && $replacement['draft'] === $state['draft'], '覆盖了已有的特判');
}
foreach ([['privateChecker' => false], ['checkerTests' => 0], ['currentData' => true], ['reportOnly' => false]] as $bad) {
    $result = XmuReviewEvidence::assessment($bad + $report, $privateDraft, 1, $ready);
    checkRepair(!$result['passed'] && $result['kind'] === 'checker_failed', '没有完整特判自测就认可通过');
}
foreach (['uncertain', 'unsupported', 'unknown', null, 'standard', 'existing'] as $mode) {
    $rejected = $repair(static fn() => ['comparison' => ['mode' => $mode, 'reason' => '输出规则不明确。']] + $special,
        $never, ['draft' => $ready]);
    checkRepair(!$rejected['eligible'] && $rejected['pauseReason'] && empty($rejected['runOriginal']),
        '判题依据冲突或未确定却按普通比较通过');
}
foreach ([['changes' => []], ['checkerTests' => []], ['checkerTests' => [['alternative' => '1    2'] + $tests[0]]]] as $bad) {
    $rejected = $repair(static fn() => $bad + $special, $never, ['draft' => $ready]);
    checkRepair(!$rejected['eligible'] && $rejected['pauseReason'] && empty($rejected['runOriginal']),
        '未收到可用特判时仍回退普通比较');
}
$newIssue = $repair(static fn() => ['checkerTests' => $tests, 'comparison' => $special['comparison'],
    'invalidInputs' => $invalid] + $reply(['checker' => 'PRIVATE_CHECKER', 'solution' => 'reference'] + $code, [$point]),
    static fn($candidate) => XmuReviewEvidence::assessment($report, $candidate, 0, $unfilled['draft']), $unfilled);
checkRepair($newIssue['eligible'] && !$newIssue['passed'] && $newIssue['trial']['evidence'] === 'self_consistent_only'
    && $newIssue['confirmations'] === ['answers', 'validator', 'generator', 'trials', 'checker'],
    '新题的判题器自测或同次生成的正解冒充独立证据');

foreach (['invalid_accepted', 'invalid_failed'] as $kind) {
    $error = XmuReviewEvidence::failure(new XmuTrialException($marker, ['source' => 'validator'],
        ['kind' => $kind, 'invalidIndex' => 2]), 1);
    checkRepair(str_contains(XmuReviewEvidence::pause($error, 0), '非法样例 2')
        && !str_contains($error['error'], $marker), '非法样例错误未正确定位或外泄');
}

// 旧版只有展示差异，按原稿恢复上一轮的程序、反例和三组手填点。
$diff = (new ReflectionMethod(XmuProblemReview::class, 'changes'))->getClosure(null);
$text = array_fill_keys(array_keys(XmuProblemReview::SECTIONS), '');
$extra = [$point, ['input' => '4', 'output' => '8', 'reason' => '四的两倍'],
    ['input' => '101', 'output' => '202', 'reason' => '错误的上界']];
$initial = XmuProblemReview::propose(['invalidInputs' => $invalid] + $reply($code, $extra), $text, $draft, false);
$entries = $diff($text, $text, $draft, $initial['draft'], $initial['reasons'], $initial['invalidInputs']);
$legacy = ['policy' => 4, 'statement' => false, 'questions' => [], 'changes' => $entries,
    'trialPassed' => false, 'canEdit' => false, 'comparison' => $reply()['comparison']];
$prior = XmuProblemReview::legacyCandidate($legacy, $draft);
checkRepair(count($entries) === 9 && $prior['draft'] === $initial['draft'] && $prior['invalidInputs'] === $initial['invalidInputs']
    && $prior['reasons'] == $initial['reasons'], '旧版 9 处差异未能完整恢复');
$reject = static function (callable $call): void {
    try {
        $call();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException('应拒绝无依据或越权的修复');
};

// 新题的可渲染公式只有格式提醒。空标程补齐后仍须逐项核对并明确同意。
$html = '<p>求两倍。</p><h2>输入格式</h2><p>一个整数。</p><h2>输出格式</h2><p>输出结果。</p>'
    . '<h2>数据范围</h2><p><math><semantics><annotation encoding="application/x-tex">1 \le n \le 100</annotation></semantics></math>。</p>';
$lint = (new XmuStatementLint())->lint('html', $html, $styleOnly);
$start = $unfilled + compact('text', 'lint', 'styleOnly') + ['manualLimit' => 10, 'reasons' => []];
$proposed = ['invalidInputs' => $invalid] + $reply(['solution' => 'print(2*int(input()))'] + $code, array_slice($extra, 0, 2));
$review = XmuProblemReview::repair($start, true, static fn() => $proposed, $never,
    static fn() => ['passed' => true, 'evidence' => 'self_consistent_only'], static fn($d) => XmuProblemTrial::validatePlan($d, []));
$review += ['policy' => XmuProblemReview::POLICY, 'trialPassed' => $review['trial']['passed'],
    'evidence' => $review['trial']['evidence'], 'canEdit' => true, 'statement' => false,
    'changes' => $diff($text, $text, $start['draft'], $review['draft'], $review['reasons'], $review['invalidInputs']),
    'candidate' => ['statement' => $text, 'draft' => $review['draft'], 'review' => $review['review']]];
$issue = (new ReflectionMethod(XmuAssistJobs::class, 'approval'))->getClosure(null);
$accept = (new ReflectionMethod(XmuAssistJobs::class, 'approvedCandidate'))->getClosure(null);
$requestId = str_repeat('b', 32);
$approval = $issue($review, $requestId);
checkRepair($styleOnly && count($review['changes']) === 9 && $review['eligible'] && !$review['passed'] && $approval
    && $review['confirmations'] === ['answers', 'validator', 'generator', 'trials'], '简写公式阻断完整草稿或跳过核对');
$reject(static fn() => $accept($review, $requestId, $approval, false));
foreach ([['styleOnly' => false], ['lint' => ['另一项提醒']], ['missing' => '未完成边界数据。'], ['trialPassed' => false],
          ['candidate' => null], ['confirmations' => []], ['pauseReason' => '待核对']] as $bad) {
    $reject(static fn() => $accept($bad + $review, $requestId, $approval, true));
}
checkRepair($accept($review, $requestId, $approval, true) === $review['candidate'], '确认后无法采纳复测通过的完整草稿');

// 已发布题的旧建议仅有七处展示差异。选定题意后保留全部七项，只补校验器及其非法输入。
$source = array_replace($draft, ['manual' => []]);
$question = ['path' => 'description', 'question' => '端点是否计入？', 'options' => [
    ['label' => '不计入', 'wording' => '使用开区间。', 'impact' => '不含端点。'],
    ['label' => '计入', 'wording' => '使用闭区间。', 'impact' => '包含端点。'],
]];
$proposed = XmuProblemReview::propose(['questions' => [$question]] + $reply(array_diff_key($code, ['validator' => 1]), $extra),
    $text, $source, false);
$choices = ['policy' => 4, 'rounds' => 1, 'canEdit' => false, 'statement' => false, 'passed' => false, 'trialPassed' => true,
    'questions' => $proposed['questions'], 'comparison' => ['mode' => 'existing', 'reason' => '沿用题目判题规则。'],
    'changes' => $diff($text, $text, $source, $proposed['draft'], $proposed['reasons'], []), 'missing' => '未完成输入校验器。'];
checkRepair(count($choices['changes']) === 7 && !XmuAssistJobs::canRevise($choices), '丢失候选时不能放弃已有修改继续');
$choices['candidate'] = XmuProblemReview::legacyCandidate($choices, $source);
checkRepair($choices['candidate']['draft'] === $proposed['draft'] && XmuAssistJobs::canRevise($choices), '题意候选未完整恢复');
$guidance = XmuAssistJobs::guidance($choices, '[1]', '');
checkRepair($guidance['draftOnly'] && $guidance['decisions'][0]['answer'] === $question['options'][1], '选项未限定在个人草稿');
foreach (['[]', '[-1]', '["0"]', '[2]'] as $malformed) {
    $reject(static fn() => XmuAssistJobs::guidance($choices, $malformed, ''));
}
$continue = ['before' => $source, 'checkerSource' => 'problem', 'comparison' => $choices['comparison'], 'text' => $text,
    'decisions' => $guidance['decisions'], 'originalTests' => 41, 'rounds' => 1] + $choices['candidate'];
$correct = ['comparison' => $choices['comparison'], 'invalidInputs' => $invalid] + $reply(['validator' => $code['validator']]);
$reviewed = $repair(static function ($input) use ($correct, $guidance, $code, $proposed) {
    $preview = XmuAssistModel::preview(['revision' => $guidance, 'text' => ['description' => '测试'], 'samples' => []] + $input);
    checkRepair($preview['revision'] === $guidance && $preview['editable'] === ['validator']
        && $preview['generate'] === ['validator'] && !$preview['allowExtraTests']
        && !str_contains(serialize($preview), $code['trial.ac']) && $preview['draft']['manual'] === $proposed['draft']['manual'],
        '草稿续验漏发选项、泄露对拍正解、扩大权限或丢失原边界点');
    return $correct;
}, static function ($next) use ($proposed, $code, $ok) {
    checkRepair($next['validator']['code'] === $code['validator'] && count($next['invalidInputs']) === 2
        && array_diff_key($next, ['validator' => 1, 'invalidInputs' => 1]) === array_diff_key($proposed['draft'], ['validator' => 1]),
        '复测未保留已生成的完整草稿');
    return $ok;
}, $continue);
$reviewed += ['policy' => 4, 'statement' => false, 'canEdit' => false, 'trialPassed' => true, 'evidence' => 'original',
    'changes' => $diff($text, $text, $source, $reviewed['draft'], $reviewed['reasons'], $reviewed['invalidInputs']),
    'candidate' => ['statement' => $text, 'draft' => $reviewed['draft'], 'decisions' => $guidance['decisions']]];
$token = $issue($reviewed, $requestId);
checkRepair($token && count($reviewed['changes']) === 9 && $reviewed['eligible'] && !$reviewed['passed']
    && in_array('meaning', $reviewed['confirmations'], true), '仅在确认题意后才可采纳九项草稿');
$reject(static fn() => $accept($reviewed, $requestId, $token, false));
$tampered = $reviewed;
$tampered['candidate']['decisions'][0]['answer'] = $question['options'][0];
$reject(static fn() => $accept($tampered, $requestId, $token, true));
checkRepair($accept($reviewed, $requestId, $token, true) === $reviewed['candidate'], '本人核对后未能采纳个人草稿');
$retry = ['repair' => ['kind' => 'validator_rejected', 'source' => 'validator'], 'trialPassed' => false] + $reviewed;
checkRepair(XmuAssistJobs::guidance($retry, '[]', '') === $guidance, '继续修复时丢失题意');
foreach ([$reply(), ['readOnly' => true], ['changes' => []] + $correct, ['questions' => [$question]] + $correct,
          ['extraTests' => [$point]] + $correct, ['changes' => $reply(['description' => '越权'])['changes']] + $correct,
          ['changes' => $reply(['solution' => '重写标程'])['changes']] + $correct] as $invalidReply) {
    $reject(static fn() => $repair(static fn() => $invalidReply, $never, $continue));
}
$reject(static fn() => $repair(static fn() => throw new DomainException($marker, XmuReviewPrivacy::MATCHED), $never, $continue));
checkRepair(XmuAssistJobs::canRevise(['comparison' => ['mode' => 'uncertain'], 'changes' => []] + $choices),
    '仅待确定判题方式时不能要求已有草稿差异');

// 旧输出限制下失败的候选先在本机重验。通过时不能再请求模型，也不能自动采纳。
$ole = ['kind' => 'OLE', 'source' => 'solution', 'caseSource' => 'seeds', 'phase' => 'draft'];
$approvalBase = ['policy' => 4, 'comparison' => 'existing', 'boundary' => ['source' => 'manual', 'indices' => [2, 3, 4]]];
$stopped = ['repair' => $ole, 'candidate' => ['review' => $approvalBase] + $prior] + $legacy;
checkRepair(XmuAssistJobs::recheckFirst($stopped)
    && !XmuAssistJobs::recheckFirst(['repair' => ['seedIndex' => 2] + $ole] + $stopped)
    && !XmuAssistJobs::recheckFirst(['repair' => ['outputLimitBytes' => 1048576] + $ole] + $stopped)
    && !XmuAssistJobs::recheckFirst(['repair' => ['caseSource' => 'keep'] + $ole] + $stopped),
    '旧输出超限与其他失败判断混淆');
$recheck = ['recheckFirst' => true, 'repair' => $ole, 'before' => $draft, 'comparison' => $choices['comparison'],
    'checkerSource' => 'problem', 'rounds' => 1, 'missing' => '', 'originalTests' => 12] + $stopped['candidate'];
$local = $repair($never, static function ($verified, $again) use ($prior, $ok) {
    checkRepair($again && $verified['invalidInputs'] === $prior['invalidInputs']
        && array_diff_key($verified, ['invalidInputs' => true]) === $prior['draft'], '本机复验没有使用完整候选');
    return $ok;
}, $recheck);
checkRepair($local['eligible'] && !$local['passed'] && $local['review'] === $approvalBase
    && $local['confirmations'] === ['answers', 'validator', 'generator', 'trials'] && $local['draft'] === $prior['draft'],
    '扩容后复验越过人工核对或丢失原稿资格');
$reject(static fn() => $repair($never, static fn() => $ok, ['review' => null] + $recheck));
$reject(static fn() => $repair($never, static fn() => $ok, ['checkerSource' => 'standard'] + $recheck));
$fresh = ['passed' => false, 'caseIndex' => 2, 'outputLimitBytes' => 33554432, 'input' => $marker] + $ole;
$events = [];
$verified = static function ($next, $again = false) use (&$events, $fresh, $ok) {
    $events[] = $again ? 'local' : 'verify';
    return $again ? $fresh : $ok;
};
$newReply = static fn(array $changes) => ['comparison' => $choices['comparison']] + $reply($changes);
$replacement = $repair(static function ($input) use (&$events, $newReply, $marker) {
    $events[] = 'model';
    checkRepair($input['editable'] === ['solution', 'generator', 'seeds'] && !$input['allowExtraTests']
        && $input['repair']['seedIndex'] === 2 && $input['repair']['outputLimitBytes'] === 33554432
        && !str_contains(serialize($input), $marker), '输出超限没有使用本机确认的新定位或泄露原始诊断');
    return $newReply(['seeds' => "5\n8"]);
}, $verified, $recheck);
checkRepair($events === ['local', 'model', 'verify'] && $replacement['eligible']
    && $replacement['draft'] === array_replace($prior['draft'], ['seeds' => "5\n8"]), '输出超限后未按授权只改一行并全量复测');
foreach ([['generator' => 'print(11)'], ['solution' => 'print(12)']] as $change) {
    checkRepair($repair(static fn() => $newReply($change), $verified, $recheck)['eligible'], '未允许修复实际故障程序');
}
foreach ([['seeds' => '5'], ['seeds' => "4\n9"], ['generator' => 'print(11)', 'solution' => 'print(12)'],
          ['seeds' => "5\n8", 'solution' => 'print(12)'], ['validator' => 'pass']] as $change) {
    $reject(static fn() => $repair(static fn() => $newReply($change), $verified, $recheck));
}
$existingTools = ['generator' => $prior['draft']['generator'], 'seeds' => $prior['draft']['seeds']] + $draft;
$reject(static fn() => $repair(static fn() => $newReply(['generator' => 'print(10)']), $verified,
    ['before' => $existingTools] + $recheck));
$reject(static fn() => $repair(static fn() => $newReply(['seeds' => "5\n8"]), $verified,
    ['before' => $existingTools] + $recheck));
$batch = ['kind' => 'generator_invalid', 'source' => 'generator', 'caseSource' => 'seeds', 'phase' => 'draft',
    'seedIndex' => 2, 'batchLimitBytes' => 62914560];
$oldLimit = '复测未通过，生成正式点 17 的答案后，测试数据总计超过 32 MiB。';
$oldBatch = array_diff_key($batch, ['batchLimitBytes' => true]);
$oldReview = ['repair' => $oldBatch, 'checks' => ['题面检查通过', $oldLimit]] + $stopped;
checkRepair(XmuAssistJobs::recheckFirst($oldReview), '旧版生成答案突破批次上限时未先复验原候选');
$oldInputs = '复测未通过，加入正式点 67 后，测试数据总计超过 32 MiB。';
$inputReview = ['checks' => ['题面检查通过', $oldInputs]] + $oldReview;
checkRepair(XmuAssistJobs::recheckFirst($inputReview), '生成输入时触发旧的批次上限也应先复测原稿');
$localInputs = $repair($never, static fn() => $ok, ['repair' => $inputReview['repair'],
    'recheckFirst' => XmuAssistJobs::recheckFirst($inputReview)] + $recheck);
checkRepair($localInputs['eligible'] && !$localInputs['passed'] && $localInputs['draft'] === $prior['draft'],
    '复测通过应保留建议，等待本人核对');
foreach ([str_replace('67', '0', $oldInputs), str_replace('67', '101', $oldInputs),
          str_replace('正式点', '样例', $oldInputs), str_replace('32 MiB', '60 MiB', $oldInputs),
          $oldInputs . "\n"] as $invalidCheck) {
    checkRepair(!XmuAssistJobs::recheckFirst(['checks' => ['', $invalidCheck]] + $inputReview),
        '旧版生成输入上限仅识别本机写入的固定诊断');
}
foreach ([['checks' => [], 'summary' => $oldLimit], ['checks' => ['', $oldLimit . "\n"]],
          ['checks' => ['', str_replace('32 MiB', '60 MiB', $oldLimit)]], ['repair' => $batch],
          ['repair' => ['phase' => 'original'] + $oldBatch], ['repair' => ['source' => 'solution'] + $oldBatch],
          ['repair' => ['seedIndex' => 3] + $oldBatch], ['repair' => ['caseSource' => 'keep'] + $oldBatch]] as $bad) {
    checkRepair(!XmuAssistJobs::recheckFirst($bad + $oldReview), '非旧版批次故障误触发本机优先复测');
}
$large = ['repair' => $batch, 'recheckFirst' => false] + $recheck;
$updated = $repair(static function ($input) use ($newReply) {
    checkRepair($input['editable'] === ['generator', 'seeds'] && $input['repair']['batchLimitBytes'] === 62914560
        && $input['repair']['seedIndex'] === 2, '整批超限时只允许修正生成器或出错参数');
    return $newReply(['generator' => 'print(21)']);
}, static fn() => $ok, $large);
checkRepair($updated['eligible'] && $updated['draft']['seeds'] === $prior['draft']['seeds'], '批次限额修复丢失参数');
$reject(static fn() => $repair(static fn() => $newReply(['solution' => 'print(9)']), $never, $large));
$reject(static fn() => $repair(static fn() => $newReply(['seeds' => '5']), $never, $large));
$materials = ['draft' => $source, 'before' => $source, 'checkerSource' => 'problem', 'originalTests' => 29,
    'capacity' => 70, 'missing' => '未完成输入校验器、生成器和参数、边界数据、典型错解、对拍正解。',
    'repair' => ['kind' => 'incomplete', 'source' => 'materials', 'phase' => 'draft']];
$added = $repair(static function ($req) use ($complete, $reply, $choices, $code, $point, $invalid) {
    checkRepair($req['generate'] === $complete && $req['freeSlots'] === 70, '缺少全套材料时未保留补齐权限');
    return ['comparison' => $choices['comparison'], 'invalidInputs' => $invalid] + $reply($code, [$point]);
}, static fn() => $ok, $materials);
checkRepair($added['eligible'] && !$added['missing'] && !$added['passed'], '缺少全套材料时无法补齐复验，或跳过人工确认');
$existing = ['comparison' => $choices['comparison']];
$selfTests = [['input' => '', 'reason' => '空输入'], $invalid[0], ['input' => "0\r\n"] + $invalid[0]];
$recovered = $repair(static fn() => $existing + ['invalidInputs' => $selfTests] + $reply($code, [$point]),
    static fn() => $ok, $materials);
checkRepair($recovered['eligible'] && !$recovered['passed'] && count($recovered['invalidInputs']) === 1
    && $recovered['invalidInputs'][0]['input'] === "0\n", '多余的空输入或重复自测丢弃了其他验题材料');
$partialReply = $existing + ['invalidInputs' => [['input' => '', 'reason' => '空输入']]] + $reply($code, [$point]);
foreach ([$materials, array_diff_key($materials, ['repair' => true, 'missing' => true])] as $attempt) {
    $partial = $repair(static fn() => $partialReply, static fn() => $ok, $attempt);
    checkRepair(!$partial['eligible'] && !$partial['passed'] && $partial['missing'] === '未完成输入校验器。'
        && $partial['draft']['validator'] === $source['validator'] && !$partial['invalidInputs']
        && $partial['draft']['generator'] === $added['draft']['generator'] && count($partial['draft']['trials']) === 2
        && $partial['draft']['manual'] === $added['draft']['manual'], '无有效反例时应暂存其余材料，仅保留校验器为缺项');
}
$next = ['draft' => $partial['draft'], 'reasons' => $partial['reasons'], 'missing' => $partial['missing']] + $materials;
$filled = $repair(static function ($input) use ($correct) {
    checkRepair($input['generate'] === ['validator'] && $input['editable'] === ['validator']
        && !$input['allowExtraTests'], '修复时应只补齐缺项');
    return $correct;
}, static fn() => $ok, $next);
checkRepair($filled['eligible'] && !$filled['passed'] && $filled['draft'] === $added['draft'],
    '只补校验器后没有保留全部材料供确认');
$badBoundary = ['output' => ''] + $point;
$partial = $repair(static fn() => $existing + ['invalidInputs' => $invalid] + $reply($code, [$badBoundary]),
    static fn() => $ok, $materials);
checkRepair(!$partial['eligible'] && $partial['missing'] === '未完成边界数据。' && !$partial['draft']['manual']
    && $partial['draft']['validator'] === $added['draft']['validator'] && count($partial['draft']['trials']) === 2,
    '边界点格式有误不应丢失已经有效的程序');
foreach (['trial.ac' => '   ', 'validator' => 'exit(0)', 'seeds' => '', 'generator' => ''] as $key => $value) {
    $badCode = $existing + ['invalidInputs' => $invalid] + $reply([$key => $value] + $code, [$point]);
    $only = XmuProblemReview::GENERATE[$key === 'seeds' ? 'generator' : $key];
    $partial = $repair(static fn() => $badCode, static fn() => $ok, $materials);
    checkRepair(!$partial['eligible'] && $partial['missing'] === "未完成{$only}。"
        && $partial['draft']['manual'] === $added['draft']['manual'], "无效的 {$key} 丢弃了其他材料");
}
$oversized = [['input' => str_repeat('8', 8192), 'reason' => '补换行后超过上限'], $invalid[0]];
$partial = $repair(static fn() => $existing + ['invalidInputs' => $oversized] + $reply($code, [$point]),
    static fn() => $ok, $materials);
checkRepair($partial['eligible'] && count($partial['invalidInputs']) === 1, '非法样例没有按补换行后的大小过滤');
$twice = $existing + ['invalidInputs' => $invalid] + $reply($code, [$point]);
$twice['changes'][] = ['path' => 'validator', 'value' => '', 'reason' => '重复修改'];
$reject(static fn() => $repair(static fn() => $twice, $never, $materials));
$clarify = $repair(static fn() => ['questions' => [$question]] + $newReply([]), static fn() => $ok, $materials);
checkRepair(!$clarify['eligible'] && $clarify['questions'] === $choices['questions'], '补齐缺项前的题意问题被丢弃');
foreach (['missing' => $newReply([]), 'scope' => $newReply(['solution' => '改原稿']),
          'format' => ['changes' => 'bad'] + $newReply([])] as $reason => $badReply) {
    try {
        $repair(static fn() => $badReply, $never, $materials);
        throw new RuntimeException('错误修复被接受');
    } catch (DomainException $e) {
        checkRepair($e->getMessage() === XmuProblemReview::RETRY_REASONS[$reason], '没有区分缺项、范围或格式问题');
    }
}
$bad = $entries;
$bad[8]['after'] .= "\n预期输出\n0";
foreach ([['policy' => 3], ['changes' => $bad], ['statement' => true], ['trialPassed' => true]] as $blocked) {
    $reject(static fn() => XmuProblemReview::legacyCandidate($blocked + $legacy, $draft));
}
$details = ['kind' => 'validator_rejected', 'validatorReason' => 'range', 'caseSource' => 'manual', 'caseIndex' => 4,
    'label' => '正式点 12', 'stderr' => $marker, 'answer' => $marker, 'input' => $marker];
$failed = XmuReviewEvidence::failure(new XmuTrialException($marker, ['source' => 'manual', 'index' => 4], $details), 1);
$diagnosis = XmuProblemReview::repairTarget($failed, $draft, $prior['draft']);
checkRepair(str_contains($failed['error'], '新增手填数据 4（正式点 12）') && $diagnosis === [
    'kind' => 'validator_rejected', 'source' => 'validator', 'phase' => 'draft', 'caseSource' => 'extraTests',
    'manualIndex' => 4, 'validatorReason' => 'range'], '未定位到本次 AI 新增手填点，或诊断泄漏');
$hidden = XmuReviewEvidence::diagnostic(['caseSource' => 'keep', 'validatorReason' => $marker] + $details, $prior['draft']);
checkRepair(!isset($hidden['manualIndex']) && !str_contains(serialize($hidden), $marker), '原正式点编号或未识别的原因外发');
$resume = ['repair' => $diagnosis, 'before' => $draft, 'rounds' => 1, 'capacity' => 6, 'manualLimit' => 4] + $prior;
$last = ['input' => '100', 'output' => '200', 'reason' => '上界为一百，两倍为二百。'];
$events = [];
$fixed = $repair(static function ($input) use (&$events, $reply, $last, $marker) {
    $events[] = 'model';
    $preview = XmuAssistModel::preview(['text' => ['description' => '两倍'], 'samples' => []] + $input);
    checkRepair($input['editable'] === ['validator'] && !$input['generate'] && $input['extraTestLimit'] === 1
        && $input['freeSlots'] === 0 && $preview['repair']['manualIndex'] === 4
        && !isset($preview['draft']['trials'][1]['code']) && !str_contains(serialize($preview), $marker),
        '满额修复可见范围或修改目标不符');
    return $reply([], [$last]);
}, static function ($candidate) use (&$events, $prior, $ok) {
    $events[] = 'verify';
    $expected = $prior['draft'] + ['invalidInputs' => $prior['invalidInputs']];
    $expected['manual'][3] = ['input' => '100', 'output' => '200', 'sample' => false];
    checkRepair($candidate === $expected, '修复覆盖了原有点、其他程序或反例');
    return $ok;
}, $resume);
$after = $diff($text, $text, $draft, $fixed['draft'], $fixed['reasons'], $fixed['invalidInputs'], $entries);
checkRepair($events === ['model', 'verify'] && $fixed['rounds'] === 2 && $fixed['eligible'] && !$fixed['passed']
    && $fixed['confirmations'] === ['answers', 'validator', 'generator', 'trials'] && count($after) === 9
    && count(array_column($after, 'repaired')) === 1 && $after[8]['previous'] === $entries[8]['after']
    && $after[8]['before'] === '' && $after[8]['reason'] === $last['reason'], '累计改动、对比或核对规则丢失');

$again = ['rounds' => 2, 'changes' => $after, 'repair' => []] + $legacy;
$restored = XmuProblemReview::legacyCandidate($again, $draft);
checkRepair($restored['draft'] === $fixed['draft'] && $restored['invalidInputs'] === $fixed['invalidInputs'],
    '多轮修复后未保留当前候选和自测');
foreach ([['previous' => $after[8]['after']], ['previous' => '非法格式'], ['previous' => null],
          ['repaired' => 1], ['unknown' => true]] as $corrupt) {
    $bad = $again;
    $bad['changes'][8] = $corrupt + $bad['changes'][8];
    $reject(static fn() => XmuProblemReview::legacyCandidate($bad, $draft));
}
$conflict = ['kind' => 'duplicate_input', 'manualIndex' => 4, 'caseSource' => 'extraTests', 'passed' => false];
$target = XmuProblemReview::repairTarget($conflict, $draft, $prior['draft']);
$blocked = ['repair' => $target, 'legacy' => true] + $resume;
$events = [];
$resolved = $repair(static function ($request) use (&$events, $target, $last, $reply) {
    $events[] = 'model';
    $preview = XmuAssistModel::preview(['text' => ['description' => '两倍'], 'samples' => []] + $request);
    checkRepair($preview['repair'] === $target && !$preview['editable'] && !$preview['generate']
        && $preview['draft']['manual'][3] === ['input' => '', 'output' => '', 'sample' => false, 'duplicate' => true]
        && $preview['extraTestLimit'] === 1 && $preview['freeSlots'] === 0,
        '重复输入外发、修改权限过宽或满额无法原位替换');
    return $reply([], [$last]);
}, static function ($candidate, $legacy = false) use (&$events, $conflict, $prior, $fixed, $ok) {
    $events[] = $legacy ? 'reproduce' : 'verify';
    $expected = $legacy ? $prior : $fixed;
    checkRepair($candidate === $expected['draft'] + ['invalidInputs' => $expected['invalidInputs']],
        '复现或复验丢失程序、原始点或校验器反例');
    return $legacy ? $conflict : $ok;
}, $blocked);
checkRepair($events === ['reproduce', 'model', 'verify'] && $resolved['eligible'] && !$resolved['passed']
    && $resolved['confirmations'] === $fixed['confirmations'], '旧版重复修复绕过本地复现、完整复测或人工确认');
foreach ([$ok, $failed, ['manualIndex' => 3] + $conflict, ['phase' => 'original'] + $conflict] as $other) {
    $reject(static fn() => $repair($never, static fn() => $other, $blocked));
}
foreach ([['manualIndex' => 1], ['manualIndex' => 5], ['caseSource' => 'keep'], ['phase' => 'original']] as $bad) {
    $reject(static fn() => $repair($never, $never, ['repair' => $bad + $target] + $resume));
}
foreach ([$reply(), $reply(['solution' => 'different'], [$last]), $reply([], [$point, $last]), $reply([], [$point]),
          $reply([], [['input' => "101\t\n"] + $last]), ['invalidInputs' => $invalid] + $reply([], [$last])] as $bad) {
    $reject(static fn() => $repair(static fn() => $bad, $never, ['repair' => $target] + $resume));
}
$another = XmuProblemReview::repair(['repair' => $target, 'text' => [], 'lint' => []] + $resume,
    false, static fn() => $reply([], [$last]), $never, $never,
    static fn($d) => XmuProblemTrial::validatePlan($d, [['input' => "4\t\n", 'sample' => false, 'output' => '8']]));
checkRepair(!$another['eligible'] && $another['trial']['manualIndex'] === 3
    && $another['draft']['manual'][3]['input'] === '100', '下一处既有冲突导致先前修复丢失');
$authorized = ['candidate' => $prior, 'repair' => $diagnosis] + $legacy;
checkRepair(XmuAssistJobs::canRevise($authorized) && XmuAssistJobs::canRepair($authorized)
    && XmuAssistJobs::guidance($authorized, '[]', '') === ['decisions' => [], 'note' => ''], '只读题面不能继续修复程序');
$reject(static fn() => XmuAssistJobs::guidance($authorized, '[0]', ''));
foreach ([$reply(), $reply(['solution' => 'wrong']), $reply(['trial.ac' => 'wrong']),
          $reply(['validator' => 'new'], [$last]), $reply([], [$last, $point]), $reply([], [$point]),
          ['readOnly' => true], $special, ['comparison' => ['mode' => 'uncertain', 'reason' => '缺依据']] + $reply()] as $bad) {
    $reject(static fn() => $repair(static fn() => $bad, $never, $resume));
}
$reject(static fn() => $repair(static fn() => throw new DomainException($marker, XmuReviewPrivacy::MATCHED), $never, $resume));
$wrongIndex = ['manualIndex' => 1] + $diagnosis;
$reject(static fn() => $repair(static fn() => $reply([], [$last]), $never, ['repair' => $wrongIndex] + $resume));
$newValidator = 'assert 1 <= int(input().strip()) <= 100';
$retained = $repair(static fn() => $reply(['validator' => $newValidator]), static fn() => $failed, $resume);
checkRepair(!$retained['eligible'] && $retained['draft']['validator']['code'] === $newValidator
    && $retained['invalidInputs'] === $prior['invalidInputs'], '修订校验器丢弃了先前的反例或跳过复验');
$author = ['repair' => $hidden, 'draft' => $ready, 'before' => $ready];
$reject(static fn() => $repair(static fn() => $reply(['validator' => $newValidator]), $never, $author));
$authorFix = $repair(static fn() => ['invalidInputs' => $invalid] + $reply(['validator' => $newValidator]),
    static fn() => $ok, $author);
checkRepair($authorFix['confirmations'] === ['validator'] && $authorFix['eligible']
    && !$authorFix['passed'] && $authorFix['invalidInputs'], '原稿校验器修订绕开了自测或人工确认');
checkRepair(!XmuProblemReview::repairTarget(['kind' => 'checker_failed'], $privateDraft, $privateDraft)
    && !XmuProblemReview::repairTarget(['kind' => 'reference_conflict'], $ready, $ready)
    && XmuProblemReview::repairTarget(['kind' => 'WA', 'target' => ['source' => 'keep']], $ready, $ready)['source'] === 'solution',
    '已采纳判题器、对拍正解或原稿标程的修复边界错误');

$temporary = ['before' => $draft, 'draft' => $ready];
$temporary['draft']['seeds'] = "5 2\n\n5 2";
$error = XmuReviewEvidence::failure(new XmuTrialException($marker, ['source' => 'seeds', 'index' => 3]), 1);
$target = XmuProblemReview::repairTarget($error, $draft, $temporary['draft']);
checkRepair($target === ['kind' => 'generator_invalid', 'source' => 'generator', 'phase' => 'draft',
    'caseSource' => 'seeds', 'seedIndex' => 3], '生成失败定位未保留参数物理行号');
$seeds = "5 2\n\n5 1";
$retained = $repair(static function ($request) use ($seeds, $reply) {
    checkRepair($request['editable'] === ['generator', 'seeds'], '修复生成数据时改动了无关程序');
    return $reply(['seeds' => $seeds]);
}, static fn() => $ok, ['repair' => $target] + $temporary);
checkRepair($retained['draft'] === array_replace($temporary['draft'], ['seeds' => $seeds]) && $retained['eligible'],
    '修复较小的随机种子时损失既有改动');
foreach (["5 2\n5 3", "5 2\n\n5  2", "5 3\n\n5 2", "5 2\n\n4 1", "5 2\n\n5 3 4", '5 2'] as $bad) {
    $reject(static fn() => $repair(static fn() => $reply(['seeds' => $bad]), $never, ['repair' => $target] + $temporary));
}
$withSeeds = ['seeds' => $temporary['draft']['seeds']] + $draft;
$reject(static fn() => $repair(static fn() => $reply(['seeds' => $seeds]), $never,
    ['repair' => $target, 'before' => $withSeeds] + $temporary));
$reject(static fn() => $repair(static fn() => $reply(['seeds' => $seeds, 'generator' => 'print(7)']), $never,
    ['repair' => $target] + $temporary));
foreach ([['generator', 'generator'], ['trial.wa', 'trial', 1], ['trial.ac', 'trial', 2]] as $role) {
    $where = ['kind' => 'CE', 'target' => ['source' => $role[1], 'index' => $role[2] ?? 0], 'stderr' => $marker];
    $fixed = $repair(static function ($request) use ($role, $marker, $reply) {
        checkRepair($request['editable'] === [$role[0]] && !str_contains(serialize($request), $marker), '编译失败诊断或权限错误');
        return $reply([$role[0] => 'print(int(input()) * 2)']);
    }, static fn() => $ok, ['repair' => $where] + $temporary);
    checkRepair($fixed['eligible'] && count($fixed['draft']['trials']) === 2 && $fixed['draft']['seeds'] === $temporary['draft']['seeds'],
        '修复编译失败程序时重复新增对拍或更改参数');
}
$checkerFix = $repair(static fn() => ['comparison' => $special['comparison']] + $reply(['checker' => 'FIXED_CHECKER']),
    static fn($candidate) => XmuReviewEvidence::assessment($report, $candidate, 1, $ready),
    ['repair' => ['kind' => 'checker_invalid'], 'before' => $ready, 'draft' => $privateDraft]);
checkRepair($checkerFix['eligible'] && $checkerFix['draft']['checker']['tests'] === $tests
    && $checkerFix['confirmations'] === ['checker'], '临时特判修订绕开原自测或人工核对');

// 旧版超限建议复测后发现新的 AI 新增手填答案错误，只允许原位替换该点，禁止改动生成器、参数或标程。
$manualWa = ['passed' => false, 'kind' => 'WA', 'error' => '答案与标程不一致',
    'target' => ['field' => 'output', 'source' => 'manual', 'index' => 3],
    'example' => ['caseSource' => 'extraTests', 'target' => ['source' => 'manual', 'index' => 3, 'field' => 'input']]];
$wrongManualDraft = array_replace($prior['draft'], ['manual' => array_replace($prior['draft']['manual'],
    [2 => ['input' => '4', 'output' => '9', 'sample' => false]])]);
$fixedManual = ['input' => '4', 'output' => '8', 'reason' => '四的两倍是八。'];
$events = [];
$waRepaired = $repair(static function ($input) use (&$events, $choices, $reply, $fixedManual) {
    $events[] = 'model';
    checkRepair($input['repair'] === ['kind' => 'WA', 'source' => 'solution', 'phase' => 'draft',
            'caseSource' => 'extraTests', 'manualIndex' => 3]
        && $input['editable'] === [] && $input['generate'] === []
        && $input['allowExtraTests'] && $input['extraTestLimit'] === 1,
        '复测转入新增手填答案修复时未锁定无关字段');
    return ['comparison' => $choices['comparison']] + $reply([], [$fixedManual]);
}, static function ($candidate, $again = false) use (&$events, $manualWa, $prior, $ok) {
    $events[] = $again ? 'local' : 'verify';
    if ($again) {
        return $manualWa;
    }
    checkRepair($candidate['manual'][2] === ['input' => '4', 'output' => '8', 'sample' => false]
        && $candidate['seeds'] === $prior['draft']['seeds']
        && $candidate['generator'] === $prior['draft']['generator'], '手填答案修复误改了生成参数或生成器');
    return $ok;
}, ['repair' => $inputReview['repair'], 'recheckFirst' => true, 'draft' => $wrongManualDraft] + $recheck);
checkRepair($events === ['local', 'model', 'verify'] && $waRepaired['eligible'] && !$waRepaired['passed'],
    '旧版超限转手填答案定向修复未完成完整复测');
foreach ([$newReply(['seeds' => "5\n8"]), $newReply(['generator' => 'print(1)']),
          $newReply(['solution' => 'print(1)']),
          ['comparison' => $choices['comparison']] + $reply([], [$fixedManual, $point])] as $bad) {
    $reject(static fn() => $repair(static fn() => $bad, static fn($c, $again = false) => $again ? $manualWa : $ok,
        ['repair' => $inputReview['repair'], 'recheckFirst' => true, 'draft' => $wrongManualDraft] + $recheck));
}

// 复测后遇到不可自动修复的问题时，不调用 AI，并直接更新为本机复测结论，避免陷入重复点击循环。
$unrepairable = ['passed' => false, 'kind' => 'RE', 'error' => '标程运行失败',
    'target' => ['source' => 'solution'], 'caseSource' => 'extraTests',
    'example' => ['caseSource' => 'extraTests', 'target' => ['source' => 'manual', 'index' => 3]]];
$stoppedLocal = $repair($never, static fn() => $unrepairable,
    ['repair' => $inputReview['repair'], 'recheckFirst' => true] + $recheck);
checkRepair(!$stoppedLocal['eligible'] && !$stoppedLocal['trial']['passed']
    && XmuProblemReview::repairTarget($stoppedLocal['trial'], $draft, $stoppedLocal['draft']) === [],
    '旧超限复测遇不可修复错误时未停止并清除旧状态');

// 修复新增手填答案时若校验器仍缺失，本轮只修该点，保留缺项提醒而不触发字段冲突。
$missingValidator = array_replace($wrongManualDraft, ['validator' => $empty]);
$waMissing = $repair(static function ($input) use ($reply, $fixedManual) {
    checkRepair($input['editable'] === [] && $input['generate'] === [] && $input['extraTestLimit'] === 1,
        '修复新增手填点时混入了无关的缺项生成');
    return $reply([], [$fixedManual]);
}, static fn() => $ok, ['repair' => $manualWa, 'draft' => $missingValidator, 'before' => $draft,
    'reasons' => array_diff_key($prior['reasons'], ['validator' => true]), 'invalidInputs' => [],
    'missing' => '未完成输入校验器。', 'rounds' => 1]);
checkRepair(!$waMissing['eligible'] && $waMissing['missing'] === '未完成输入校验器。'
    && $waMissing['draft']['manual'][2]['output'] === '8', '修复手填点后丢失了原有缺项跟踪');

// 对拍正解与 AI 新增点冲突时：AI 生成的正解可单选修复该正解或该点（不可同改），作者原有正解保持锁定。
$refConflict = ['passed' => false, 'kind' => 'reference_conflict', 'error' => '对拍正解未通过',
    'target' => ['source' => 'trial', 'index' => 2],
    'example' => ['caseSource' => 'extraTests', 'target' => ['source' => 'manual', 'index' => 3, 'field' => 'input']]];
$fixRef = $repair(static function ($input) use ($reply) {
    checkRepair($input['editable'] === ['trial.ac'] && $input['generate'] === [] && $input['extraTestLimit'] === 1
        && ($input['trialLanguages']['trial.ac'] ?? null) === 'py3', '对拍正解与新增点冲突时未授权修复 AI 正解');
    return $reply(['trial.ac' => 'x=int(input());print(x*2)']);
}, static fn() => $ok, ['repair' => $refConflict, 'before' => $draft, 'rounds' => 1, 'draft' => $wrongManualDraft] + $prior);
checkRepair($fixRef['eligible'] && $fixRef['draft']['trials'][1]['code'] === 'x=int(input());print(x*2)',
    '无法修复与新增点冲突的 AI 对拍正解');
$reject(static fn() => $repair(static fn() => $reply(['trial.ac' => 'x=int(input());print(x*2)'], [$fixedManual]),
    $never, ['repair' => $refConflict, 'before' => $draft, 'rounds' => 1, 'draft' => $wrongManualDraft] + $prior));
$authoredAc = ['trials' => $prior['draft']['trials']] + $draft;
$fixAuthoredRef = $repair(static function ($input) use ($reply, $fixedManual) {
    checkRepair($input['editable'] === [] && $input['extraTestLimit'] === 1, '作者原有对拍正解被开放修改');
    return $reply([], [$fixedManual]);
}, static fn() => $ok, ['repair' => $refConflict, 'before' => $authoredAc, 'rounds' => 1, 'draft' => $wrongManualDraft] + $prior);
checkRepair($fixAuthoredRef['eligible'], '作者对拍正解冲突时未能仅修正新增点');

// 生成器出现 RE/TLE/OLE 时保留参数行号和单文件输出限额，允许定向修复生成器或该行参数。
foreach (['RE', 'TLE', 'OLE'] as $genKind) {
    $genErr = ['kind' => $genKind, 'target' => ['source' => 'generator'], 'caseSource' => 'seeds', 'caseIndex' => 3]
        + ($genKind === 'OLE' ? ['outputLimitBytes' => 8 * 1024 * 1024] : []);
    $genDiag = XmuProblemReview::repairTarget($genErr, $draft, $temporary['draft']);
    checkRepair(($genDiag['seedIndex'] ?? null) === 3 && ($genKind !== 'OLE' || ($genDiag['outputLimitBytes'] ?? null) === 8 * 1024 * 1024),
        "生成器 {$genKind} 未保留参数行号或输出限额");
    $genFixed = $repair(static function ($input) use ($seeds, $reply) {
        checkRepair($input['editable'] === ['generator', 'seeds'], '生成器故障未开放定向参数修复');
        return $reply(['seeds' => $seeds]);
    }, static fn() => $ok, ['repair' => $genDiag] + $temporary);
    checkRepair($genFixed['eligible'] && $genFixed['draft']['seeds'] === $seeds, "生成器 {$genKind} 定向修复失败");
}
echo "AI 自动补全、旧建议恢复、定向修复、特判审批、边界复核、隐私拒收与只读检查测试通过。\n";
