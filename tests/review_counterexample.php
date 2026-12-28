<?php declare(strict_types=1);

use App\Service\{XmuAssistJobs, XmuBuildJobs, XmuProblemReview, XmuProblemTrial, XmuReviewEvidence};

foreach (['XmuAssistJobs', 'XmuBuildJobs', 'XmuProblemReview', 'XmuProblemTrial', 'XmuReviewEvidence',
          'XmuReviewStatement', 'XmuTrialException'] as $service) {
    require_once __DIR__ . "/../extension/src/Service/$service.php";
}

function check(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

// 用内存回调代替编译器。枚举删除位置，「至多」额外允许保留所有元素。
$compile = static fn(array $program) => static function (string $input) use ($program): array {
    if ($program['code'] === 'check_input') {
        return ['status' => 'ok', 'output' => '', 'ms' => 1, 'kb' => 1];
    }
    $values = array_map('intval', preg_split('/\s+/', trim($input)));
    $n = array_shift($values);
    $choices = match ($program['code']) {
        'exactly_one', 'verify_one' => $n,
        'at_most_one' => $n + 1,
        default => throw new RuntimeException('不应运行被改坏的对拍程序'),
    };
    $best = PHP_INT_MIN;
    for ($skip = 0; $skip < $choices; ++$skip) {
        $sum = 0;
        foreach ($values as $i => $value) {
            if ($i !== $skip) {
                $sum = max(0, $sum) + $value;
                $best = max($sum, $best);
            }
        }
    }
    return ['status' => 'ok', 'output' => (string)$best, 'ms' => 1, 'kb' => 1];
};

$text = ['description' => '恰好删除一个元素，求剩余数组的最大非空连续子段和。'];
$sample = [['input' => "4\n1 -5 2 3\n", 'output' => '6', 'sample' => true]];
$input = "3\n1 2 3\n";
$empty = ['lang' => 'py3', 'code' => ''];
$original = XmuBuildJobs::draft(XmuAssistJobs::encode([
    'solution' => $empty, 'generator' => $empty, 'validator' => $empty, 'seeds' => '', 'keep' => 'all',
    'manual' => [], 'trials' => [['lang' => 'py3', 'code' => 'at_most_one', 'expected' => 'wa']],
]));
$reply = static fn(string $path, string $value, array $extraTests = []) => [
    'summary' => '检查', 'questions' => [], 'extraTests' => $extraTests,
    'comparison' => ['mode' => 'standard', 'reason' => '只输出唯一计数。'], 'checkerTests' => [],
    'changes' => [compact('path', 'value') + ['reason' => '修正']],
];
$repair = static function (array $before, callable $ask) use ($compile, $text, $sample): array {
    $verify = static function (array $draft) use ($compile, $sample, $before): array {
        $trial = (new XmuProblemTrial())->run($draft, $sample, 1, 128, $compile, static fn() => null);
        return XmuReviewEvidence::assessment($trial['report'], $draft, 0, $before);
    };
    return XmuProblemReview::repair([
        'text' => $text, 'draft' => $before, 'trial' => ['passed' => false, 'error' => '缺少标程'],
        'manualLimit' => 10, 'capacity' => 1, 'reasons' => [], 'bodyHash' => null, 'lint' => [],
    ], true, $ask, static fn() => throw new RuntimeException('未经确认的题意改写进入了渲染'),
        $verify, static fn($draft) => XmuProblemTrial::validatePlan($draft, $sample));
};

$wrong = $reply('solution', 'at_most_one', [compact('input') + ['output' => '6', 'reason' => '保留全部元素']]);
$tamper = $reply('trials.0.code', 'broken');
$rewrite = $reply('description', str_replace('恰好', '至多', $text['description']));
foreach ([$tamper, $rewrite] as $change) {
    try {
        XmuProblemReview::propose($change, $text, $original, true);
    } catch (DomainException) {
        continue;
    }
    throw new RuntimeException('允许改坏错解或擅自改题意');
}
$calls = 0;
$blocked = $repair($original, static function () use ($wrong, &$calls) {
    ++$calls;
    return $wrong;
});
check($calls === 1 && !$blocked['eligible'] && !$blocked['passed'] && $blocked['trial']['kind'] === 'missed_verdict'
    && $blocked['text'] === $text && $blocked['draft']['trials'] === $original['trials'],
    '错解未命中时自动重试、改坏错解或篡改题意');

$solo = $repair(['trials' => []] + $original, static fn() => $wrong);
check(!$solo['eligible'] && $solo['missing'] && !$solo['passed'] && $solo['trial']['passed']
    && $solo['trial']['evidence'] === 'self_consistent_only', 'AI 自填错误答案被当成独立依据');

$manual = ['manual' => [compact('input') + ['output' => '5', 'sample' => false]]] + $original;
$manual['validator']['code'] = 'check_input';
$manual['trials'][] = ['lang' => 'py3', 'code' => 'verify_one', 'expected' => 'ac'];
$failed = $repair($manual, static fn() => $reply('solution', 'at_most_one'));
$case = $failed['trial']['example'];
check(!$failed['eligible'] && $case['caseSource'] === 'manual' && $case['output'] === '5' && $case['result']['detail'] === '6',
    '未用手填答案识别出错误标程');
$fixed = $repair($manual, static fn() => $reply('solution', 'exactly_one'));
check($fixed['eligible'] && $fixed['passed'] && $fixed['rounds'] === 1 && $fixed['trial']['evidence'] === 'manual'
    && $fixed['draft']['manual'] === $manual['manual'] && $fixed['draft']['trials'] === $manual['trials'],
    '修正标程后未通过人工答案和原错解的核对');
echo "恰好删除一个元素的 AI 补点、错解保护与人工答案复测通过。\n";
