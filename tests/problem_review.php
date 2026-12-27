<?php declare(strict_types=1);

use App\Service\{XmuAssistJobs, XmuBuildJobs, XmuProblemReview, XmuProblemTrial};

foreach (['XmuBuildJobs', 'XmuAssistJobs', 'XmuProblemReview', 'XmuReviewStatement', 'XmuProblemTrial', 'XmuTrialException'] as $service) {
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
$reply = ['summary' => '检查', 'questions' => [], 'changes' => [], 'extraTests' => []];
$edit = static fn(string $path, string $value = '新值') => ['path' => $path, 'value' => $value, 'reason' => '修正'];
$propose = static fn(array $changes, bool $editable = true, array $extra = []) => XmuProblemReview::propose(
    ['changes' => $changes, 'extraTests' => $extra] + $reply, $text, $draft, $editable
);
$point = ['input' => '3', 'output' => '6', 'reason' => '小规模独立答案'];
$formula = $propose([$edit('description', '共有 $2^n$ 种选法。'), $edit('solution', 'print(2^n)')]);
ensure($formula['text']['description'] === '共有 $2^{n}$ 种选法。' && $formula['draft']['solution']['code'] === 'print(2^n)',
    '只应给题面公式中的单字符上下标补花括号');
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

$question = ['path' => 'description', 'question' => '端点是否计入？', 'options' => [
    ['label' => '计入', 'wording' => '区间包含两个端点。', 'impact' => '单点区间有一个元素。'],
    ['label' => '不计入', 'wording' => '区间不包含两个端点。', 'impact' => '单点区间为空。'],
]];
$ask = static fn(array $q) => XmuProblemReview::propose(['questions' => $q] + $reply, $text, $draft, true);
$review = $ask([$question]) + ['canEdit' => true];
ensure($review['questions'][0]['section'] === '题目描述' && $review['text'] === $text, '待选方案不应提前写入正文');
$copy = ['options' => [$question['options'][0]]] + $question;
rejected(fn() => $ask([$copy]), '待选题意应提供不同方案');
$readonly = XmuProblemReview::propose(['questions' => [$copy]] + $reply, $text, $draft, false);
ensure($readonly['questions'][0]['options'] === $copy['options'] && !XmuAssistJobs::canRevise($readonly),
    '只读题面应允许复制单条改句');
$chosen = XmuAssistJobs::guidance($review, '[1]', ' 使用开区间 ');
ensure($chosen['decisions'][0]['answer'] === $question['options'][1] && $chosen['note'] === '使用开区间', '改稿未采用选定规则');
foreach (['[]', '[0,1]', '[2]', '[-1]', '["1"]', '[false]', 'null', '{"wording":"越权"}'] as $invalid) {
    rejected(fn() => XmuAssistJobs::guidance($review, $invalid, ''), '拒绝篡改选项');
}
rejected(fn() => XmuAssistJobs::guidance(['canEdit' => false] + $review, '[0]', ''), '只读改句不可写入');
rejected(fn() => XmuAssistJobs::guidance($review, '[0]', str_repeat('字', 501)), '补充要求过长');
$old = XmuAssistJobs::guidance(['concerns' => ['未说明边界。']], '[]', '');
ensure($old['findings'] === ['未说明边界。'] && $old['decisions'] === [], '应能继续处理已有报告');
foreach ([['path' => 'example'], ['question' => ''], ['options' => []],
          ['options' => array_fill(0, 2, $question['options'][0])], ['options' => [['label' => '无改句']]]] as $invalid) {
    rejected(fn() => $ask([$invalid + $question]), '拒绝无效问题或改句');
}
rejected(fn() => $ask(array_fill(0, 5, $question)), '一次最多四个问题');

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
ensure(!$review['passed'] && $review['example'] === $bad['rows'][1] && $review['target'] === $bad['target']
    && $review['expected'] === $bad['expected'], '预期 WA 不应掩盖真正的错误');
$bad['target'] = ['source' => 'data'];
ensure(!isset(XmuProblemReview::assessment($bad, $second, 2)['example']), '未区分错解时不能给出无关反例');

$state = compact('text', 'draft') + ['trial' => ['passed' => false, 'error' => '答案错误'], 'reasons' => [],
    'bodyHash' => null, 'lint' => [], 'manualLimit' => count($draft['manual']) + 1];
$inspect = static fn(array $fields) => ['lint' => $fields['description'] === '错误公式' ? ['公式未闭合'] : [],
    'bodyHash' => hash('sha256', $fields['description'])];
$run = static fn(callable $ask, callable $verify, array $start = []) => XmuProblemReview::repair(
    $start + $state, true, $ask, $inspect, $verify, static fn($draft) => XmuProblemTrial::validatePlan($draft, [])
);
$answer = static fn(string $code) => ['changes' => [$edit('solution', $code)]] + $reply;
$solved = ['passed' => true];
$never = static fn() => throw new RuntimeException('不应复测未改变的程序或重复的失败版本');
$repair = $run(static function (array $input, int $round) use ($answer, $reply, $edit, $review): array {
    ensure(!array_intersect(['reasons', 'bodyHash', 'manualLimit'], array_keys($input))
        && ($round === 1) === !isset($input['retry']), '修复上下文不正确');
    switch ($round) {
        case 1:
            return $answer('编译错误的版本');
        case 2:
            ensure($input['draft']['solution']['code'] === '编译错误的版本'
                && $input['trial']['error'] === '编译失败', '未回传最新编译错误');
            return $answer('待修复的版本');
        case 3:
            ensure($input['trial'] === $review && $input['draft']['solution']['code'] === '待修复的版本',
                '未回传最近一次失败测试点');
            return ['changes' => [$edit('description', '错误公式'), $edit('solution', '正确版本')]] + $reply;
        case 4:
            ensure($input['trial']['passed'] && $input['lint'] === ['公式未闭合'], '未继续修复题面');
            return ['changes' => [$edit('description', '共有 $2^n$ 种选法。')]] + $reply;
        default:
            throw new RuntimeException('已通过检查仍在调用模型');
    }
}, static fn(array $draft, int $round) => match ($round) {
    1 => ['passed' => false, 'error' => '编译失败'], 2 => $review, 3 => $solved,
});
ensure($repair['passed'] && $repair['rounds'] === 4 && !$repair['pauseReason']
    && $repair['draft']['solution']['code'] === '正确版本' && $repair['text']['description'] === '共有 $2^{n}$ 种选法。'
    && $repair['bodyHash'] === hash('sha256', $repair['text']['description']) && $state['draft'] === $draft,
    '多轮复测丢失已修复内容、题面版本或原稿');

$stopped = $run(static fn() => $reply, $never);
ensure(!$stopped['passed'] && $stopped['rounds'] === 2 && $stopped['pauseReason'], '没有改动时应停止重复调用');
$stopped = $run(static fn($input, $round) => $answer($round === 1 ? '新程序' : 'print(0)'),
    static fn($draft, $round) => $round === 1 ? $review : $never());
ensure(!$stopped['passed'] && $stopped['rounds'] === 2 && $stopped['pauseReason'], '未识别循环修改');
$stopped = $run(static fn($input, $round) => $answer("版本 $round"), static fn() => $review);
ensure(!$stopped['passed'] && $stopped['rounds'] === 3 && $stopped['pauseReason'], '相同错误不应耗尽所有轮次');
$stopped = $run(static fn($input, $round) => $answer("版本 $round"),
    static fn($draft, $round) => ['passed' => false, 'error' => "正式点 $round 不通过"]);
ensure(!$stopped['passed'] && $stopped['rounds'] === XmuProblemReview::MAX_ROUNDS && $stopped['pauseReason'], '检查轮次超限');
$stopped = $run(static fn() => ['questions' => [$question]] + $answer('部分修复'), static fn() => $review);
ensure(!$stopped['passed'] && $stopped['rounds'] === 1 && $stopped['questions'] && $stopped['draft']['solution']['code'] === '部分修复',
    '需要确认题意时应保留临时稿并暂停');
$stopped = $run(static fn() => ['changes' => [$edit('manual.0.output', '改答案')]] + $reply, $never);
ensure(!$stopped['passed'] && $stopped['draft'] === $draft && $stopped['pauseReason'], '连续无效建议不能覆盖原稿');
$stopped = $run(static fn() => $reply, $never, ['trial' => $solved, 'lint' => ['公式未闭合']]);
ensure(!$stopped['passed'] && $stopped['pauseReason'], '可编辑的题面未通过时不能采纳');

$fixed = $run(static function ($input, $round) use ($reply, $answer, $point) {
    if ($round === 1) {
        return ['extraTests' => [['input' => '2'] + $point]] + $answer('修正标程');
    }
    ensure($round === 2 && str_contains($input['retry'], '重复') && count($input['draft']['manual']) === 1
        && $input['draft']['solution']['code'] === '修正标程', '新增点重复时应保留原数据和已修正的程序');
    return ['extraTests' => [$point]] + $reply;
}, static fn() => $solved);
ensure($fixed['passed'] && $fixed['rounds'] === 2 && $fixed['draft']['manual'][1]['input'] === '3'
    && !$fixed['draft']['manual'][1]['sample'], '未正确复测替代的正式点');
$limited = $run(static function ($input, $round) use ($reply, $point) {
    ensure($input['allowExtraTests'] === ($round === 1), '跨轮新增测试点数量限制失效');
    return ['extraTests' => [['input' => (string)($round + 3)] + $point]] + $reply;
}, static fn() => $review);
ensure(!$limited['passed'] && count($limited['draft']['manual']) === 2 && $limited['pauseReason'], '多轮增加了过多测试点');
$failure = new DomainException('试判服务中断');
try {
    $run(static fn($input, $round) => $round === 1 ? $answer('修复') : $never(), static fn() => throw $failure);
    throw new RuntimeException('未中止服务异常');
} catch (DomainException $e) {
    ensure($e === $failure, '试判服务失败时不应重发请求');
}
echo "单题检查的修改范围、多轮修复、独立答案与反例定位测试通过。\n";
