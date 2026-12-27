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
    $repairTool = $repair(static function ($req, $n) use ($role, $reply) {
        checkRepair($n <= 2 && in_array($role, $req['editable'], true), "AI 新建的 $role 无法修复");
        return $reply([$role => $n === 1 ? 'broken' : 'fixed']);
    }, static fn($d) => $d[$role]['code'] === 'fixed' ? $ok : [
        'kind' => $kind, 'target' => ['source' => $role === 'validator' ? 'sample' : 'generator'],
    ] + $failure);
    checkRepair($repairTool['eligible'] && !$repairTool['passed'] && $repairTool['confirmations'] === [$role]
        && $repairTool['rounds'] === 2, "AI 新建的 $role 修复后未要求人工核对");
}
foreach (['plan', 'validator_rejected', 'RE', 'TLE'] as $kind) {
    $retry = $repair(static function ($req, $n) use ($reply) {
        checkRepair($n <= 2 && in_array('seeds', $req['editable'], true), '未归还生成参数容量');
        if ($n === 2) {
            checkRepair(isset($req['retry']) && $req['draft']['seeds'] === '1', '坏参数未撤回或原有参数已变');
        }
        return $reply(['seeds' => $n === 1 ? "1\n2" : "1\n3"]);
    }, static fn($d) => $d['seeds'] === "1\n3" ? $ok : [
        'kind' => $kind, 'caseSource' => 'seeds', 'caseIndex' => 2,
        'target' => in_array($kind, ['RE', 'TLE'], true) ? ['source' => 'generator'] : ['source' => 'seeds', 'index' => 2],
    ] + $failure, ['capacity' => 3,
        'draft' => array_replace($draft, ['generator' => ['lang' => 'py3', 'code' => 'print(input())'], 'seeds' => '1'])]);
    checkRepair($retry['eligible'] && $retry['draft']['seeds'] === "1\n3", "未能纠正 $kind 的新增参数");
}

$ce = ['kind' => 'CE', 'target' => ['source' => 'validator']] + $failure;
$brokenTool = $draft;
$brokenTool['validator']['code'] = 'assert 1 <= int(input() <= 3';
$weak = $repair(static function ($req, $n) use ($reply, $point) {
    if ($n === 1) {
        return $reply(['validator' => 'assert int(input()) <= 3']);
    }
    checkRepair($n === 2 && !in_array('validator', $req['editable'], true), '修改后原有校验器未重新锁定');
    return $reply([], [['input' => '-1', 'output' => '-2'] + $point]);
}, static fn($d) => count($d['manual']) === 1 ? ['kind' => 'missed_verdict'] + $failure : $ok,
    ['trial' => $ce, 'draft' => $brokenTool]);
checkRepair($weak['eligible'] && !$weak['passed'] && $weak['confirmations'] === ['answers', 'validator'],
    '校验器跨轮被弱化后仍可自动通过');

$later = $repair(static function ($req, $n) use ($reply) {
    return match ($n) {
        1 => $reply(['seeds' => "1\n2"]),
        2 => $reply(['solution' => 'fix']),
        3 => $req['draft']['seeds'] === '1' ? $reply(['seeds' => "1\n3"]) : throw new RuntimeException('遗漏上轮坏参数'),
        default => throw new RuntimeException('坏参数导致反复重试'),
    };
}, static fn($d) => $d['solution']['code'] !== 'fix' ? ['kind' => 'CE'] + $failure
    : ($d['seeds'] === "1\n2" ? ['kind' => 'validator_rejected', 'caseSource' => 'seeds', 'caseIndex' => 2] + $failure : $ok),
    ['draft' => ['generator' => ['lang' => 'py3', 'code' => 'print(input())'], 'seeds' => '1'] + $draft]);
checkRepair($later['eligible'] && !$later['passed'] && $later['draft']['seeds'] === "1\n3", '未能回退编译失败后才发现的坏参数');

