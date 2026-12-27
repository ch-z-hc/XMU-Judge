<?php declare(strict_types=1);

use App\Service\{XmuAssistJobs, XmuBuildJobs, XmuProblemReview, XmuProblemTrial, XmuReviewEvidence, XmuReviewPrivacy, XmuReviewStatement, XmuStatementLint, XmuTrialException};

foreach (['XmuBuildJobs', 'XmuAssistJobs', 'XmuProblemReview', 'XmuReviewStatement', 'XmuReviewEvidence', 'XmuReviewPrivacy', 'XmuStatementLint', 'XmuProblemTrial', 'XmuTrialException'] as $service) {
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
$formula = XmuProblemReview::propose(['changes' => [$edit('description', '共有 $2^n$ 种选法。'),
    $edit('solution', 'print(2^n)')]] + $reply, ['description' => '共有 $2^n$ 种选法'] + $text, $draft, true);
ensure($formula['text']['description'] === '共有 $2^{n}$ 种选法。' && $formula['draft']['solution']['code'] === 'print(2^n)',
    '只应给题面公式中的单字符上下标补花括号');
$proposal = $propose([$edit('description', '原文。'), $edit('solution', 'print(2*int(input()))')], true, [$point]);
ensure($proposal['text']['description'] === '原文。' && $proposal['draft']['trials'] === $draft['trials'], '变更未按字段处理');
ensure($proposal['draft']['manual'][0] === $draft['manual'][0] && !$proposal['draft']['manual'][1]['sample'], '不能改动旧数据或公开新增数据');
ensure($text['description'] === '原文' && $draft['solution']['code'] === 'print(0)', '原稿被修改');
foreach (['title', 'time_limit', 'memory_limit', 'keep', 'base', 'sample', 'check', 'manual.0.output',
          'trials.0.code', 'trials.0.expected', 'trials.1.code', 'trials.00.code', 'solution.lang', 'trials.0.code.extra'] as $key) {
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
$review = $ask([$question]) + ['canEdit' => true, 'policy' => XmuProblemReview::POLICY];
ensure($review['questions'][0]['section'] === '题目描述' && $review['text'] === $text, '待选方案不应提前写入正文');
$copy = ['options' => [$question['options'][0]]] + $question;
rejected(fn() => $ask([$copy]), '待选题意应提供不同方案');
$readonly = XmuProblemReview::propose(['questions' => [$copy]] + $reply, $text, $draft, false);
ensure($readonly['questions'][0]['options'] === $copy['options'] && !XmuAssistJobs::canRevise($readonly),
    '只读题面应允许复制单条改句');
$chosen = XmuAssistJobs::guidance($review, '[1]', ' 使用开区间 ');
ensure($chosen['decisions'][0]['answer'] === $question['options'][1] && $chosen['note'] === '使用开区间', '改稿未采用选定规则');
$revise = static fn(array $changes) => XmuProblemReview::propose(['changes' => $changes] + $reply, $text, $draft,
    true, [], $chosen['decisions']);
rejected(fn() => $revise([]), '不能跳过已选的改句');
rejected(fn() => $revise([$edit('description', '区间包含两个端点。')]), '不能写入与所选选项相反的改句');
ensure($revise([$edit('description', '原文。区间不包含两个端点。')])['text']['description'] === '原文。区间不包含两个端点。',
    '未保留所选改句');
$selected = XmuProblemReview::propose(['changes' => [$edit('description', '原文。区间不包含两个端点。')],
    'extraTests' => [$point]] + $reply, $text, $draft, true, ['kind' => 'missed_verdict'], $chosen['decisions']);
ensure($selected['draft']['solution'] === $draft['solution'] && count($selected['draft']['manual']) === 2,
    '错解未命中时仍应允许写入已选改句并补点');
foreach (['[]', '[0,1]', '[2]', '[-1]', '["1"]', '[false]', 'null', '{"wording":"越权"}'] as $invalid) {
    rejected(fn() => XmuAssistJobs::guidance($review, $invalid, ''), '拒绝篡改选项');
}
rejected(fn() => XmuAssistJobs::guidance(['canEdit' => false] + $review, '[0]', ''), '只读改句不可写入');
rejected(fn() => XmuAssistJobs::guidance($review, '[0]', str_repeat('字', 501)), '补充要求过长');
rejected(fn() => XmuAssistJobs::guidance(['concerns' => ['未说明边界。']], '[]', ''), '拒绝沿用旧版报告');
rejected(fn() => XmuAssistJobs::guidance(['questions' => [$question], 'canEdit' => true], '[0]', ''), '旧题意选项必须重新检查');
foreach ([['path' => 'example'], ['question' => ''], ['options' => []],
          ['options' => array_fill(0, 2, $question['options'][0])], ['options' => [['label' => '无改句']]]] as $invalid) {
    rejected(fn() => $ask([$invalid + $question]), '拒绝无效问题或改句');
}
rejected(fn() => $ask(array_fill(0, 5, $question)), '一次最多四个问题');

$row = static fn(bool $sample, string ...$verdicts) =>
    ['sample' => $sample, 'results' => array_map(static fn($verdict) => compact('verdict'), $verdicts)];
$report = ['passed' => true, 'rows' => [$row(false, 'AC', 'WA')]];
$assess = static fn(array $draft, int $original = 0) => XmuReviewEvidence::assessment($report, $draft, $original, $draft)['passed'];
ensure(!$assess($draft), '未提供独立答案时不能自证通过');
ensure($assess($proposal['draft']) && $assess($draft, 1), '可用手填答案或原数据核对');
$second = $draft;
$second['trials'][] = $draft['solution'] + ['expected' => 'ac'];
ensure(!$assess($second), '重复标程不能作为独立正解');
$second['trials'][1]['code'] = 'print(2*int(input()))';
ensure($assess($second), '独立正解应可用作对拍');
$bad = ['passed' => false, 'issues' => ['第二份程序未通过'], 'target' => ['source' => 'trial', 'index' => 2],
    'expected' => ['AC', 'WA', 'AC'], 'rows' => [$row(false, 'AC', 'WA', 'AC'), $row(false, 'AC', 'AC', 'WA')]];
$review = XmuReviewEvidence::assessment($bad, $second, 2, $second);
ensure(!$review['passed'] && $review['example']['result']['verdict'] === 'WA' && $review['target'] === $bad['target']
    && $review['expected'] === $bad['expected'], '预期 WA 不应掩盖真正的错误');
$bad['target'] = ['source' => 'data'];
ensure(!isset(XmuReviewEvidence::assessment($bad, $second, 2, $second)['example']), '未区分错解时不能给出无关反例');

$state = compact('text', 'draft') + ['trial' => ['passed' => false, 'error' => '答案错误'], 'reasons' => [],
    'bodyHash' => null, 'lint' => [], 'decisions' => [], 'manualLimit' => count($draft['manual']) + 1];
$inspect = static fn(array $fields) => ['lint' => $fields['description'] === '共有$2^{n}$种选法' ? ['公式缺少空格'] : [],
    'bodyHash' => hash('sha256', $fields['description'])];
$run = static fn(callable $ask, callable $verify, array $start = []) => XmuProblemReview::repair(
    $start + $state, true, $ask, $inspect, $verify, static fn($draft) => XmuProblemTrial::validatePlan($draft, [])
);
$answer = static fn(string $code) => ['changes' => [$edit('solution', $code)]] + $reply;
$solved = ['passed' => true, 'evidence' => 'original'];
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
            return ['changes' => [$edit('description', '共有$2^n$种选法'), $edit('solution', '正确版本')]] + $reply;
        case 4:
            ensure($input['trial']['passed'] && $input['lint'] === ['公式缺少空格'], '未继续修复题面');
            return ['changes' => [$edit('description', '共有 $2^n$ 种选法。')]] + $reply;
        default:
            throw new RuntimeException('已通过检查仍在调用模型');
    }
}, static fn(array $draft, int $round) => match ($round) {
    1 => ['passed' => false, 'error' => '编译失败'], 2 => $review, 3 => $solved,
}, ['text' => ['description' => '共有 $2^n$ 种选法'] + $text]);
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
$locked = $draft;
$locked['validator']['code'] = 'assert 1 <= int(input()) <= 3';
$locked['generator']['code'] = 'print(input())';
$locked['seeds'] = implode("\n", range(1, 20));
$change = static fn($key, $value, $trial = [], $extra = []) => XmuProblemReview::propose(
    ['changes' => [$edit($key, $value)], 'extraTests' => $extra] + $reply, $text, $locked, true, $trial
);
rejected(fn() => $change('validator', 'pass'), '不能放宽已有校验器');
rejected(fn() => $change('generator', 'print(1)'), '不能缩小已有构造');
rejected(fn() => $change('seeds', '1'), '不能减少生成参数');
rejected(fn() => $change('seeds', str_replace('20', '9', $locked['seeds'])), '不能等量换掉大数据');
rejected(fn() => $change('solution', 'print(1)', ['kind' => 'missed_verdict']), '错解通过时不能改标程');
rejected(fn() => $change('description', '新含义'), '未确认时不能改变定义');
rejected(fn() => $propose([$edit('validator', 'pass')], true, [$point]), '新增校验器不能同轮核对自拟点');
rejected(fn() => $propose([$edit('validator', 'pass'), $edit('generator', 'print(1)')]), '不能同轮放开校验并生成数据');
$ce = ['target' => ['source' => 'validator'], 'kind' => 'CE'];
rejected(fn() => $change('validator', 'pass', $ce), '编译失败的校验器不能替换成空程序');
ensure(XmuReviewEvidence::emptyValidator(['lang' => 'cpp', 'code' => "#include <cstdio>\nint main() { return 0; }"]),
    '空校验器不应通过');
