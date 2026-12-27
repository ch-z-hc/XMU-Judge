<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\Problem;
use DomainException;

final class XmuReviewStatement
{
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
        return preg_match('/^\h*(?:#{1,2}\h|(?:#{3,4}\h+)?样\h*例)/mu', $plain, $match, PREG_OFFSET_CAPTURE)
            ? substr($field, $match[0][1]) : '';
    }

    public static function normalizeScripts(string $markdown): string
    {
        $math = <<<'REGEX'
%(*ANYCRLF)
    (?: ^\h* (`{3,}|~{3,}) .*? (?: ^\h* \1 \h* $ | \z )
      | (`++) [^\r\n]*? (?: \2 | $ )
      | ^\h* (?: [#]{1,4}\h+ )? [*`\h]* 样\h*例 .*\z
    ) (*SKIP)(*F)
  | (?<![\\$]) (?:
        \$\$ (?: \\. | [^\\$`] )++ \$\$
      | \$ (?: \\[^\r\n] | [^\\$`\r\n] )++ \$
    ) (?!\$)
%msux
REGEX;
        $script = <<<'REGEX'
% (?: [_^] | \\(?:text[a-z]*|operatorname) ) \h* ( \{ (?: [^{}\\]++ | \\. | (?1) )*+ \} ) (*SKIP)(*F)
| (?<!\\) ([_^]) ([A-Za-z0-9]) (?![A-Za-z0-9]|\.\d)
%x
REGEX;
        return preg_replace_callback($math, static fn(array $match): string =>
            preg_replace($script, '$2{$3}', $match[0]) ?? $match[0], $markdown) ?? $markdown;
    }

    public static function formattingOnly(string $before, string $after): bool
    {
        $literals = '/(\x60++)[^\r\n]*?\1/u';
        if (preg_match_all($literals, $before, $left) === false || preg_match_all($literals, $after, $right) === false
            || $left[0] !== $right[0]) {
            return false;
        }
        $normalize = static function (string $value): string {
            $value = self::normalizeScripts($value);
            $value = preg_replace_callback('/(?<!\\\\)\$([^\$\r\n]+)\$/u', static function ($match) {
                $formula = preg_replace('/\\\\(le|ge|ne)(?![a-zA-Z])/', '\\\\$1q', $match[0]) ?? $match[0];
                $formula = strtr($formula, ['<=' => '\leq', '>=' => '\geq', '!=' => '\neq', '==' => '=', '*' => '\times']);
                return preg_replace('/\h*(\\\\(?:leq|geq|neq|times)(?![a-zA-Z])|[<>=])\h*/u', '$1', $formula) ?? $formula;
            }, $value) ?? $value;
            // 保留数字间的分隔和运算符，避免把「1 2」压成「12」。
            $value = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $value) ?? $value;
            $value = preg_replace('/(?<=\p{Han})\h+|\h+(?=\p{Han})/u', '', $value) ?? $value;
            $value = preg_replace('/[。.]?\h*$/mu', '', str_replace("\r", '', $value)) ?? $value;
            return trim(strtr($value, ['，' => ',', '：' => ':', '；' => ';', '？' => '?', '！' => '!']));
        };
        return $normalize($before) === $normalize($after);
    }

    private static function codeBlocks(string $value): array
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        if (preg_match_all('/^\h*(~{3,}|\x60{3,})[^\n]*\n.*?(?:^\h*\1\h*$|\z)|^(?: {4}|\t)[^\n]*$/msu',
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
            if (!is_string($value) || trim($value) === '' || self::protectedTail($value) !== self::protectedTail($editable[$key])) {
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
