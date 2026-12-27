<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\Problem;
use DomainException;

final class XmuReviewStatement
{
    private const SAMPLE_NUMBER = '[（(]?\h*+[#＃]?\h*+[\d一二三四五六七八九十]+\h*+[）)]?\h*+';

    public static function editable(Problem $problem, array $fields, bool $mayApply): ?array
    {
        $html = (string)$problem->getProblemstatement();
        if (!$mayApply || !$fields['samplesEditable'] || $problem->getProblemstatementType() !== 'html'
            || !XmuProblemArchive::isOnlineHtml($html)) {
            return null;
        }
        // 普通编辑器会提取样例并把说明移到提示栏。AI 只能修改拆分前的正文，样例整栏保留。
        if (XmuProblemArchive::linkedSamples($problem) && $fields['extractedSamples']) {
            return null;
        }
        $editable = XmuProblemArchive::extractYbtOjSections($problem) + $fields;
        try {
            $restored = self::render($problem, $editable, []);
        } catch (DomainException) {
            return null;
        }
        return $restored === $html ? $editable : null;
    }

    // 旧题也可能把样例写在某一正文栏内。保留该处及后文，不允许新增分栏或样例标题。
    private static function protectedTail(string $field): string
    {
        $field = str_replace(["\r\n", "\r"], "\n", $field);
        $plain = strtr($field, "*`", '  ');
        $heading = '/^\h*+(?:#{1,2}\h|(?:#{3,4}\h+)?样\h*例\h*+(?:(?:输入|输出)\h*+)?'
            . '(?:' . self::SAMPLE_NUMBER . '(?:(?:输入|输出)\h*+)?)?(?:[:：]|$))/mu';
        if (preg_match($heading, $plain, $match, PREG_OFFSET_CAPTURE) === false) {
            throw new DomainException('无法核对题面分栏，请保留原文。');
        }
        return $match ? substr($field, $match[0][1]) : '';
    }

    private static function sampleNotes(string $field): string
    {
        $pattern = '/^[#*\h]*+样\h*例\h*+(?:' . self::SAMPLE_NUMBER . ')?(?:解释|说明).*\z/msu';
        if (preg_match($pattern, $field, $notes) === false) {
            throw new DomainException('无法核对样例说明，请保留原文。');
        }
        return $notes[0] ?? '';
    }