rejected(fn() => XmuProblemReview::propose(['changes' => [$edit('validator', 'pass'),
    $edit('seeds', $locked['seeds'] . "\n21")]] + $reply, $text, $locked, true, $ce), '不能同轮放开校验并追加参数');
rejected(fn() => $change('validator', 'pass', $ce, [$point]), '不能改完校验器直接加点');
ensure($change('validator', 'assert int(input())', $ce)['draft']['validator']['code'] === 'assert int(input())',
    '编译失败的校验器应允许提交修订稿');
ensure($change('seeds', $locked['seeds'] . "\n21")['draft']['seeds'] === $locked['seeds'] . "\n21", '允许追加参数');
$noArgs = ['seeds' => ''] + $locked;
rejected(fn() => XmuProblemReview::propose(['changes' => [$edit('seeds', '1')]] + $reply, $text, $noArgs, true),
    '不能丢失无参构造');
ensure(XmuReviewStatement::formattingOnly('当$n\le 1$时', '当 $n \leq 1$ 时。')
    && XmuReviewStatement::formattingOnly('当 $n<=1$ 时', '当 $n \leq 1$ 时。')
    && !XmuReviewStatement::formattingOnly('输出 `甲 乙`', '输出 `甲乙`')
    && !XmuReviewStatement::formattingOnly('当 $n < 1$ 时', '当 $n \leq 1$ 时。')
    && !XmuReviewStatement::formattingOnly('输出 1 2', '输出 12'), '题意和格式改动混淆');
