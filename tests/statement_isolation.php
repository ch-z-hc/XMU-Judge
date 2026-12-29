<?php declare(strict_types=1);

// 仅用 DOMjudge 类库和内存实体，不启动应用或连接数据库。
use App\Controller\XmuProblemViewController;
use App\Entity\{Contest, ContestProblemsetContent, Problem, ProblemStatementContent};
use App\EventListener\XmuStatementResponse;
use App\Service\{XmuProblemArchive, XmuStatementHtml};
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernel;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

$webapp = $argv[1] ?? throw new RuntimeException('请指定 DOMserver 的 webapp 目录。');
require_once $webapp . '/vendor/autoload.php';
require_once __DIR__ . '/../extension/src/Service/XmuProblemArchive.php';
require_once __DIR__ . '/../extension/src/Service/XmuStatementHtml.php';
require_once __DIR__ . '/../extension/src/Controller/XmuProblemViewController.php';
require_once __DIR__ . '/../extension/src/EventListener/XmuStatementResponse.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function problem(string $type, string $raw): Problem
{
    return (new Problem())->setProbid(1)->setName('离线题面')->setProblemstatementType($type)
        ->setProblemStatementContent((new ProblemStatementContent())->setContent($raw));
}

function prepare(string $html): array
{
    return XmuProblemViewController::prepareStatement(problem('html', $html));
}

$markdown = <<<'MD'
## 输入格式

**正整数** $n < 10$ 和 `x < y && y > z`。
下一行。

- 第一项
- 第二项

### 说明

#### 代码

```
if (x < y) {}
```

$$
x^{2} + y^{2}
$$
MD;
$samples = [["1 < 2\n", "YES\n"], [" </pre> &\n第二行\n", "  'NO'\n"]];
$online = XmuProblemArchive::renderMarkdownHtml($markdown, $samples, true);
$prepared = prepare($online);
expect($prepared === ['mode' => 'html-inline', 'html' => XmuProblemArchive::renderMarkdownFragment($markdown, $samples)],
    '在线题面丢失了公式、格式或样例');
expect(str_contains($prepared['html'], '<code>x &lt; y &amp;&amp; y &gt; z</code>')
    && str_contains($prepared['html'], "<pre> &lt;/pre&gt; &amp;\n第二行\n</pre>"), '行内代码或多行样例未正确转义');
$leading = XmuProblemArchive::renderMarkdownHtml($markdown, [["\n1\n", "\r\n2\n"]], true);
$display = prepare($leading);
expect(str_contains($leading, "<pre>\n1\n</pre>") && str_contains($display['html'], "<pre>\n\n1\n</pre>")
    && str_contains($display['html'], "<pre>\n\r\n2\n</pre>"), '展示时应保留样例首行空白，原始题面不可改变');
$table = '<table><thead><tr><th>组别</th><th>范围</th><th>说明</th></tr></thead><tbody>'
    . '<tr><td>1</td><td><math><mi>n</mi></math></td><td><strong>正整数</strong></td></tr>'
    . '<tr><td>2</td><td><code>x &lt; y</code></td><td><pre>1 2</pre></td></tr></tbody></table>';
$updated = XmuProblemArchive::syncSamples(str_replace('</main>', $table . "\n</main>", $online), [$samples[1]]);
$view = prepare($updated);
expect($view['mode'] === 'html-inline' && str_contains($view['html'], $table)
    && substr_count($view['html'], '<table>') === 2, '多列表格或样例同步破坏了站内题面');
expect(prepare(XmuProblemArchive::renderMarkdownHtml($markdown, $samples))['mode'] === 'html-inline',
    '未关联的旧版样例表未保留页内展示');
$legacy = '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>合成旧题</title></head><body><main>' . "\n"
    . '<ol><li>第一步</li></ol><div style="max-width:100%;overflow-x:auto;padding:.4em 0">'
    . '<math><mo mathvariant="normal" lspace="0em" rspace="0em">=</mo><mo lspace="0.22em" rspace="0.22em">+</mo>'
    . '<mo lspace="0em" rspace="0em">!</mo></math></div>' . "\n</main></body></html>\n";
expect(prepare($legacy)['mode'] === 'html-inline'
    && prepare(str_replace('padding:.4em 0', 'position:fixed', $legacy))['mode'] === 'html-sandbox'
    && prepare(str_replace('0.22em', '100px', $legacy))['mode'] === 'html-sandbox', '旧模板样式仅允许预定义值');
