<?php declare(strict_types=1);

use App\Service\XmuStatementLint;

require_once __DIR__ . '/../extension/src/Service/XmuStatementLint.php';

function assertLint(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

$lint = new XmuStatementLint();

// 1. 合法的中文 Markdown 题面应 0 报错通过。
$goodMd = <<<'MD'
## 题目描述

给定一个长度为 $n$ 的整数序列 $a_{1}, a_{2}, \dots, a_{n}$，你需要计算所有满足 $i < j$ 且 $a_{i} \neq a_{j}$ 的下标对数量，并将结果对 $998244353$ 取模。

## 输入格式

第一行包含一个正整数 $n$。

第二行包含 $n$ 个用空格分隔的正整数 $a_{i}$。

## 输出格式

输出一行一个整数，表示答案对 $998244353$ 取模的结果。若无合法方案，输出 `NO`。

## 样例

```
3
1 2 1
```

## 数据范围

$1 \leq n \leq 10^{5}$，$1 \leq a_{i} \leq 10000$，时间范围在 5:30 至 22:30 之间。
MD;
$res = $lint->lint('txt', $goodMd);
assertLint($res === [], '规范 Markdown 题面应通过：' . implode('；', $res));

// 2. 合法的中文 HTML（含 MathML 和沙箱 iframe 包装）应 0 报错通过。
$goodHtml = '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"></head><body><main>'
    . '<h2>题目描述</h2><p>求 <math xmlns="http://www.w3.org/1998/Math/MathML"><semantics><mi>n</mi><annotation encoding="application/x-tex">n</annotation></semantics></math> 个数之和。</p>'
    . '<h2>输入格式</h2><p>第一行输入一个正整数 <math><semantics><mi>n</mi><annotation encoding="application/x-tex">n</annotation></semantics></math>。</p>'
    . '<h2>输出格式</h2><p>输出一行一个整数，表示答案。</p>'
    . '<h2>样例</h2><table><thead><tr><th>样例输入</th><th>样例输出</th></tr></thead><tbody><tr><td><pre>100000 "a<=b"</pre></td><td><pre>1e5</pre></td></tr></tbody></table>'
    . '<h2>数据范围</h2><p><math><semantics><mrow></mrow><annotation encoding="application/x-tex">1 \leq n \leq 2 \times 10^{5}</annotation></semantics></math>。</p>'
    . '</main></body></html>';
$res = $lint->lint('html', $goodHtml);
assertLint($res === [], '规范 HTML 题面应通过：' . implode('；', $res));

$sandboxed = '<!doctype html><iframe sandbox srcdoc="' . htmlspecialchars($goodHtml, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '"></iframe>';
assertLint($lint->lint('html', $sandboxed) === [], '沙箱包装的规范 HTML 应通过');

// 3. 合法 PDF、纯英文题面与在线编辑器（无「题目描述」前缀标题）格式应通过。
assertLint($lint->lint('pdf', "%PDF-1.7\n...") === [], '合法 PDF 应通过');
assertLint($lint->lint('pdf', 'not-a-pdf') !== [], '损坏 PDF 应拦截');
$goodEn = "## Description\n\nGiven an integer \$n\$, output \$n + 1\$.\n\n## Constraints\n\n\$1 \\leq n \\leq 10^{5}\$.\n";
assertLint($lint->lint('txt', $goodEn) === [], '规范英文题面应通过');
$goodEditorHtml = '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"></head><body><main>'
    . '<p>给定一个正整数 $n$，输出 $n$。</p><h2>输入格式</h2><p>一行一个正整数 $n$。</p>'
    . '<h2>输出格式</h2><p>一行一个整数。</p><h2>样例</h2><pre>1</pre>'
    . '<h2>数据范围与提示</h2><p>$1 \leq n \leq 10^{5}$。</p></main></body></html>';
$res = $lint->lint('html', $goodEditorHtml);
assertLint($res === [], '在线编辑器格式规范题面应通过：' . implode('；', $res));
$stubHtml = '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"></head><body><main>'
    . '<p>11</p><h2>输入格式</h2><p>111</p><h2>输出格式</h2><p>11</p><h2>样例</h2><p>11</p><h2>数据范围与提示</h2><p>1</p></main></body></html>';
assertLint($lint->lint('html', $stubHtml, $styleOnly) !== [] && !$styleOnly, '占位数字草稿题面应被拦截');
foreach (['10^12', '10^-3', 'a_12'] as $unsafe) {
    $issues = $lint->lint('html', str_replace('10^{5}', $unsafe, $goodEditorHtml), $styleOnly);
    assertLint(!$styleOnly && in_array(XmuStatementLint::UNBRACED_SCRIPT, $issues, true),
        '多字符上下标缺少花括号时可能改变含义');
}

// 4. 逐项验证各类违规均会被精准拦截。
$cases = [
    '零宽字符' => [str_replace('第一行', "\u{200B}第一行", $goodMd), '零宽字符'],
    '非标准标题问题描述' => [str_replace('## 题目描述', '## 问题描述', $goodMd), '问题描述'],
    '缺少数据范围' => [preg_replace('/## 数据范围.*/s', '', $goodMd), '缺少必要章节'],
    '未闭合公式' => [str_replace('$n$', '$n', $goodMd), '未闭合'],
    '代码运算符 !=' => [str_replace('\neq', '!=', $goodMd), '代码运算符'],
    '简写 \le' => [str_replace('\leq', '\le', $goodMd), '统一使用'],
    '乘法用 *' => [str_replace('$n$', '$2 * n$', $goodMd), '\times'],
    '公式 1e5' => [str_replace('10^{5}', '1e5', $goodMd), '程序写法'],
    '未加花括号上下标' => [str_replace('10^{5}', '10^5', $goodMd), '花括号分组'],
    '小于号无空格' => [str_replace('$i < j$', '$i<j$', $goodMd), '两侧请保留空格'],
    '公式含中文标点' => [str_replace('$a_{1}, a_{2}', '$a_{1}，a_{2}', $goodMd), '不得包含中文标点'],
    '大整数界 100000' => [str_replace('10^{5}', '100000', $goodMd), '科学计数法'],
    '正文出现 <= ' => [str_replace('正整数 $n$', '正整数 n <= 10', $goodMd), 'KaTeX 公式'],
    '中英文公式缺空格' => [str_replace('长度为 $n$ 的', '长度为$n$的', $goodMd), '缺少半角空格'],
    '全角标点旁多余空格' => [str_replace('取模。', '取模 。', $goodMd), '多余空格'],
    '中文混用直引号' => [str_replace('输出 `NO`', '输出 "NO"', $goodMd), '全角标点'],
    '中文混用半角逗号' => [str_replace('正整数 $n$。', '正整数 $n$, 详见样例。', $goodMd), '全角标点'],
    '缺少句末标点' => [str_replace('正整数 $n$。', '正整数 $n$', $goodMd), '句末标点'],
    '残留子任务部分分' => [$goodMd . "\n\n子任务 1（30 分）：\$n \\leq 100\$。\n", 'ICPC 通过制'],
];

foreach ($cases as $name => [$bad, $needle]) {
    $errs = $lint->lint('txt', $bad, $styleOnly);
    $joined = implode('；', $errs);
    assertLint($errs !== [] && str_contains($joined, $needle), "未拦截「{$name}」：实际输出 [{$joined}]");
    $risk = in_array($name, ['零宽字符', '缺少数据范围', '未闭合公式', '残留子任务部分分'], true);
    assertLint($styleOnly === !$risk, "错误归类为排版提醒或需要先修改的问题「{$name}」");
}
$warnings = $lint->lint('html', str_replace('\leq', '\le', $goodHtml), $styleOnly);
assertLint($styleOnly && count($warnings) === 1 && str_contains($warnings[0], '\le'), '可渲染的简写应保留排版提醒');
$mixed = $lint->lint('txt', str_replace('\leq', '\le', $cases['残留子任务部分分'][0]), $styleOnly);
assertLint(!$styleOnly && str_contains($mixed[0], 'ICPC 通过制') && count($mixed) > 1, '格式提醒掩盖了与判题规则冲突的题面');
foreach ([['txt', $goodMd], ['txt', ''], ['pdf', 'bad'], ['html', "\xff"]] as [$type, $body]) {
    $styleOnly = true;
    $lint->lint($type, $body, $styleOnly);
    assertLint(!$styleOnly, '无格式提醒或文件损坏时保留了上次的状态');
}

$fencedMd = $goodMd . "\n\n```text\n~~~\nn <= 10\n```\n";
$res = $lint->lint('txt', $fencedMd);
assertLint($res === [], '代码块内出现不同围栏字符不应提前闭合：' . implode('；', $res));

echo "题面规范 Lint 单元测试全部通过（" . count($cases) . " 项拦截 + 6 项放行）。\n";
