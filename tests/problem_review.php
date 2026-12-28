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
$reply = ['summary' => '检查', 'questions' => [], 'changes' => [], 'extraTests' => [], 'checkerTests' => [],
    'boundary' => ['source' => 'manual', 'index' => 1, 'reason' => '第一个手填点覆盖下界。'],
    'comparison' => ['mode' => 'standard', 'reason' => '只输出唯一计数。']];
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

$ready = $second;
$ready['generator']['code'] = 'print(input())';
$ready['seeds'] = '9';
$ready['validator']['code'] = 'assert int(input()) > 0';
$state = ['text' => $text, 'draft' => $ready, 'trial' => ['passed' => false, 'error' => '答案错误'], 'reasons' => [],
    'bodyHash' => null, 'lint' => [], 'decisions' => [], 'manualLimit' => count($draft['manual']) + 1];
$inspect = static fn(array $fields) => ['lint' => $fields['description'] === '共有$2^{n}$种选法' ? ['公式缺少空格'] : [],
    'bodyHash' => hash('sha256', $fields['description'])];
$run = static fn(callable $ask, callable $verify, array $start = []) => XmuProblemReview::repair(
    $start + $state, true, $ask, $inspect, $verify, static fn($draft) => XmuProblemTrial::validatePlan($draft, [])
);
$answer = static fn(string $code) => ['changes' => [$edit('solution', $code)]] + $reply;
$solved = ['passed' => true, 'evidence' => 'original'];
$never = static fn() => throw new RuntimeException('不应复测未改变的程序或重复的失败版本');
$steps = [];
$repair = $run(static function (array $input) use (&$steps, $answer, $edit): array {
    ensure(!array_intersect(['reasons', 'bodyHash', 'manualLimit', 'trial', 'retry'], array_keys($input)),
        '不应附带旧诊断、候选原因或内部校验字段');
    $steps[] = '检查';
    $proposal = $answer('修正标程');
    $proposal['changes'][] = $edit('description', '原文。');
    return $proposal;
}, static function (array $candidate) use (&$steps, $solved) {
    ensure($candidate['solution']['code'] === '修正标程', '验题没有使用候选程序');
    $steps[] = '验题';
    return $solved;
});
ensure($steps === ['检查', '验题'] && $repair['passed'] && $repair['rounds'] === 1 && !$repair['pauseReason']
    && $repair['bodyHash'] === hash('sha256', $repair['text']['description']) && $state['draft'] === $ready,
    '每次确认只能先检查一次再验题，原稿必须保留');

$original = $run(static fn() => $reply, $never);
ensure($original['runOriginal'] && !$original['message'], '无改动应只交本地验题一次');
ensure($original['review']['boundary'] === ['source' => 'manual', 'indices' => [1]]
    && $original['review']['comparison'] === 'standard', '原稿交接时丢失 AI 判题与边界依据');
$incomplete = ['seeds' => ''] + $ready;
$incomplete['trials'][1]['code'] = '# 同一份标程' . "\n" . $incomplete['solution']['code'];
$supplement = $run(static function ($input) use ($reply, $edit) {
    ensure(in_array('seeds', $input['editable'], true) && !in_array('generator', $input['editable'], true)
        && in_array('trial.ac', $input['editable'], true), '缺参数与标程副本未分别请求补全');
    return ['changes' => [$edit('seeds', '9'), $edit('trial.ac', 'print(int(input())+1)')]] + $reply;
}, static fn() => $solved, ['draft' => $incomplete, 'originalTests' => 2]);
ensure($supplement['eligible'] && $supplement['draft']['seeds'] === '9'
    && $supplement['draft']['generator'] === $incomplete['generator']
    && array_slice($supplement['draft']['trials'], 0, 2) === $incomplete['trials']
    && isset($supplement['draft']['trials'][2]), '补全参数和新对拍不应覆盖已有程序');
$invalid = $run(static fn() => ['changes' => [$edit('manual.0.output', '改答案')]] + $reply, $never);
ensure($invalid['runOriginal'] && $invalid['message'] && empty($invalid['review']), '无效建议不能覆盖原稿或获得验题资格');
$stopped = $run(static fn() => ['questions' => [$question]] + $answer('部分修复'), static fn() => $review);
ensure(!$stopped['passed'] && $stopped['questions'] && $stopped['draft']['solution']['code'] === '部分修复',
    '需要确认题意时应保留临时稿并暂停');
$linted = $run(static fn() => $answer('新程序'), static fn() => $solved, ['lint' => ['公式未闭合']]);
ensure(!$linted['eligible'] && str_contains($linted['pauseReason'], '公式未闭合')
    && str_contains($linted['pauseReason'], '编辑题面'), '题面风险未阻断采纳或没有引导修正');