$locations = (new XmuStatementLint())->locations(['description' => "原文。\n".'共有 $2^n$ 种。'], [XmuStatementLint::UNBRACED_SCRIPT]);
ensure($locations === [['rule' => 0, 'field' => 'description', 'line' => 2]], '无法定位公式提醒');

foreach ([
    ['py3', 'print(0)', "# another\nprint( 0 ) # comment"],
    ['py3', "n=int(input())\nprint(n+1)", "\"\"\"说明\"\"\"\nm = int(input())\npass\nprint(m + 1)"],
    ['cpp', 'int main(){int x=4;cout<<x;}', "int main(){int y = 4;cout << y;}"],
    ['cpp', 'int main(){return 0;}', "/* a */ int main() { // b\n return 0; }"],
] as [$lang, $a, $b]) {
    $copy = $draft;
    $copy['solution'] = ['lang' => $lang, 'code' => $a];
    $copy['trials'] = [['lang' => $lang, 'code' => $b, 'expected' => 'ac']];
    ensure(!$assess($copy), '仅注释或空白不同的程序不能提供独立依据');
}
ensure(XmuReviewEvidence::source($draft, $proposal['draft'], 0) === 'self_consistent_only'
    && XmuReviewEvidence::source($proposal['draft'], $proposal['draft'], 0) === 'manual'
    && XmuReviewEvidence::source($draft, $second, 0) === 'none', '核对来源必须取自检查前的原稿');

$marker = 'HIDDEN_CASE_1234567890';
$secret = ['sample' => false, 'label' => '正式点 1', 'target' => ['source' => 'keep'],
    'input' => $marker, 'output' => $marker, 'inputBytes' => 24,
    'results' => [['verdict' => 'WA', 'detail' => $marker, 'difference' => $marker, 'diffToken' => 4]]];
$wa = XmuReviewEvidence::assessment(['passed' => false, 'message' => "答案不一致。\n$marker",
    'target' => $secret['target'], 'expected' => ['AC'], 'rows' => [$secret]], $draft, 1, $draft);
ensure(!str_contains(serialize($wa), $marker) && $wa['example']['result']['diffToken'] === 4
    && $wa['example']['caseSource'] === 'keep', '隐藏内容进入模型或分词差异位置丢失');
