<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\Problem;

/**
 * 依据 XMU Judge 题面规范（AGENTS.md / LibreOJ / 洛谷规范）对题面做静态 Lint 审查。
 * 返回空数组表示通过；非空数组表示阻塞性规范问题，用于赛前检查拦截发布。
 */
final class XmuStatementLint
{
    public const UNBRACED_SCRIPT = '公式上下标请使用花括号分组（如 10^{5}、a_{i}）';

    private const CJK = '\x{4e00}-\x{9fff}';
    private const FULL_PUNCT = '，。；：！？（）、「」《》【】—…';
    private const GRADING_RE =
        '/子任务|部分分|部分得分|分档计分|数据分布|分组计分|评分(?:方式|标准|规则)'
        . '|^[ \t#【*|]*(?:计分|分值|测试点(?:编号|范围)?|题目来源|来源|source|scoring)\s*(?:[】:*：|]|$)'
        . '|\|\s*(?:分值|得分|测试点(?:编号)?|points?|score|test cases?)\s*\|'
        . '|(?:[%％]|\bpercent)\s*\$?\s*(?:的\s*)?(?:测试|数据|分数|分值|用例|of\s+(?:the\s+)?(?:test|cases|data|points))'
        . '|(?:数据|测试点|测试用例)\s*(?:各|分别)?占|(?:测试点|数据组)\s*[\d$]'
        . '|对于\s*部分(?:测试)?数据|(?:对于|另有)\s*\$?\d+\s*(?:分|个测试点)'
        . '|\b(?:sub[\s-]?tasks?|partial (?:credit|scores?|scoring)|test groups?)\b/imu';

    /** @return list<string> */
    public function lintProblem(Problem $problem, ?bool &$styleOnly = null): array
    {
        $styleOnly = false;
        $type = (string)($problem->getProblemstatementType() ?? '');
        $content = (string)($problem->getProblemstatement() ?? '');
        if ($type === '' || trim($content) === '') {
            return ['缺少题面'];
        }
        return $this->lint($type, $content, $styleOnly);
    }

    /** 行号从各分栏的第 1 行开始，仅定位已在整份题面中确认的提醒。 */
    public function locations(array $fields, array $issues): array
    {
        $locations = [];
        $remaining = array_filter(array_flip($issues), static fn(string $issue) => !str_starts_with($issue, '缺少必要章节'), ARRAY_FILTER_USE_KEY);
        foreach ($fields as $field => $text) {
            if (!$remaining) {
                break;
            }
            $fence = null;
            foreach (preg_split('/\R/u', $text, 2001) as $index => $line) {
                if ($index === 2000) {
                    break;
                }
                if (preg_match('/^\h*(\x60{3,}|~{3,})/', $line, $match)) {
                    $fence = $fence === null ? $match[1] : (str_starts_with($match[1], $fence) ? null : $fence);
                    continue;
                }
                if ($fence !== null || strlen($line) > 8192 || trim($line) === '') {
                    continue;
                }
                foreach ($this->lint('txt', $line) as $issue) {
                    if (isset($remaining[$issue])) {
                        $locations[] = ['rule' => $remaining[$issue], 'field' => $field, 'line' => $index + 1];
                        unset($remaining[$issue]);
                    }
                }
                if (!$remaining) {
                    return $locations;
                }
            }
        }
        return $locations;
    }