$styled = $run(static fn() => $answer('新程序'), static fn() => $solved,
    ['lint' => [XmuStatementLint::UNBRACED_SCRIPT], 'styleOnly' => true]);
ensure($styled['eligible'] && $styled['passed'] && !$styled['pauseReason'], '排版提醒阻止了已验证的程序采纳');
$changed = XmuProblemReview::repair(['lint' => [XmuStatementLint::UNBRACED_SCRIPT], 'styleOnly' => true] + $state, true,
    static fn() => ['changes' => [$edit('description', '原文。')]] + $reply,
    static fn() => ['lint' => ['评分方式冲突'], 'styleOnly' => false],
    static fn() => $solved, $never);
ensure(!$changed['eligible'] && str_contains($changed['pauseReason'], '评分方式冲突'), '题面已改仍沿用原稿的排版提醒分类');

$duplicate = $run(static fn() => ['extraTests' => [['input' => '2'] + $point]] + $answer('新标程'), $never);
ensure(!$duplicate['eligible'] && !$duplicate['passed'] && $duplicate['trial']['kind'] === 'duplicate_input'
    && $duplicate['trial']['manualIndex'] === 2 && $duplicate['draft']['manual'][0] === $ready['manual'][0],
    '手填重复时只能保留待修复建议，不能随提案提交');
$fixed = $run(static fn() => ['extraTests' => [$point]] + $answer('修正标程'), static fn() => $solved);
ensure($fixed['review']['boundary'] === ['source' => 'manual', 'indices' => [2]], '新补边界不得引用原有手填点');
ensure($fixed['passed'] && $fixed['rounds'] === 1 && $fixed['draft']['manual'][1]['input'] === '3'
    && !$fixed['draft']['manual'][1]['sample'] && $fixed['confirmations'] === ['answers'], '新增正式点未按要求核对');
$limited = $run(static fn() => ['extraTests' => [$point, ['input' => '4'] + $point]] + $reply, $never);
ensure($limited['runOriginal'] && $limited['message'], '不可超过手填点上限');
$failure = new DomainException('验题服务中断');
try {
    $run(static fn() => $answer('修复'), static fn() => throw $failure);
    throw new RuntimeException('未中止服务异常');
} catch (DomainException $e) {
    ensure($e === $failure, '验题服务失败时不应重发请求');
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
rejected(fn() => $change('validator', 'assert int(input())', $ce), '编译失败不能解锁已有校验器');
rejected(fn() => $change('seeds', $locked['seeds'] . "\n21"), '已有生成参数不能擅自追加');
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
          ['invalidInputs' => [['input' => $marker]]], ['changes' => [$edit('trial.ac', "print('$marker')")]],
          ['comparison' => ['reason' => $marker]], ['checkerTests' => [['alternative' => $marker]]],
          ['boundary' => ['reason' => $marker]], ['changes' => [$edit('checker', $marker)]],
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
    $stop = $run(static function ($input) use ($reply) {
        ensure(!isset($input['trial']), '外发请求复用了已过期的错误信息');
        return $reply;
    }, $never, ['trial' => ['passed' => false, 'kind' => $kind, 'error' => '失败'], 'capacity' => 2]);
    ensure($stop['runOriginal'], '上次验题错误不能跳过本次 AI 检查');
}
$stop = $run(static fn() => ['summary' => '疑似原题数据冲突，未经核实的正文。'] + $answer('迎合错误数据'), $never);
ensure($stop['runOriginal'] && $stop['message'] === '疑似原题数据冲突，请核对。', '应保留原稿且只提示冲突类别');
$generator = ['draft' => ['trials' => $ready['trials']] + $locked, 'manualLimit' => 1, 'capacity' => 22];
$append = $run(static function ($input) use ($reply, $locked, $edit) {
    ensure(!$input['allowExtraTests'] && $input['freeSlots'] === 1 && !in_array('seeds', $input['editable']),
        '手填耗尽时仍能更改现有生成参数');
    return ['changes' => [$edit('seeds', $locked['seeds'] . "\n21")]] + $reply;
}, $never, $generator);
ensure($append['runOriginal'] && $append['message'], '不能自动改写已有参数');
$excess = $run(static fn() => ['changes' => [$edit('seeds', $locked['seeds'] . "\n21\n22")]] + $reply, $never, $generator);
ensure($excess['runOriginal'] && $excess['message'], '不可超过生成点上限');
$stop = $run(static fn() => ['questions' => [$question]] + $reply, static fn() => $solved);
ensure(!$stop['passed'] && $stop['questions'] && !$stop['eligible'], '有待裁决的选项时不应通过');
echo "单次发送、候选稿验题、原稿交接、修改范围和隐藏数据保护测试通过。\n";