$badGenerated = $repair(static function ($req, $n) use ($reply) {
    if ($n === 1) {
        return $reply(['generator' => 'print(-1)']);
    }
    checkRepair($n === 2 && $req['editable'] === ['generator'] && !$req['allowExtraTests'], '生成数据不合法时放开了校验器');
    return $reply(['generator' => 'print(1)']);
}, static fn($d) => $d['generator']['code'] === 'print(1)' ? $ok
    : ['kind' => 'validator_rejected', 'caseSource' => 'generator'] + $failure,
    ['draft' => ['validator' => ['lang' => 'py3', 'code' => 'assert int(input())>0']] + $draft]);
checkRepair($badGenerated['eligible'] && !$badGenerated['passed'] && $badGenerated['rounds'] === 2, '生成器被误锁');

$conflict = ['example' => ['caseSource' => 'extraTests', 'target' => ['source' => 'manual', 'index' => 2]]] + $failure;
$fix = static function ($req, $n) use ($reply, $point) {
    if ($n === 1) {
        return $reply([], [$point]);
    }
    checkRepair($n === 2 && !$req['allowExtraTests'] && $req['editable'] === ['solution']
        && count($req['draft']['manual']) === 2 && str_contains($req['retry'], '核算'), '补点冲突未限制到重新核算标程');
    return $reply(['solution' => 'print(2*int(input()))']);
};
$fixed = $repair($fix, static fn($d) => $d['solution']['code'] === 'print(0)' ? $conflict
    : ['passed' => true, 'evidence' => 'self_consistent_only']);
checkRepair($fixed['eligible'] && !$fixed['passed'] && $fixed['rounds'] === 2, '复核后误将 AI 自拟答案视为独立依据');
$blocked = $repair($fix, static fn() => $conflict);
checkRepair(!$blocked['eligible'] && $blocked['rounds'] === 2 && $blocked['pauseReason'] !== '', '连续补点冲突未暂停');
$blocked = $repair($fix, static fn() => $conflict, ['originalTests' => 3]);
checkRepair(!$blocked['eligible'] && $blocked['rounds'] === 1, '已有独立依据时仍迎合 AI 自拟答案修改标程');

$attempts = 0;
$repeated = $repair(static fn($r, $n) => $n === 1 ? $reply(['solution' => 'next']) :
    $reply(['solution' => 'print(0)'], [['input' => '2'] + $point]),
    static function () use (&$attempts, $failure) {
        ++$attempts;
        return $failure;
    });
checkRepair($attempts === 1 && !$repeated['eligible'] && str_contains($repeated['pauseReason'], '之前'), '撤回后重复运行失败版本');

$marker = 'DO_NOT_DISPLAY_2b94a02';
foreach ([false, true] as $twice) {
    $guard = new XmuReviewPrivacy([['input' => $marker, 'output' => '2', 'sample' => false]]);
    $private = $repair(static function ($req, $n) use ($reply, $guard, $marker, $twice) {
        checkRepair(!str_contains(serialize($req), $marker), '拒收内容出现在重试请求中');
        if ($n === 1) {
            return $reply(['solution' => 'first']);
        }
        if ($n === 2 || $twice) {
            $guard->inspect(['summary' => $marker], $req);
            throw new RuntimeException('包含隐藏数据的建议未被拒收');
        }
        checkRepair($n === 3 && isset($req['retry']) && $req['draft']['solution']['code'] === 'first', '重试丢失上轮修改');
        return $reply(['solution' => 'next']);
    }, static fn($d) => $d['solution']['code'] === 'next' ? $ok : $failure);
    checkRepair($private['rounds'] === 3 && !str_contains(serialize($private), $marker)
        && $private['eligible'] === !$twice && $private['draft']['solution']['code'] === ($twice ? 'first' : 'next'),
        '拒收未能正确重试或暴露隐藏数据');
}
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

echo "AI 诊断、工具重试、补点复核、循环保护、隐私拒收与大草稿预览测试通过。\n";