    /** @return list<string> */
    public function lint(string $type, string $content, ?bool &$styleOnly = null): array
    {
        $styleOnly = false;
        $type = strtolower(trim($type));
        if ($content === '' || trim($content) === '') {
            return ['题面内容为空'];
        }
        if ($type === 'pdf') {
            return str_starts_with($content, '%PDF-') ? [] : ['PDF 题面文件损坏'];
        }
        if (!in_array($type, ['html', 'txt'], true)) {
            return [];
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            return ['题面不是有效的 UTF-8 文本'];
        }

        $issues = $style = [];
        if (preg_match('/[\x{200B}\x{200C}\x{200D}\x{FEFF}]/u', $content)) {
            $issues[] = '题面包含不可见零宽字符';
        }

        if ($type === 'html') {
            $parsed = $this->parseHtml($content);
        } else {
            $parsed = $this->parseMarkdown($content);
        }

        $isChinese = preg_match('/[' . self::CJK . ']/u', $parsed['plainText'] . ' ' . implode(' ', $parsed['headings'])) === 1;

        if ($isChinese) {
            if (in_array('问题描述', $parsed['headings'], true)) {
                $style[] = '章节标题请使用「题目描述」而非「问题描述」';
            }
            $this->checkHeadings($parsed['headings'], $parsed['hasIntro'], $issues);
        }
        if ($parsed['unclosedMath']) {
            $issues[] = '题面存在未闭合的 $ 数学公式';
        }

        $this->checkMathFormulas($parsed['formulas'], $style, $issues);
        $this->checkProse($parsed['proseLines'], $parsed['blocks'], $isChinese, $style);
        if ($style && !$parsed['formulas'] && preg_match('/^[\d\s]+$/uD', $parsed['plainText'])) {
            $issues[] = '题面正文只有数字，请补充题意和输入输出要求';
        }

        if (preg_match(self::GRADING_RE, $parsed['plainText'])) {
            $issues[] = '本站采用 ICPC 通过制，题面不得包含部分分、子任务或数据占比';
        }

        // 仅区分验题草稿的采纳条件。赛前检查仍核对全部规范。
        $styleOnly = !$issues && $style;
        return array_values(array_unique([...$issues, ...$style]));
    }

