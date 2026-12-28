<?php declare(strict_types=1);

use App\Service\{XmuAssistJobs, XmuProblemReview};

require_once __DIR__ . '/../extension/src/Service/XmuAssistJobs.php';
require_once __DIR__ . '/../extension/src/Service/XmuProblemReview.php';

$issue = (new ReflectionMethod(XmuAssistJobs::class, 'approval'))->getClosure(null);
$accept = (new ReflectionMethod(XmuAssistJobs::class, 'approvedCandidate'))->getClosure(null);
$id = str_repeat('a', 32);
$base = [
    'policy' => XmuProblemReview::POLICY, 'passed' => true, 'trialPassed' => true,
    'comparison' => ['mode' => 'standard', 'reason' => '答案唯一。'], 'missing' => '',
    'canEdit' => true, 'lint' => [], 'questions' => [], 'pauseReason' => '', 'statement' => false,
    'changes' => [['label' => '标程', 'before' => '', 'after' => 'print(5)']],
    'candidate' => ['draft' => ['solution' => ['code' => 'print(5)']], 'statement' => [], 'bodyHash' => null],
    'evidence' => 'original', 'confirmations' => [],
];
$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$reject = static function (callable $operation, int $code = 0): void {
    try {
        $operation();
    } catch (DomainException $error) {
        if ($error->getCode() === $code) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException('误采纳了需要拒绝的改稿');
};
foreach (['original', 'manual'] as $source) {
    $review = ['evidence' => $source] + $base;
    $token = $issue($review, $id);
    $check($token && $accept($review, $id, $token, false) === $review['candidate'], '缺少正常采纳入口');
}
$token = $issue($base, $id);
$reject(fn() => $accept($base, str_repeat('b', 32), $token, true));
$changed = $base;
$changed['candidate']['draft']['solution']['code'] = 'print(6)';
$reject(fn() => $accept($changed, $id, $token, true));
$reject(fn() => $accept(['changes' => [['after' => '不同改稿']]] + $base, $id, $token, true));
$legacy = $base;
unset($legacy['policy']);
$check($issue($legacy, $id) === null && !XmuAssistJobs::canRevise(['questions' => [['question' => '旧建议']]] + $legacy),
    '旧版结果仍可采纳或复用');
$reject(fn() => $accept($legacy, $id, $token, true), 409);
$reject(fn() => $accept(['policy' => 2] + $base, $id, $token, true), 409);
$reject(fn() => $accept(['policy' => 3] + $base, $id, $token, true), 409);
$check(!$issue(['comparison' => null] + $base, $id), '无判题依据的旧建议获得审批');

$ai = ['passed' => false, 'evidence' => 'self_consistent_only', 'confirmations' => ['answers']] + $base;
$reference = ['passed' => false, 'evidence' => 'reference', 'confirmations' => ['reference']] + $base;
$tools = ['passed' => false, 'confirmations' => ['generator', 'validator']] + $base;
$custom = ['passed' => false, 'confirmations' => ['checker'], 'checkerTests' => 1,
    'comparison' => ['mode' => 'custom', 'reason' => '允许任意排列。'],
    'changes' => [['path' => 'checker', 'after' => 'cpp'], ['path' => 'checker.tests', 'after' => '自测']]] + $base;
$custom['candidate']['draft']['checker'] = ['lang' => 'cpp', 'code' => 'cpp', 'tests' => [[
    'input' => "2\n", 'answer' => '1 2', 'alternative' => '2 1', 'wrong' => '2 2', 'reason' => '排列不能重复。',
]]];
$custom['changes'][1]['after'] = XmuProblemReview::checkerExamples($custom['candidate']['draft']['checker']['tests']);
foreach ([$ai, $reference, $tools, $custom,
          ['statement' => true, 'confirmations' => ['statement'], 'candidate' => ['bodyHash' => str_repeat('f', 64)]
              + $base['candidate']] + $base] as $review) {
    $confirmation = $issue($review, $id);
    $check($confirmation && $confirmation !== $token, '确认项未绑定到采纳请求');
    $reject(fn() => $accept($review, $id, $confirmation, false));
    $reject(fn() => $accept($review, $id, $token, true));
    $check($accept($review, $id, $confirmation, true) === $review['candidate'], '核对后不能采纳');
}
foreach ([$base, $ai, $reference, $tools, $custom] as $review) {
    foreach ([['evidence' => 'none'], ['trialPassed' => false], ['questions' => [['question' => '边界如何处理？']]],
              ['questions' => [['question' => '仍有疑问']], 'canEdit' => false], ['pauseReason' => '已暂停'],
              ['changes' => []], ['candidate' => null], ['lint' => ['公式错误']], ['confirmations' => ['unknown']],
              ['passed' => !$review['passed']], ['missing' => '未完成对拍正解。'],
              ['comparison' => ['mode' => 'uncertain']], ['comparison' => ['mode' => 'unsupported']]] as $blocked) {
        $check($issue($blocked + $review, $id) === null, '不符合条件的候选稿获得了采纳授权');
        $reject(fn() => $accept($blocked + $review, $id, $token, true));
    }
}
foreach ([['checkerTests' => 0], ['changes' => [$custom['changes'][0]]], ['candidate' => $base['candidate']],
          ['confirmations' => []], ['comparison' => ['mode' => 'standard']]] as $blocked) {
    $check(!$issue($blocked + $custom, $id), '缺少特判自测、审核或依据，仍能签发采纳凭据');
}
$other = $custom;
$other['candidate']['draft']['checker']['tests'][0]['wrong'] = '1 1';
$reject(fn() => $accept($other, $id, $issue($custom, $id), true));
$other = $custom;
$other['comparison']['reason'] = '不同依据';
$reject(fn() => $accept($other, $id, $issue($custom, $id), true));
$check($issue(['confirmations' => []] + $ai, $id) === null, '仅 AI 补点时未要求核对答案');
$check(!$issue(['confirmations' => []] + $reference, $id) && !$issue(['evidence' => 'reference'] + $base, $id),
    '仅有原正解时未要求确认独立性');
foreach (['manual.0' => 'answers', 'generator' => 'generator', 'seeds' => 'generator', 'validator' => 'validator',
          'validator.invalid' => 'validator', 'trial.ac' => 'trials', 'trial.wa' => 'trials'] as $path => $required) {
    $mixed = ['changes' => [['path' => $path]], 'passed' => $required === 'answers'] + $base;
    $check(!$issue($mixed, $id) && $issue(['confirmations' => [$required]] + $mixed, $id),
        '有原题正式点时也须核对新答案和工具变更');
}
$check($issue(['canEdit' => false, 'lint' => ['题面提醒']] + $base, $id) !== null,
    '只读题面的格式提醒不应影响程序采纳');
echo "AI 改稿采纳、人工核对、关联请求与旧版本拒绝测试通过。\n";