    public static function normalizeScripts(string $markdown): string
    {
        $math = <<<'REGEX'
%(*ANYCRLF)
    (?: ^\h*+ (`{3,}+|~{3,}+) .*? (?: ^\h*+ \1 \h*+ $ | \z )
      | (`++) [^\r\n]*? (?: \2 | $ )
      | ^\h*+ (?: [#]{1,4}\h++ )? [*`\h]*+ 样\h*例 \h*+ (?: 输入 | 输出 | [#＃0-9：:] | (?:说明|解释)? \h*$ ) .*\z
    ) (*SKIP)(*F)
  | (?<![\\$]) (?:
        \$\$ (?: \\. | [^\\$`] )++ \$\$
      | \$ (?: \\[^\r\n] | [^\\$`\r\n] )++ \$
    ) (?!\$)
%msux
REGEX;
        $script = <<<'REGEX'
% (?: [_^] | \\(?:text[a-z]*|operatorname) ) \h* ( \{ (?: [^{}\\]++ | \\. | (?1) )*+ \} ) (*SKIP)(*F)
| (?<!\\) ([_^]) ([A-Za-z0-9](?![A-Za-z0-9]|\.\d)|\h*\*)
%x
REGEX;
        return preg_replace_callback($math, static fn(array $match): string =>
            preg_replace($script, '$2{$3}', $match[0]) ?? $match[0], $markdown) ?? $markdown;
    }

    private static function formula(string $tex): string
    {
        $tex = substr(self::normalizeScripts('$$' . trim($tex) . '$$'), 2, -2);
        $tex = preg_replace_callback('/\\\\(?:text[a-z]*|operatorname|mbox)\h*(\{(?:[^{}\\\\]++|\\\\.|(?1))*+\})/',
            static fn($m) => "\0" . bin2hex($m[0]) . "\0", $tex) ?? $tex;
        $tex = preg_replace_callback('/\\\\(?:(le|ge|ne)q?|times)(?![a-zA-Z])/', static fn($m) =>
            ['le' => '≤', 'ge' => '≥', 'ne' => '≠', 'times' => '×'][$m[1] ?? 'times'], $tex) ?? $tex;
        $tex = strtr($tex, ['<=' => '≤', '>=' => '≥', '!=' => '≠', '==' => '=', '−' => '-']);
        $tex = preg_replace('/(?<![\\\\^_{])\*(?!\})/', '×', $tex) ?? $tex;
        $tex = preg_replace('/(?<=[≤≥≠<>=×])\h++|(?<!\h)\h++(?=[≤≥≠<>=×])/u', '', $tex) ?? $tex;

        // 与 QOJ 导入保持一致。只展开独立的十进制界，不改变除法、幂或下标里的运算顺序。
        return preg_replace_callback('/(^|[≤≥≠<>=,;(\[])\h*(-?)((?:0|[1-9]\d*)(?:\.\d+)?)'
            . '(?:[eE]([+-]?\d{1,6})|×10\^\{([+-]?\d{1,6})\})?(?=\h*(?:$|[≤≥≠<>=,;)\]+-]))/u',
            static function (array $m): string {
                $digits = str_replace('.', '', $m[3]);
                $significant = trim($digits, '0');
                if ($significant === '' || (!isset($m[4])
                    && (str_contains($m[3], '.') || strlen($digits) < 6 || strlen($significant) > 3))) {
                    return $m[0];
                }
                $coefficient = $significant[0] . (strlen($significant) > 1 ? '.' . substr($significant, 1) : '');
                $power = strcspn($m[3], '.') - strspn($digits, '0') - 1 + (int)($m[5] ?? $m[4] ?? 0);
                return $m[1] . $m[2] . ($coefficient === '1' ? '' : $coefficient . '×') . '10^{' . $power . '}';
            }, $tex) ?? $tex;
    }

    private static function normalized(string $value): array
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $tokens = <<<'REGEX'
~
(?(DEFINE)
    (?<bound> 10\^\d+ | \d+(?:\.\d+)?[eE][+-]?\d+ | [1-9]\d{5,} )
    (?<variable> [a-zA-Z](?:_(?:\{[a-zA-Z0-9]+\}|[a-zA-Z0-9]))? )
    (?<atom> -?(?: (?&bound) | \d+(?:\.\d+)? | (?&variable) | \$ (?&variable) \$ ) )
    (?<relation> \h* (?: <= | >= | != | == | [<>=≤≥≠] ) \h* (?&atom) )
)
  (?<!\x60) (?<ticks> \x60++ ) [^\r\n]*? \k<ticks> | https?://\S+
| “ [^”\n]* ” | ‘ [^’\n]* ’ | (?<![a-zA-Z0-9]) ' (?: \\. | [^\\'\n] )*+ ' (?![a-zA-Z0-9])
| " (?<quoted> [^"\n]* ) " | 「 (?<bracketed> [^」\n]* ) 」
| (?<![\\$]) (?<display> \$\$ (?: \\. | [^\\$\x60] )++ \$\$ ) (?!\$)
| (?<![a-zA-Z0-9_./\\$]) (?<chain> (?&atom) (?&relation)+ ) (?![a-zA-Z0-9_$^]|\.\d)
| (?<![\\$]) \$ (?<inline> (?: \\[^\n] | [^\\$\x60\n] )++ ) \$ (?!\$)
| (?<![a-zA-Z0-9_./\\$]) (?<raw>
      -? (?&bound)
    | \$ (?&atom) (?&relation)*
    | (?&atom) (?&relation)* \$ (?![^\n$]*\$)
  ) (?![a-zA-Z0-9_$^]|\.\d)