    /**
     * @return array{
     *     headings: list<string>,
     *     formulas: list<string>,
     *     proseLines: list<string>,
     *     blocks: list<string>,
     *     plainText: string,
     *     unclosedMath: bool
     * }
     */
    private function parseHtml(string $raw): array
    {
        // 解包沙箱 iframe 包装的静态 HTML，确保上传的 HTML 题面同样受检。
        if (preg_match('/<iframe\b[^>]*\bsandbox\b[^>]*\bsrcdoc=(["\'])(.*?)\1/is', $raw, $m)) {
            $raw = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $body = $raw;
        if (preg_match('/<main\b[^>]*>(.*?)<\/main>/is', $raw, $m)) {
            $body = $m[1];
        } elseif (preg_match('/<body\b[^>]*>(.*?)<\/body>/is', $raw, $m)) {
            $body = $m[1];
        }
        $body = preg_replace('/<script\b[^>]*>.*?<\/script>|<style\b[^>]*>.*?<\/style>/is', '', $body) ?? $body;

        $headings = [];
        if (preg_match_all('/<h2\b[^>]*>(.*?)<\/h2>/is', $body, $hm)) {
            foreach ($hm[1] as $h) {
                $headings[] = trim(html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
        }

        // 在线编辑器保存的题面正文位于首个 <h2> 之前，等效于「题目描述」。
        $beforeFirstH2 = preg_split('/<h2\b/i', $body, 2)[0] ?? '';
        $hasIntro = trim(html_entity_decode(strip_tags($beforeFirstH2), ENT_QUOTES | ENT_HTML5, 'UTF-8')) !== '';

        // 移除样例节（直到下一个 <h2> 或文末），保留题面其余内容。
        $bodyNoSamples = preg_replace(
            '/<h2\b[^>]*>\s*样例\s*<\/h2>.*?(?=<h2\b|$)/is',
            '',
            $body
        ) ?? $body;

        $formulas = [];
        // 提取已编译 MathML 中的 TeX 注解，并替换为占位标记以便检查中英文/公式空格。
        $work = preg_replace_callback(
            '/<math\b[^>]*>.*?<annotation\b[^>]*encoding=["\']application\/x-tex["\'][^>]*>(.*?)<\/annotation>.*?<\/math>/is',
            static function (array $m) use (&$formulas): string {
                $formulas[] = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                return "\x01M\x02";
            },
            $bodyNoSamples
        ) ?? $bodyNoSamples;

        // 跳过 <pre> 和 <code> 中的字面量。
        $work = preg_replace('/<pre\b[^>]*>.*?<\/pre>/is', "\n", $work) ?? $work;
        $work = preg_replace('/<code\b[^>]*>.*?<\/code>/is', "\x01C\x02", $work) ?? $work;
        // 提取尚未编译为 MathML 的行内/块级 $...$ 公式。
        $unclosedMath = false;
        $work = $this->extractInlineMath($work, $formulas, $unclosedMath);

        // 收集 <p> 与 <li> 文本块用于句末标点检查。
        $blocks = [];
        if (preg_match_all('/<(p|li)\b[^>]*>(.*?)<\/\1>/is', $work, $bm, PREG_SET_ORDER)) {
            foreach ($bm as $b) {
                $inner = $b[2];
                if (preg_match('/<(?:p|ul|ol|table|a)\b/i', $inner)) {
                    continue;
                }
                $txt = trim(html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($txt !== '' && !preg_match('/^\x01[MC]\x02$/', $txt)) {
                    $blocks[] = $txt;
                }
            }
        }

        // 移除 <h2> 标题行后按块切分正文行。
        $proseHtml = preg_replace('/<h[1-6]\b[^>]*>.*?<\/h[1-6]>/is', "\n", $work) ?? $work;
        $proseHtml = preg_replace('/<\/?(?:p|li|ul|ol|div|br|tr|td|th|blockquote)\b[^>]*>/i', "\n", $proseHtml) ?? $proseHtml;
        $proseText = html_entity_decode(strip_tags($proseHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $proseLines = array_values(array_filter(
            array_map('trim', preg_split('/\R/u', $proseText) ?: []),
            static fn(string $line): bool => $line !== ''
        ));

        $plainText = trim(str_replace(["\x01M\x02", "\x01C\x02"], [' ', ' '], implode("\n", $proseLines)));

        return compact('headings', 'hasIntro', 'formulas', 'proseLines', 'blocks', 'plainText', 'unclosedMath');
    }

    /**
     * @return array{
     *     headings: list<string>,
     *     formulas: list<string>,
     *     proseLines: list<string>,
     *     blocks: list<string>,
     *     plainText: string,
     *     unclosedMath: bool
     * }
     */
    private function parseMarkdown(string $raw): array
    {
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        $lines = explode("\n", $raw);
        $headings = [];
        $hasIntro = false;
        $formulas = [];
        $proseLines = [];
        $blocks = [];
        $unclosedMath = false;

        $fence = null;
        $inDisplayMath = false;
        $mathBuf = [];
        $inSampleSection = false;
        $paraBuf = [];

        $flushPara = function () use (&$paraBuf, &$proseLines, &$blocks, &$formulas, &$unclosedMath): void {
            if (!$paraBuf) {
                return;
            }
            $joined = implode(' ', $paraBuf);
            $paraBuf = [];
            $clean = preg_replace('/`[^`\n]+`/', "\x01C\x02", $joined) ?? $joined;
            $clean = $this->extractInlineMath($clean, $formulas, $unclosedMath);
            $clean = trim($clean);
            if ($clean !== '') {
                $proseLines[] = $clean;
                if (!preg_match('/^\x01[MC]\x02$/', $clean)) {
                    $blocks[] = $clean;
                }
            }
        };

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if (!$inDisplayMath) {
                if ($fence === null && preg_match('/^(`{3,}|~{3,})/', $trimmed, $m)) {
                    $flushPara();
                    $fence = $m[1];
                    continue;
                }
                if ($fence !== null) {
                    if (preg_match('/^(' . preg_quote($fence[0], '/') . '{' . strlen($fence) . ',})$/', $trimmed)) {
                        $fence = null;
                    }
                    continue;
                }
            }
            if ($trimmed === '$$') {
                $flushPara();
                if ($inDisplayMath) {
                    $formulas[] = trim(implode("\n", $mathBuf));
                    $mathBuf = [];
                    $inDisplayMath = false;
                } else {
                    $inDisplayMath = true;
                }
                continue;
            }
            if ($inDisplayMath) {
                $mathBuf[] = $line;
                continue;
            }
            if ($trimmed === '') {
                $flushPara();
                continue;
            }
            if (preg_match('/^(#{1,4})\s+(.+)$/', $trimmed, $m)) {
                $flushPara();
                $title = trim($m[2]);
                if (strlen($m[1]) === 2) {
                    $headings[] = $title;
                    $inSampleSection = ($title === '样例');
                }
                continue;
            }
            if ($inSampleSection) {
                continue;
            }
            if (preg_match('/^(?:[-*]|\d+\.)\s+(.+)$/', $trimmed, $m)) {
                $flushPara();
                $item = preg_replace('/`[^`\n]+`/', "\x01C\x02", trim($m[1])) ?? trim($m[1]);
                $item = $this->extractInlineMath($item, $formulas, $unclosedMath);
                if ($item !== '') {
                    $proseLines[] = $item;
                    $blocks[] = $item;
                }
                continue;
            }
            if (!$headings && !$inSampleSection) {
                $hasIntro = true;
            }
            $paraBuf[] = $trimmed;
        }
        if ($inDisplayMath) {
            $unclosedMath = true;
        }
        $flushPara();

        $plainText = trim(str_replace(["\x01M\x02", "\x01C\x02"], [' ', ' '], implode("\n", $proseLines)));
        return compact('headings', 'hasIntro', 'formulas', 'proseLines', 'blocks', 'plainText', 'unclosedMath');
    }

    /** @param list<string> $formulas */
    private function extractInlineMath(string $text, array &$formulas, bool &$unclosedMath): string
    {
        // 先提取块级 $$...$$ 与 \[...\]，再提取行内 $...$ 与 \(...\)。
        $text = preg_replace_callback('/(?<!\\\\)\$\$(.+?)(?<!\\\\)\$\$/s', static function (array $m) use (&$formulas): string {
            $formulas[] = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return "\x01M\x02";
        }, $text) ?? $text;

        $text = preg_replace_callback('/\\\\\[(.+?)\\\\\]/s', static function (array $m) use (&$formulas): string {
            $formulas[] = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return "\x01M\x02";
        }, $text) ?? $text;

        $text = preg_replace_callback('/\\\\\((.+?)\\\\\)/s', static function (array $m) use (&$formulas): string {
            $formulas[] = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return "\x01M\x02";
        }, $text) ?? $text;

        $text = preg_replace_callback('/(?<!\\\\)\$([^$\n]+?)(?<!\\\\)\$/', static function (array $m) use (&$formulas): string {
            $formulas[] = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return "\x01M\x02";
        }, $text) ?? $text;

        if (preg_match('/(?<!\\\\)\$/', $text)) {
            $unclosedMath = true;
        }
        return $text;
    }

    /**
     * @param list<string> $headings
     * @param list<string> $issues
     */
    private function checkHeadings(array $headings, bool $hasIntro, array &$issues): void
    {
        $missing = [];
        if (!$hasIntro && !array_intersect($headings, ['题目描述', '描述', '问题描述'])) {
            $missing[] = '题目描述';
        }
        if (!array_intersect($headings, ['输入格式', '输入'])) {
            $missing[] = '输入格式';
        }
        if (!array_intersect($headings, ['输出格式', '输出'])) {
            $missing[] = '输出格式';
        }
        if (!array_intersect($headings, ['数据范围', '数据范围与提示'])) {
            $missing[] = '数据范围';
        }
        if ($missing) {
            $issues[] = '缺少必要章节（' . implode('、', $missing) . '）';
        }
    }

    /**
     * @param list<string> $formulas
     * @param list<string> $issues
     */
    private function checkMathFormulas(array $formulas, array &$issues, array &$blocking): void
    {
        $badOp = $shortCmd = $starMul = $progSci = $unbraced = $angleSpace = $cnPunct = $bigBound = null;
        $ambiguousScript = false;

        foreach ($formulas as $tex) {
            if ($badOp === null && preg_match('/(!=|<=|>=|==)/', $tex, $m)) {
                $badOp = $m[1];
            }
            if ($shortCmd === null && preg_match('/\\\\(le|ge|ne)(?![a-zA-Z])/', $tex, $m)) {
                $shortCmd = '\\' . $m[1];
            }
            if ($starMul === null && preg_match('/(?<![^\\\\]\^)(?<!\{)\*(?!\})/', $tex)) {
                $starMul = $tex;
            }
            if ($progSci === null && preg_match('/(?<!\\\\)\b(\d+[eE][+-]?\d+)\b/', $tex, $m)) {
                $progSci = $m[1];
            }
            if ($unbraced === null && preg_match('/([_^](?![{\\\\])[^\s{},()\[\]^_])/', $tex, $m)) {
                $unbraced = $m[1];
            }
            // 10^12 只把 1 排入指数，和 10^5 缺少分组的影响不同。
            if (preg_match('/[_^](?:\d{2}|[+-]\d|\d\.\d)/', $tex)) {
                $ambiguousScript = true;
            }
            if ($angleSpace === null && preg_match('/(?<!\s)[<>]|[<>](?!\s)/', $tex)) {
                $angleSpace = $tex;
            }
            if ($cnPunct === null && preg_match('/[，。；：]/u', $tex)) {
                $cnPunct = $tex;
            }
            if ($bigBound === null && preg_match_all('/(?<![0-9.])([1-9][0-9]{5,})(?![0-9.])/', $tex, $nm)) {
                foreach ($nm[1] as $num) {
                    if (strlen(rtrim($num, '0')) <= 3) {
                        $bigBound = $num;
                        break;
                    }
                }
            }
        }

        if ($badOp !== null) {
            $issues[] = "公式中请用 \\leq、\\geq、\\neq、= 替代代码运算符（含 {$badOp}）";
        }
        if ($shortCmd !== null) {
            $issues[] = "公式中请统一使用 \\leq、\\geq、\\neq（含 {$shortCmd}）";
        }
        if ($starMul !== null) {
            $issues[] = '公式中乘法请使用 \\times 而非 *';
        }
        if ($progSci !== null) {
            $issues[] = "公式中请用 10 的幂替代程序写法（含 {$progSci}）";
        }
        if ($ambiguousScript) {
            $blocking[] = self::UNBRACED_SCRIPT;
        } elseif ($unbraced !== null) {
            $issues[] = self::UNBRACED_SCRIPT;
        }
        if ($angleSpace !== null) {
            $issues[] = '公式中 <、> 两侧请保留空格';
        }
        if ($cnPunct !== null) {
            $issues[] = '公式内不得包含中文标点';
        }
        if ($bigBound !== null) {
            $issues[] = "整数界 {$bigBound} 请改用十的幂或科学计数法";
        }
    }

    /**
     * @param list<string> $proseLines
     * @param list<string> $blocks
     * @param list<string> $issues
     */
    private function checkProse(array $proseLines, array $blocks, bool $isChinese, array &$issues): void
    {
        $missingSpace = false;
        $extraSpace = false;
        $halfPunct = false;
        $rawMathInProse = null;

        foreach ($proseLines as $line) {
            // 跳过 URL 避免将 https:// 中的冒号误判为中文标点。
            $noUrl = preg_replace('~https?://\S+~i', '', $line) ?? $line;

            if ($rawMathInProse === null && preg_match('/\b(\d+[eE][+-]?\d+|10\^\d+)\b|(<=|>=|!=)/', $noUrl, $m)) {
                $rawMathInProse = $m[0];
            }
            if (!$isChinese) {
                continue;
            }
            if (!$missingSpace && preg_match('/[' . self::CJK . '](?:\x01[MC]|[A-Za-z0-9])|(?:[MC]\x02|[A-Za-z0-9])[' . self::CJK . ']/u', $noUrl)) {
                $missingSpace = true;
            }
            if (!$extraSpace && preg_match('/ [' . self::FULL_PUNCT . ']|[' . self::FULL_PUNCT . '] /u', $noUrl)) {
                $extraSpace = true;
            }
            if (!$halfPunct) {
                if (str_contains($noUrl, '"')) {
                    $halfPunct = true;
                } else {
                    // 仅当半角 , ; : 紧邻中文或公式占位符时判定为中文语境混用半角标点（放行时间 5:30 等）。
                    $noTime = preg_replace('/\b\d{1,2}:\d{2}(?::\d{2})?\b/', '', $noUrl) ?? $noUrl;
                    if (preg_match('/(?:[' . self::CJK . ']|\x02)\s*[,;:]|[,;:]\s*(?:[' . self::CJK . ']|\x01)/u', $noTime)) {
                        $halfPunct = true;
                    }
                }
            }
        }

        if ($rawMathInProse !== null) {
            $issues[] = "正文中的数学符号请使用 KaTeX 公式（含 {$rawMathInProse}）";
        }
        if ($missingSpace) {
            $issues[] = '中文与英文、数字或公式之间缺少半角空格';
        }
        if ($extraSpace) {
            $issues[] = '中文标点旁存在多余空格';
        }
        if ($halfPunct) {
            $issues[] = '中文正文请使用全角标点与「」引号';
        }

        if ($isChinese) {
            foreach ($blocks as $blk) {
                $stripped = trim(str_replace(["\x01M\x02", "\x01C\x02"], '', $blk));
                if ($stripped === '' && preg_match('/^(?:\x01[MC]\x02\s*)+$/', $blk)) {
                    continue;
                }
                $last = mb_substr($blk, -1, 1, 'UTF-8');
                if ($last === '」' || $last === '）' || $last === '》') {
                    $prev = mb_substr($blk, -2, 1, 'UTF-8');
                    if (str_contains('。？！；：', $prev)) {
                        continue;
                    }
                }
                if (!str_contains('。？！；：，', $last)) {
                    $issues[] = '部分段落或列表项缺少句末标点';
                    break;
                }
            }
        }
    }
}