foreach (['RE', 'validator_rejected', 'TLE'] as $kind) {
    $error = new XmuTrialException("错误，$marker", ['source' => 'solution'], ['kind' => $kind,
        'label' => '正式点 1', 'caseSource' => 'keep', 'ms' => 1005, 'kb' => 4096]);
    $info = XmuReviewEvidence::failure($error, 0);
    ensure(!str_contains(serialize($info), $marker) && $info['ms'] === 1005 && $info['kb'] === 4096, '运行报错脱敏或统计异常');
}
foreach ([['summary' => "请核实 $marker"], ['changes' => [$edit('solution', "print('$marker')")]],
    ['questions' => [['options' => [['impact' => $marker]]]]], ['extraTests' => [['reason' => $marker]]]] as $leak) {
    rejected(fn() => XmuReviewPrivacy::check($leak, [], [$secret]), '未拦截隐藏测试点片段');
}
XmuReviewPrivacy::check(['summary' => $marker], ['samples' => [$marker]], [$secret]);
XmuReviewPrivacy::check(['summary' => '答案是 0'], [], [['input' => '1', 'output' => '0', 'sample' => false]]);
rejected(fn() => XmuReviewPrivacy::check(['summary' => '请检查 test.03/hidden-92!x'], [],
    [['input' => "test.03/hidden-92!x\n", 'output' => '0', 'sample' => false]]), '未拦截含标点的识别串');
ensure(XmuReviewEvidence::pause(['kind' => 'WA', 'example' => ['caseSource' => 'extraTests']], 2) !== '',
    '不能让自拟答案充当标准答案而倒改程序');
$failureKey = static fn(array $extra) => XmuReviewEvidence::failureKey($extra + ['kind' => 'TLE', 'label' => '正式点 1'], [], '');
$compile = static fn(string $message) => $failureKey(['kind' => 'CE', 'stderr' => "In function main:\n$message"]);
ensure($compile("main.cpp:1:2: error: first") === $compile("main.cpp:20:8: error: first")
    && $compile("main.cpp:1:2: error: first") !== $compile("main.cpp:1:2: error: second")
    && $compile('SyntaxError: ...') !== $compile('IndentationError: ...'), '按首行编译上下文错误归并');
$cost = static fn($ms, $expect) => XmuReviewEvidence::nearTimeLimit(['expected' => ['AC', $expect],
    'rows' => [['results' => [['ms' => 2], ['ms' => $ms]]]]], 1);
ensure(!$cost(899, 'AC') && $cost(900, 'AC') && !$cost(1050, 'TLE'), '复核临界耗时的范围错误');
$slow = static fn($ms) => ['sample' => false, 'results' => [['ms' => $ms, 'timeout' => 'cpu', 'verdict' => 'TLE']]];
ensure(XmuReviewEvidence::nearTimeLimit(['expected' => ['TLE'], 'rows' => [$slow(1005)]], 1)
    && !XmuReviewEvidence::nearTimeLimit(['expected' => ['TLE'], 'rows' => [$slow(1005), $slow(2000)]], 1),
    '慢解仅靠一次临界超时命中时也应复核');
ensure($failureKey(['ms' => 1001]) === $failureKey(['ms' => 1079])
    && $failureKey([]) !== $failureKey(['label' => '正式点 2'])
    && $failureKey(['phase' => 'original']) !== $failureKey(['phase' => 'draft']), '重复错误归并受噪声影响或丢失阶段');
foreach (['validator_rejected', 'missed_verdict', 'unstable'] as $kind) {
    $stop = $run($never, $never, ['trial' => ['passed' => false, 'kind' => $kind, 'error' => '失败'], 'capacity' => 1]);
    ensure(!$stop['passed'] && $stop['pauseReason'] && !$stop['rounds'], '固定数据冲突或无补点空间时不应调用模型');
}
$stop = $run(static fn() => ['summary' => '疑似原题数据冲突，需核对边界。'] + $answer('迎合错误数据'), $never);
ensure(!$stop['passed'] && $stop['rounds'] === 1 && $stop['draft'] === $draft, '报告冲突后仍运行改稿');
$generator = ['draft' => $locked, 'manualLimit' => 1, 'capacity' => 22,
    'trial' => ['passed' => false, 'kind' => 'missed_verdict']];
$append = $run(static function ($input, $round) use ($reply, $locked, $edit) {
    ensure(!$input['allowExtraTests'] && $input['freeSlots'] === 1 && in_array('seeds', $input['editable']),
        '不能因手填耗尽禁止有效的生成器');
    return ['changes' => [$edit('seeds', $locked['seeds'] . ($round === 1 ? "\n21\n22" : "\n21"))]] + $reply;
}, static fn() => $solved, $generator);
ensure($append['eligible'] && !$append['passed'] && $append['confirmations'] === ['generator']
    && $append['rounds'] === 2 && $append['draft']['seeds'] === $locked['seeds'] . "\n21",
    '无效参数占用了仅余的生成名额');
$stop = $run(static fn() => ['questions' => [$question]] + $reply, $never, ['trial' => $solved]);
ensure(!$stop['passed'] && $stop['questions'] && !$stop['eligible'], '有待裁决的选项时不应通过');
echo "单题检查的修改范围、多轮修复、核对依据、隐藏数据保护、错误分流与反例定位测试通过。\n";