~msux
REGEX;
        // 占位比较可使标点和空格规则只作用于正文，字面量和公式仍逐个核对。
        $parts = [];
        $plain = preg_replace_callback($tokens, static function (array $m) use (&$parts): string {
            if (!empty($m['raw']) || !empty($m['chain'])) {
                $math = preg_replace('/\b10\^(\d+)/', '10^{$1}', str_replace('$', '', $m[0]));
            } elseif (isset($m['inline'])) {
                $math = $m['inline'];
            } elseif (isset($m['display'])) {
                $parts[] = ['display', self::formula(substr($m['display'], 2, -2))];
                return "\x01";
            } elseif (isset($m['quoted']) || isset($m['bracketed'])) {
                $parts[] = ['quote', $m['bracketed'] ?? $m['quoted']];
                return "「\x01」";
            } else {
                $parts[] = ['literal', $m[0]];
                return "\x01";
            }
            $inline = '';
            $fragments = preg_split('/([，。；：])/u', $math, -1, PREG_SPLIT_DELIM_CAPTURE);
            foreach ($fragments as $part) {
                if (substr_count($part, '{') !== substr_count($part, '}')) {
                    $fragments = [$math];
                    break;
                }
            }
            foreach ($fragments as $i => $part) {
                if ($i % 2) {
                    $inline .= $part;
                } elseif (trim($part) !== '') {
                    $parts[] = ['math', self::formula($part)];
                    $inline .= "\x01";
                }
            }
            return $inline;
        }, $value);
        if ($plain === null) {
            throw new DomainException('无法核对题面格式，请保留原文。');
        }
        $plain = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $plain) ?? $plain;
        $plain = strtr($plain, [',' => '，', ':' => '：', ';' => '；', '(' => '（', ')' => '）']);
        $plain = preg_replace_callback('/(?<=[\p{Han}」）])[!?]/u',
            static fn($m) => $m[0] === '!' ? '！' : '？', $plain) ?? $plain;
        $punct = '[\p{Han}，。；：！？（）、「」《》【】—…]';
        $plain = preg_replace("/(?<=$punct)\\h++|(?<!\\h)\\h++(?=$punct)/u", '', $plain) ?? $plain;
        $plain = preg_replace('/(?<!\h)[。？！；：.]?\h*+$/mu', '', $plain) ?? $plain;
        return [trim($plain), $parts];
    }

    public static function formattingOnly(string $before, string $after): bool
    {
        return $before === $after || (strpbrk($before . $after, "\0\x01\x02") === false
            && self::codeBlocks($before) === self::codeBlocks($after)
            && self::normalized($before) === self::normalized($after));
    }

    private static function sentenceBoundary(string $left, string $right): bool
    {
        if (preg_match('/(?:^|\R|[。？！；：][」）】》”’]*)\h*\z/u', $left)) {
            return true;
        }
        $end = '[\p{Pe}\p{Pf}"\']*\h*\z';
        if (!preg_match('/[.!?]' . $end . '/u', $left)) {
            return false;
        }
        if (preg_match('/^\h*(?:\R|\z)/u', $right)) {
            return true;
        }
        // 英文行内须能识别下一句，避免拆开小数、缩写和阶乘。
        return (preg_match('/\h\z/u', $left) || preg_match('/^\h/u', $right))
            && preg_match('/^\h*[\p{Lu}\p{Han}\p{Ps}\p{Pi}$`"\']/u', $right)
            && !preg_match('/\b(?:(?:[a-z]\.){2,}|(?:mr|mrs|ms|dr|prof|fig|no|eq|st|vs|etc)\.)' . $end . '/iu', $left);
    }

    /** @param list<string> $wordings 同一栏由出题人选定的完整句子。 */
    public static function revisionOnly(string $before, string $after, array $wordings): bool
    {
        if ($wordings) {
            if (self::codeBlocks($before) !== self::codeBlocks($after) || str_contains($after, "\x02")) {
                return false;
            }
            $before = self::normalizeScripts($before);
            $after = self::normalizeScripts($after);
        }
        foreach (array_unique($wordings) as $sentence) {
            $sentence = self::normalizeScripts(trim($sentence));
            if ($sentence === '' || substr_count($after, $sentence) !== 1) {
                return false;
            }
            [$left, $right] = explode($sentence, $after, 2);
            $marked = $left . "\x02" . $right;
            // 同时核对原句界与插句两侧，避免插句掩盖原文中的小数、缩写或阶乘。
            // 在行内代码、引号或公式中插句会被归到对应字面量，正文中不能再找到插入位置。
            if (!self::sentenceBoundary($left, $right) || !self::sentenceBoundary($left, $sentence)
                || (!self::sentenceBoundary($sentence, $right) && !preg_match('/^\h*(?:[。？！；：.]|\R|$)/u', $right))
                || !str_contains(self::normalized($marked)[0], "\x02")
                || str_contains(implode('', self::codeBlocks($marked)), "\x02")
                || str_contains(self::protectedTail($marked) . self::sampleNotes($marked), "\x02")) {
                return false;
            }
            if (str_contains($before, $sentence)) {
                continue;
            }
            if (str_ends_with($left, "\n") && str_starts_with($right, "\n")) {
                $right = ltrim($right, "\r\n");
            } elseif (str_ends_with($left, ' ') && str_starts_with($right, ' ')) {
                $right = substr($right, 1);
            }
            $after = $left . $right;
        }
        return self::formattingOnly($before, $after);
    }

    private static function codeBlocks(string $value): array
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        if (preg_match_all('/^\h*(~{3,}+|\x60{3,}+)[^\n]*\n.*?(?:^\h*\1\h*$|\z)|^(?: {4}|\t)[^\n]*$/msu',
            $value, $matches) === false) {
            throw new DomainException('无法核对题面代码块，请保留原文。');
        }
        return $matches[0];
    }

    public static function render(Problem $problem, array $editable, array $text): string
    {
        if (array_diff_key($text, XmuProblemReview::SECTIONS)) {
            throw new DomainException('建议包含不允许修改的题面字段。');
        }
        foreach ($text as $key => $value) {
            if ($value === $editable[$key]) {
                continue;
            }
            if (!is_string($value) || trim($value) === '' || self::protectedTail($value) !== self::protectedTail($editable[$key])
                || !self::formattingOnly(self::sampleNotes($editable[$key]), self::sampleNotes($value))) {
                throw new DomainException('请保留题面分栏、样例及说明。');
            }
            if (self::codeBlocks($value) !== self::codeBlocks($editable[$key])) {
                throw new DomainException('请保留题面中的代码块。');
            }
        }
        $markdown = XmuProblemEditor::markdown($text + $editable);
        if (!XmuProblemArchive::linkedSamples($problem)) {
            return XmuProblemArchive::renderMarkdownHtml($markdown);
        }
        $pairs = XmuProblemEditor::pairs($editable, $editable['savedSamples']);
        return XmuProblemArchive::renderMarkdownHtml($markdown, $pairs, true);
    }
}
