<?php declare(strict_types=1);

namespace App\Service;

final class XmuStatementHtml
{
    public const POLICY = "default-src 'none'; style-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'none'";
    private const META = '<meta http-equiv="Content-Security-Policy" content="' . self::POLICY . '">';
    private const FRAME_START = '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<iframe sandbox title="Problem statement" style="position:fixed;inset:0;width:100%;height:100%;border:0" srcdoc="';
    private const FRAME_END = '"></iframe>';

    // 只接受站内 Markdown 渲染器和示例题包实际生成的完整标签，属性也必须逐字匹配。
    private const OPEN_TAGS = [
        'p', 'h2', 'h3', 'h4', 'strong', 'code', 'pre', 'ul', 'ol', 'li',
        'div style="max-width:100%;overflow-x:auto;padding:.4em 0"',
        'table', 'thead', 'tbody', 'tr', 'td', 'th', 'th scope="col"',
        'math', 'math display="block"', 'math xmlns="http://www.w3.org/1998/Math/MathML"',
        'math xmlns="http://www.w3.org/1998/Math/MathML" display="block"',
        'semantics', 'annotation encoding="application/x-tex"', 'mrow', 'mi', 'mn', 'mo', 'mtext',
        'msub', 'msup', 'msubsup', 'mfrac', 'msqrt', 'mroot', 'mover', 'munder', 'munderover',
        'mi mathvariant="normal"', 'mi mathvariant="monospace"', 'mo mathvariant="normal"',
        'mo stretchy="false"', 'mo separator="true"',
        'mo mathvariant="normal" lspace="0em" rspace="0em"', 'mo lspace="0em" rspace="0em"',
        'mo lspace="0.22em" rspace="0.22em"',
    ];

    /** 保持个人导入题包的存储格式，已有题面和新导入题面走同一条展示路径。 */
    public static function wrap(string $html): string
    {
        return self::FRAME_START . htmlspecialchars(self::META . $html, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . self::FRAME_END;
    }

    // 浏览器会丢弃 pre 的首个换行。只在已校验或站内生成的展示片段中补齐，保留题面和样例原文。
    public static function preservePreNewlines(string $html): string
    {
        return preg_replace('~<pre(?: class="xmu-statement-txt")?>(?=[\r\n])~', "$0\n", $html);
    }

    /** @return array{mode: 'html-inline', html: string}|array{mode: 'html-sandbox', srcdoc: string} */
    public static function prepare(string $html): array
    {
        $body = self::body($html);
        if ($body !== null && self::validBody($body)) {
            return ['mode' => 'html-inline', 'html' => self::preservePreNewlines($body)];
        }

        // 只解开本站格式的一层包装。即使包装被伪造，解码后的内容也始终留在受限的 iframe 中。
        if (str_starts_with($html, self::FRAME_START) && str_ends_with($html, self::FRAME_END)) {
            $srcdoc = substr($html, strlen(self::FRAME_START), -strlen(self::FRAME_END));
            $html = html_entity_decode($srcdoc, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return ['mode' => 'html-sandbox', 'srcdoc' => str_starts_with($html, self::META) ? $html : self::META . $html];
    }

    /** 只取本站模板的正文，丢弃旧题包中的样式和页面已显示的题名。模板本身不能证明来源。 */
    private static function body(string $html): ?string
    {
        $end = "\n</main></body></html>\n";
        if (str_starts_with($html, XmuProblemArchive::HTML_START) && str_ends_with($html, $end)) {
            return substr($html, strlen(XmuProblemArchive::HTML_START), -strlen($end));
        }
        if (str_ends_with($html, $end) && preg_match(
            '~\A<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>[^<]*</title></head><body><main>\n~',
            $html, $head
        )) {
            return substr($html, strlen($head[0]), -strlen($end));
        }
        $end = "\n</main>\n</body>\n</html>\n";
        if (str_ends_with($html, $end) && preg_match(
            '~\A<!doctype html>\n<html lang="zh-CN">\n<head>\n<meta charset="utf-8">\n'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">\n<title>[^<]*</title>\n'
            . '<style>[^<]*</style>\n</head>\n<body>\n<main>\n<h1>[^<]*</h1>\n~', $html, $head
        )) {
            return substr($html, strlen($head[0]), -strlen($end));
        }
        return null;
    }

    /** 所有文字中的小于号均已转义。逐个检查原始标签和配对关系，遇到未知标记就隔离整份题面。 */
    private static function validBody(string $body): bool
    {
        if (!mb_check_encoding($body, 'UTF-8') || str_contains($body, "\0")) {
            return false;
        }
        $stack = [];
        $offset = 0;
        while (($start = strpos($body, '<', $offset)) !== false) {
            $end = strpos($body, '>', $start);
            if ($end === false || $end - $start > 128) {
                return false;
            }
            $offset = $end + 1;
            $token = substr($body, $start, $offset - $start);
            if (in_array($token, ['<br>', XmuProblemArchive::SAMPLE_START, XmuProblemArchive::SAMPLE_END], true)) {
                continue;
            }
            $tag = substr($token, 1, -1);
            if (str_starts_with($tag, '/')) {
                if (array_pop($stack) !== substr($tag, 1)) {
                    return false;
                }
            } elseif (count($stack) < 64 && in_array($tag, self::OPEN_TAGS, true)) {
                $stack[] = explode(' ', $tag, 2)[0];
            } else {
                return false;
            }
        }
        return !$stack;
    }
}