$fixtures = json_decode(file_get_contents(__DIR__ . '/../fixtures/problems.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($fixtures as $fixture) {
    $view = prepare($fixture['html']);
    expect($view['mode'] === 'html-inline' && !str_contains($view['html'], '<h1>')
        && !str_contains($view['html'], '<style>') && str_contains($view['html'], '<table>')
        && substr_count($view['html'], '<math') === substr_count($fixture['html'], '<math'), '示例题包未保留格式');
}

$policy = "default-src 'none'; style-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'none'";
$meta = '<meta http-equiv="Content-Security-Policy" content="' . $policy . '">';
$external = '<p>外部题面</p>';
$cases = [
    '<img src=x onerror="void(0)">', '<svg onload="void(0)"></svg>', '<a href="javascript:void(0)">链接</a>',
    '<style>body{color:red}</style>', '<meta http-equiv="refresh" content="0">', '<form></form>',
    '<p onclick="void(0)">正文</p>', '<script>void(0)</script>', '<iframe sandbox srcdoc="正文"></iframe>',
    '<math><mi href="x">n</mi></math>', '<math><annotation encoding="text/html">x</annotation></math>',
    '<!--未知注释-->', '<p><code>错误嵌套</p></code>', '</div>', '<p', "<p>\0</p>",
];
expect(prepare($external) === ['mode' => 'html-sandbox', 'srcdoc' => $meta . $external], '外部静态 HTML 不应进入主页面');
foreach ($cases as $case) {
    foreach ([$case, str_replace('</main>', $case . '</main>', $online),
              str_replace('</main>', $case . '</main>', $fixtures[0]['html'])] as $raw) {
        expect(prepare($raw) === ['mode' => 'html-sandbox', 'srcdoc' => $meta . $raw], '外部内容或伪造的模板没有隔离');
    }
}
$wrapped = XmuStatementHtml::wrap($external);
$withoutPolicy = str_replace(htmlspecialchars($meta, ENT_QUOTES, 'UTF-8'), '', $wrapped);
expect($wrapped !== $withoutPolicy && prepare($wrapped) === prepare($external) && prepare($withoutPolicy) === prepare($external),
    '个人导入包装器缺少强制策略');
expect(prepare(XmuStatementHtml::wrap($online))['mode'] === 'html-sandbox', '包装器中的内容不可提升为内联题面');
$long = '<pre>' . str_repeat(' &amp; ', 160000) . '</pre>';
expect(prepare(XmuStatementHtml::wrap($long)) === prepare($long), '长题面未能完整解包或重复转义');

$twig = new Environment(new FilesystemLoader(__DIR__ . '/../extension/templates'), ['strict_variables' => true]);
$render = static fn(array $statement): string => $twig->render('xmu/partials/statement_content.html.twig', [
    'statement' => $statement, 'cp' => ['shortname' => 'A'], 'item' => ['name' => '题名'], 'rawUrl' => '/raw',
]);
$frame = $render(prepare($cases[0]));
expect(str_contains($frame, ' sandbox ') && !str_contains($frame, '<img') && str_contains($frame, 'srcdoc="&lt;meta')
    && !str_contains($frame, 'allow-'), '题面模板未转义 srcdoc 或放宽了沙箱权限');
expect(str_contains($render(XmuProblemViewController::prepareStatement(problem('txt', '<p>原文</p>'))), '&lt;p&gt;原文&lt;/p&gt;'),
    'TXT 未按纯文本显示');
$pdf = $render(XmuProblemViewController::prepareStatement(problem('pdf', '%PDF-1.7')));
expect(str_contains($pdf, 'src="/raw"') && !str_contains($pdf, 'sandbox'), 'PDF 预览不应受限');

$kernel = new HttpKernel(new EventDispatcher(), new ControllerResolver());
$listener = new XmuStatementResponse();
$apply = static function (string $route, Response $response) use ($kernel, $listener): void {
    $request = new Request(attributes: ['_route' => $route]);
    $listener(new ResponseEvent($kernel, $request, HttpKernel::MAIN_REQUEST, $response));
};
$routes = [
    'xmu_problemset_show', 'xmu_manage_preview', 'xmu_virtual_problem', 'xmu_after_statement',
    'public_problem_statement', 'team_problem_statement', 'jury_problem_statement',
    'xmu_after_problemset', 'public_contest_problemset', 'team_contest_problemset', 'jury_contest_problemset',
    'current_contest_problemset', 'v4_contest_problemset',
];
foreach ($routes as $route) {
    foreach (['html' => $wrapped, 'txt' => '<p>原文</p>', 'pdf' => '%PDF-1.7'] as $type => $raw) {
        $response = str_ends_with($route, '_problemset')
            ? (new Contest())->setShortname('test')->setContestProblemsetType($type)
                ->setContestProblemsetContent((new ContestProblemsetContent())->setContent($raw))->getContestProblemsetStreamedResponse()
            : problem($type, $raw)->getProblemStatementStreamedResponse();
        $headers = $response->headers;
        $contentType = $headers->get('Content-Type');
        $apply($route, $response);
        expect($headers->get('Content-Security-Policy') === ($type === 'html' ? 'sandbox; ' . $policy : null),
            "$route 的 $type 响应策略有误");
        expect($type === 'pdf' || $headers->get('X-Content-Type-Options') === 'nosniff', "$route 未禁止类型嗅探");
        ob_start();
        $response->sendContent();
        expect(ob_get_clean() === $raw && $headers->get('Content-Type') === $contentType, "$route 改变了文件内容或类型");
    }
}
$page = new Response('<p>原页面</p>', headers: ['Content-Type' => 'text/html']);
$stream = problem('html', $external)->getProblemStatementStreamedResponse();
$stream->headers->set('Content-Security-Policy', "default-src 'self'");
$apply('xmu_problemset_show', $stream);
expect($stream->headers->all('content-security-policy') === ["default-src 'self'", 'sandbox; ' . $policy],
    '原有站点策略与题面沙箱必须同时生效');
$apply('xmu_problemset_show', $page);
$other = problem('html', $external)->getProblemStatementStreamedResponse();
$apply('unrelated_stream', $other);
expect(!$page->headers->has('Content-Security-Policy') && !$other->headers->has('Content-Security-Policy'),
    '普通页面或无关下载受到了题面策略影响');
echo '题面隔离通过，覆盖 ' . count($fixtures) . ' 份示例题与 ' . count($routes) . " 个原文入口。\n";
