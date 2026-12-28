<?php declare(strict_types=1);

use App\Entity\{Problem, ProblemStatementContent};
use App\Service\{XmuProblemArchive, XmuProblemEditor, XmuProblemReview, XmuReviewStatement, XmuStatementLint};

foreach (['XmuReviewStatement', 'XmuStatementLint', 'XmuProblemReview', 'XmuProblemEditor', 'XmuProblemArchive',
          'XmuAssistJobs', 'XmuBuildJobs'] as $service) {
    require_once __DIR__ . "/../extension/src/Service/$service.php";
}
require_once ($argv[1] ?? throw new RuntimeException('请指定 DOMserver 的 webapp 目录。')) . '/vendor/autoload.php';

function ensure(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$qojSource = <<<'MARKDOWN'
## 题目描述
求和。

```
## 数据范围
```

## 输入
两个整数。

## 输出格式
一个整数。

## 样例说明
相加得到和。

## 数据范围
不超过十。
MARKDOWN;
$qojHtml = XmuProblemArchive::renderQojHtml($qojSource, [["2 3\n", "5\n"]]);
$qoj = (new Problem())->setProblemstatementType('html')
    ->setProblemStatementContent((new ProblemStatementContent())->setContent($qojHtml));
$pairs = [['input' => "2 3\n", 'output' => "5\n"]];
ensure(XmuProblemArchive::linkedSamples($qoj) && str_contains($qojHtml, '<pre><code>## 数据范围</code></pre>'),
    'QOJ 题面应联动公开样例，保留代码块内的字面量');
ensure(XmuReviewStatement::editable($qoj, ['samplesEditable' => true, 'extractedSamples' => false,
    'samples' => $pairs, 'savedSamples' => $pairs], true) !== null, '普通 QOJ 题面须能通过编辑器无损还原');
$problem = new Problem();
$lint = new XmuStatementLint();
$fields = ['description' => '求和。', 'input_format' => '输入整数。', 'output_format' => '输出答案。', 'example' => ''];
foreach ([
    ['上界为 1e5。', '上界为 $10^{5}$。'],
    ['上界为 $2E+5$。', '上界为 $2 \times 10^{5}$。'],
    ['$1 \le n \le 1e5 + 5$', '$1 \leq n \leq 10^{5} + 5$'],
    ['$n \le 2e5 - 1$', '$n \leq 2 \times 10^{5} - 1$'],
    ['误差小于 1.25e-6。', '误差小于 $1.25 \times 10^{-6}$。'],
    ['上界为 $1000000$。', '上界为 $10^{6}$。'],
    ['上界为 1000000', '上界为 $10^{6}$。'],
    ['$-200000 \le a_i < 1250000$', '$-2 \times 10^{5} \leq a_{i} < 1.25 \times 10^{6}$'],
    ['取 n <= 100。', '取 $n \leq 100$。'],
    ['取 1 <= n <= 10^5。', '取 $1 \leq n \leq 10^{5}$。'],
    ['取 1 <= $n$ <= 10^5。', '取 $1 \leq n \leq 10^{5}$。'],
    ['取 10^5。', '取 $10^{5}$。'],
    ['输出 "YES"。', '输出「YES」。'],
    ["$$\na \\le b\n$$", "$$\na \\leq b\n$$"],
    ['当 $n$ ，取 $a$ 时。', '当 $n$，取 $a$ 时。'],
    ['若 $n，$ 则输出答案。', '若 $n$，则输出答案。'],
    ['输入 $n，m$。', '输入 $n$，$m$。'],
    ['当 $n <= 10 时。', '当 $n \leq 10$ 时。'],
    ['当 n <= 10$ 时。', '当 $n \leq 10$ 时。'],
    ['此时 $a*b$ 有效。', '此时 $a \times b$ 有效。'],
    ['定义特殊元素为 $a_*$。', '定义特殊元素为 $a_{*}$。'],
    ['当 $a \text{ 和 } b \ge 0$ 时。', '当 $a \text{ 和 } b \geq 0$ 时。'],
    ["考虑如下情况\n\n- 正数\n- 负数", "考虑如下情况：\n\n- 正数；\n- 负数。"],
    ['样例解释如下：共有 $2^n$ 种。', '样例解释如下：共有 $2^{n}$ 种。'],
    ['样例解释如下：$n!=0$ 时成立。', '样例解释如下：$n \neq 0$ 时成立。'],
    ['上界为 $1000000000000000000000000000000000$。', '上界为 $10^{33}$。'],
] as [$before, $after]) {
    $source = $fields + ['limit_and_hint' => $before];
    $old = XmuProblemArchive::renderMarkdownHtml(XmuProblemEditor::markdown($source));
    ensure($lint->lint('html', $old) !== [], "未复现题面提醒：$before");
    ensure(XmuReviewStatement::formattingOnly($before, $after), "未识别等价排版：$before");
    $new = XmuReviewStatement::render($problem, $source, ['limit_and_hint' => $after]);
    ensure($lint->lint('html', $new) === [], "排版后仍有题面提醒：$after");
}

foreach ([
    ['1e5', '$10^{6}$'], ['$10^12$', '$10^{12}$'], ['上界为 1000001', '上界为 $10^{6}$。'],
    ['取 $n < 1000000$。', '取 $n \leq 10^{6}$。'], ['$n != 0$', '$n = 0$'],
    ['$x / 200000$', '$x / 2 \times 10^{5}$'], ['$a_{100000}$', '$a_{10^{5}}$'],
    ['$n \le 1e5 + 5$', '$n \leq 10^{5} - 5$'], ['$n \le 1e5 - 1$', '$n \leq 10^{5} - 2$'],
    ['$2e5^2$', '$2 \times 10^{5}^{2}$'], ['$x / 2e5 + 1$', '$x / 2 \times 10^{5} + 1$'],
    ['$1e-6$', '$10^{6}$'], ['$1.25e-6$', '$1.26 \times 10^{-6}$'],
    ['$x \text{ 与 } y$', '$x \text{ 或 } y$'], ['$1.0000001$', '$1.0000002$'],
    ['$a+b$', '$a-b$'], ['$1<2$', '$1>2$'], ['$1!$', '$1$'],
    ['$a_*$', '$a_\times$'], ['$a^*$', '$a^\times$'],
    ['若 $1 2$。', '若 $12$。'], ['输出 "A B"。', '输出「AB」。'],
    ['输出 `1e5`。', '输出 `10^{5}`。'], ['样例解释如下：$a$。', '样例解释如下：$b$。'],
    ['两个整数之间输出英文符号“,”。', '两个整数之间输出英文符号“，”。'],
    ["输出 ','。", "输出 '，'。"], ['输出形如 ? i j 的询问。', '输出形如 ?i j 的询问。'],
    ['合法查询的首字符必须为 ?', '合法查询的首字符必须为'],
    ["说明。\n子任务要求。", '说明。'], ["~~~\n1 2\n~~~", "~~~\n12\n~~~"],
] as [$before, $after]) {
    ensure(!XmuReviewStatement::formattingOnly($before, $after), "误将内容变化视为排版：$before");
}
foreach (['样例 1', '### 样例', '#### 样例输入 1', '**样例输出**', '样例解释如下：', "样例说明\n",
          '样例 #1 解释', '样例输入（1）', '## 输入格式'] as $label) {
    try {
        XmuReviewStatement::render($problem, $fields + ['limit_and_hint' => "$label\n1 2"], ['limit_and_hint' => "$label\n1 3"]);
        throw new RuntimeException("改动了样例或说明：$label");
    } catch (DomainException) {
    }
}

$base = '请处理区间。长度不超过 1e5。';
$approved = '区间包含两个端点。';
$extra = '空区间的和为 $0$。';
$updated = '请处理区间。' . $approved . '长度不超过 $10^{5}$。';
ensure(XmuReviewStatement::revisionOnly($base, $updated, [$approved]), '无法同时排版和增补改句');
ensure(XmuReviewStatement::revisionOnly($updated, $updated, [$approved]), '再次复测时误拒已写入的改句');
ensure(XmuReviewStatement::revisionOnly($base, $updated . "\n\n" . $extra, [$extra, $approved]), '未支持同栏多条改句');
foreach (['Read a number.', 'Is it odd?', 'Be careful!'] as $first) {
    $sentence = 'Zero is valid.';
    ensure(XmuReviewStatement::revisionOnly("$first Print it.", "$first $sentence Print it.", [$sentence]),
        "不能在英文句间插入改句：$first");
}
foreach ([
    ['Given an array.', 'It is sorted.', '$n \le 10^5$.'],
    ['Given an array.', '$1 \le n \le 10^5$.', '`n` is its length.'],
    ['Print "YES."', '"NO" is invalid.', '“OK” is also valid.'],
    ['He said “Stop!”', 'Wait.', '「GO」 means start.'],
    ['He said “Read it (once.)”', '`n` is positive.', '(Skip blanks.)'],
    ['Read it (once.)', '(Skip blanks.)', 'Print it.'],
] as [$first, $sentence, $last]) {
    ensure(XmuReviewStatement::revisionOnly("$first $last", "$first $sentence $last", [$sentence]),
        "未识别英文改句两侧的句界：$first $sentence $last");
}
ensure(XmuReviewStatement::revisionOnly('Given an array.', 'Given an array. $n \le 10^5$.', ['$n \le 10^5$.']),
    '无法在英文句后追加公式句');
foreach ([['Read it.Stop. Print it.', 'Stop.'], ['Read it. Stop.Print it.', 'Stop.'],
          ['Read it. lowercase. Print it.', 'lowercase.']] as [$after, $sentence]) {
    ensure(!XmuReviewStatement::revisionOnly('Read it. Print it.', $after, [$sentence]),
        "英文改句必须与两侧分句：$after");
}
foreach (['输出「完成。」', '读入正数（不含零。）', '说明【不含零。】', '见《示例。》', '输出“完成！”'] as $first) {
    ensure(XmuReviewStatement::revisionOnly($first . '结束。', $first . $approved . '结束。', [$approved]),
        "未识别句末的闭引号或括号：$first");
}
foreach (['上界为 3.|14。', 'Use e.|g. integers.', 'Use e.g. |X or Y.', 'See Fig. |1.', 'In U.S. |English.', 'Ask Dr. |Wu.',
          'Use e.g. |$x$.', 'Ask Mr. |Smith.', 'Use etc. |(see below).', 'Use (e.g.) |X.', 'Read the ar|ray.', 'Pi is 3.|14.',
          'There are n! |permutations.', '输出「甲」|表示合法。', '范围（含端点）|保持不变。',
          '输出 `A. |B`。', '输出「A. |B」。', '输出 $A. |B$。', '参见 https://example.|org/。'] as $case) {
    ensure(!XmuReviewStatement::revisionOnly(str_replace('|', '', $case), str_replace('|', $approved, $case), [$approved]),
        "误在句中插入改句：$case");
}
foreach ([$base, $approved, $updated . $approved, $updated . '额外限制。',
          str_replace('10^{5}', '10^{6}', $updated), '请处理' . $approved . '区间。长度不超过 1e5。'] as $invalid) {
    ensure(!XmuReviewStatement::revisionOnly($base, $invalid, [$approved]), '误放行所选改句之外的修改');
}
foreach (['输出「甲。乙。」', '输出 `甲。乙。`', "~~~\n甲。乙。\n~~~"] as $literal) {
    ensure(!XmuReviewStatement::revisionOnly($literal, str_replace('乙。', $approved . '乙。', $literal), [$approved]),
        '改句不得插入字面量或代码块');
}
ensure(!XmuReviewStatement::revisionOnly('输出一个整数。', '不要输出一个整数。', ['不要']), '不允许把改句拼接到原句内');
foreach (['不允许重复。', '输出“甲。允许重复。乙。”', "~~~\n允许重复。\n~~~", "样例说明\n\n允许重复。"] as $literal) {
    ensure(!XmuReviewStatement::revisionOnly($literal, $literal, ['允许重复。']), '子串或字面量不能代替选定句子');
}
ensure(!XmuReviewStatement::revisionOnly('输出“甲。乙。”', '输出“甲。' . $approved . '乙。”', [$approved]),
    '不得在引号中插入改句');

$empty = ['lang' => 'py3', 'code' => ''];
$draft = ['solution' => $empty, 'validator' => $empty, 'generator' => $empty, 'manual' => [], 'trials' => [],
    'seeds' => '', 'keep' => 'all'];
$decisions = [['path' => 'description', 'answer' => ['wording' => $approved]]];
try {
    XmuProblemReview::propose(['summary' => '没有改动', 'questions' => [], 'changes' => [], 'extraTests' => []],
        ['description' => '不允许重复。'], $draft, true, [], [['path' => 'description', 'answer' => ['wording' => '允许重复。']]]);
    throw new RuntimeException('跳过改句后用否定句代替肯定句');
} catch (DomainException) {
}
$propose = static fn(string $value) => XmuProblemReview::propose([
    'summary' => '确认区间端点', 'questions' => [], 'extraTests' => [],
    'changes' => [['path' => 'description', 'reason' => '采用所选定义', 'value' => $value]],
], ['description' => $base], $draft, true, [], $decisions);
ensure($propose($updated)['text']['description'] === $updated, '未保留选定改句和原约束');
try {
    $propose(str_replace('10^{5}', '10^{6}', $updated));
    throw new RuntimeException('选定端点规则后，允许改稿夹带同栏数据范围修改');
} catch (DomainException) {
}
echo "AI 题面排版、样例保护和选定改句范围测试通过。\n";
