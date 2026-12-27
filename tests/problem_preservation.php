<?php declare(strict_types=1);

// 加载预览环境 scripts/env.sh 后执行 php tests/problem_preservation.php <webapp 目录>。
use App\Entity\{Problem, ProblemAttachment, ProblemAttachmentContent};
use App\Kernel;
use App\Service\{EventLogService, ImportProblemService, XmuProblemArchive, XmuProblemEditor};
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\File\UploadedFile;

$webapp = $argv[1] ?? throw new RuntimeException('请指定 DOMserver 的 webapp 目录。');
$socket = getenv('MYSQL_UNIX_PORT') ?: throw new RuntimeException('请先加载 scripts/env.sh。');
$user = getenv('USER') ?: throw new RuntimeException('请设置 USER。');
require_once $webapp . '/config/load_db_secrets.php';
(new Dotenv())->bootEnv(WEBAPPDIR . '/.env');
$kernel = new Kernel($_ENV['APP_ENV'], false);
$kernel->boot();

// 仅复用应用的 ORM 配置。所有读写共用独立连接，同名临时表在断开连接时销毁。
$db = DriverManager::getConnection([
    'driver' => 'pdo_mysql', 'dbname' => 'domjudge', 'charset' => 'utf8mb4',
    'unix_socket' => $socket, 'user' => $user,
]);
foreach (['problem', 'problem_statement_content', 'problem_attachment', 'problem_attachment_content',
          'executable', 'testcase', 'testcase_content', 'judging_run'] as $table) {
    $db->executeStatement("CREATE TEMPORARY TABLE test_schema_$table LIKE $table");
    $db->executeStatement("CREATE TEMPORARY TABLE $table LIKE test_schema_$table");
}
$em = new EntityManager($db, $kernel->getContainer()->get('doctrine')->getManager()->getConfiguration());
$load = static function () use ($em): Problem {
    $em->clear();
    return $em->find(Problem::class, 1) ?? throw new RuntimeException('未找到测试题目。');
};
function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db->executeStatement("INSERT INTO executable (execid, type, immutable_execid) VALUES
                       ('test-run', 'run', 1), ('test-cmp', 'compare', 2)");
$db->insert('problem', [
    'probid' => 1, 'name' => '原题', 'timelimit' => 1.5, 'memlimit' => 262144, 'outputlimit' => 32768,
    'types' => Problem::TYPE_SCORING, 'special_run' => 'test-run', 'special_compare' => 'test-cmp',
    'special_compare_args' => '--strict',
]);
$problem = $load();
$em->persist((new ProblemAttachment())->setProblem($problem)->setName('note.txt')->setType('txt')
    ->setMimeType('text/plain')->setContent((new ProblemAttachmentContent())->setContent('原附件')));

// 每次保存后重新加载，避免实体缓存掩盖 orphanRemoval 误删正文。
$raw = "  第一行\n第二行\n";
XmuProblemArchive::updateStatement($problem, $raw, true, null);
$em->flush();
$problem = $load();
expect($problem->getProblemstatementType() === 'txt' && $problem->getProblemstatement() === $raw, '新增题面失败');

$original = XmuProblemArchive::composeYbtOjMarkdown(...array_values(XmuProblemArchive::extractYbtOjSections($problem)));
$problem->setName('新标题');
XmuProblemArchive::updateStatement($problem, str_replace("\n", "\r\n", $original), false, $original);
$em->flush();
$problem = $load();
expect($problem->getName() === '新标题' && $problem->getProblemstatementType() === 'txt'
    && $problem->getProblemstatement() === $raw, '仅改标题时原件被改写');

XmuProblemArchive::updateStatement($problem, '新正文', false, $original);
$em->flush();
$problem = $load();
expect($problem->getProblemstatementType() === 'html'
    && $problem->getProblemstatement() === XmuProblemArchive::renderMarkdownHtml('新正文'), '修改已有题面失败');

$snapshot = static fn() => $db->fetchAssociative(
    'SELECT p.*, s.content AS body, a.attachmentid, a.name AS filename, c.content AS attachment
       FROM problem p JOIN problem_statement_content s USING (probid)
       JOIN problem_attachment a USING (probid) JOIN problem_attachment_content c USING (attachmentid)
      WHERE p.probid = 1'
);
$settings = $snapshot();
expect($settings && $settings['attachment'] === '原附件', '缺少原附件');

$events = new class extends EventLogService {
    public int $updates = 0;
    public function __construct() {}
    public function log(string $type, mixed $dataIds, string $action, ?int $contestId = null,
                        ?string $json = null, mixed $ids = null, bool $checkEvents = true): void
    {
        expect($type === 'problem' && $dataIds === 1 && $action === self::ACTION_UPDATE, '意外的事件');
        ++$this->updates;
    }
};
$archive = new XmuProblemArchive(
    (new ReflectionClass(ImportProblemService::class))->newInstanceWithoutConstructor(), $db, $em, $events
);
$upload = static function (array $files) use ($archive, $load): void {
    $path = tempnam(sys_get_temp_dir(), 'xmu-cases-') ?: throw new RuntimeException('无法创建临时文件');
    try {
        $zip = new ZipArchive();
        expect($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, '无法创建 ZIP');
        foreach ($files as $name => $bytes) {
            expect($zip->addFromString($name, $bytes), "无法写入 $name");
        }
        expect($zip->close(), '无法保存 ZIP');
        $archive->replaceTestdata($load(), [], new UploadedFile($path, 'data.zip', test: true));
    } finally {
        unlink($path);
    }
};
$rows = static fn() => $db->fetchAllAssociative(
    'SELECT t.testcaseid, t.ranknumber, t.sample, c.input, c.output
       FROM testcase t JOIN testcase_content c USING (testcaseid)
      WHERE t.probid = 1 AND t.deleted = 0 ORDER BY t.ranknumber'
);

$files = [
    'sample/1.in' => 'S', 'sample/1.out' => 'A',
    'secret/sample01.in' => 'X', 'secret/sample01.ans' => 'B',
    'secret/z/sample/2.in' => 'Y', 'secret/z/sample/2.ans' => 'C',
];
$upload($files);
$initial = $rows();
expect(array_column($initial, 'input') === ['S', 'X', 'Y']
    && array_map('intval', array_column($initial, 'sample')) === [1, 0, 0], '正式数据被误判为样例');
$upload($files);
expect($rows() === $initial && $events->updates === 1, '原样重传不应替换测试点或发出事件');

foreach ([
    '重复输入' => $files + ['./secret/sample01.IN' => '冲突'],
    '重复答案' => $files + ['secret/sample01.out' => '冲突'],
    '跨目录配对' => ['sample/1.in' => 'S', 'secret/1.ans' => 'A'],
] as $reason => $invalid) {
    try {
        $upload($invalid);
        throw new RuntimeException("未拒绝$reason");
    } catch (DomainException) {
        expect($rows() === $initial && $events->updates === 1, "$reason 导致数据被改写");
    }
}

// 模拟原题按正式点、样例、正式点排序，再按站内导出格式分组重传。
foreach ([[1, 4], [2, 1], [4, 2]] as [$from, $to]) {
    $db->update('testcase', ['ranknumber' => $to], ['probid' => 1, 'ranknumber' => $from]);
}
$before = $rows();
$export = ['sample1.in' => 'S', 'sample1.ans' => 'A', '1.in' => 'X', '1.ans' => 'B', '2.in' => 'Y', '2.ans' => 'C'];
$upload($export);
expect($rows() === $before && $events->updates === 1, '分组重传打乱了原题顺序');

$oldId = $before[2]['testcaseid'];
$db->insert('judging_run', ['judgingid' => 1, 'testcaseid' => $oldId, 'runresult' => 'correct']);
$export['2.ans'] = 'D';
$upload($export);
$updated = $rows();
expect(count($updated) === 3 && array_slice($updated, 0, 2) === array_slice($before, 0, 2)
    && $updated[2]['testcaseid'] !== $oldId && $updated[2]['input'] === 'Y' && $updated[2]['output'] === 'D'
    && $events->updates === 2, '只改一份答案时应只替换对应测试点');

// 仅破坏实际内容，保留原校验值。重传须能修复这一点。
$db->update('testcase_content', ['input' => '损坏'], ['testcaseid' => $updated[0]['testcaseid']]);
$upload($export);
$repaired = $rows();
expect(array_slice($repaired, 1) === array_slice($updated, 1) && $repaired[0]['input'] === 'X'
    && $repaired[0]['output'] === 'B' && $events->updates === 3, '重传未能单独修复损坏的测试点');
expect((bool)$db->fetchOne(
    'SELECT 1 FROM judging_run r JOIN testcase t USING (testcaseid) JOIN testcase_content c USING (testcaseid)
      WHERE r.judgingid = 1 AND t.testcaseid = ? AND t.deleted = 1 AND t.probid IS NULL AND c.input = ? AND c.output = ?',
    [$oldId, 'Y', 'C']
), '旧试判无法追溯原测试数据');
expect($snapshot() === $settings, '替换测试数据改变了题目配置、题面或附件');

// 公开样例关联后只同步预留区域。正文里的 Markdown、旧表格以及附件均不用于猜测样例。
$sections = ['description' => '矩形的面积', 'input_format' => '长和宽。', 'output_format' => '输出面积。',
    'example' => '这组样例的长为 2。', 'limit_and_hint' => '均为正整数。'];
$markdown = XmuProblemEditor::markdown($sections);
$pairs = [["2 3\n", "6\n"], ["4 5\r\n", '20']];
$html = XmuProblemArchive::renderMarkdownHtml($markdown, $pairs, true);
expect(substr_count($html, '<h2>样例</h2>') === 1 && strpos($html, '<table>') < strpos($html, '数据范围与提示'),
    '样例位置或标题不正确');
expect(XmuProblemArchive::syncSamples($html, $pairs) === $html, '相同样例重复写入改变了题面');
expect(XmuProblemArchive::syncSamples($settings['body'], $pairs) === $settings['body'], '手写题面被无故关联');
expect(str_contains(XmuProblemArchive::syncSamples($html, [['<x>', '&']]), '&lt;x&gt;'), '公开样例未转义');
foreach (['```' => '代码', '$$' => '公式'] as $fence => $name) {
    try {
        XmuProblemEditor::markdown(['example' => $fence . "\n1 2"] + $sections);
        throw new RuntimeException("未拒绝未闭合的{$name}块");
    } catch (DomainException $e) {
        expect(str_contains($e->getMessage(), '样例说明') && str_contains($e->getMessage(), $name), '未准确指出缺失的结束标记');
    }
}
$old = [['input' => "2 3\n", 'output' => "6\n"], ['input' => "4 5\r\n", 'output' => '20']];
$moved = XmuProblemEditor::pairs(['samples' => [['input' => "4 5\n", 'output' => '20']]], $old);
expect($moved === [$pairs[1]], '删除前一组改坏了保留的样例原始字节');
try {
    XmuProblemEditor::pairs(['samples' => [['input' => "4\t5", 'output' => '123'], $old[1]]], $old);
    throw new RuntimeException('允许前一组改为与后一组相同的输入');
} catch (DomainException $e) {
    expect(str_contains($e->getMessage(), '重复'), '重复检查应指出冲突');
}
$problem = $load();
$problem->getProblemStatementContent()->setContent($html);
$db->transactional(static fn() => $archive->replaceSamples($problem, $pairs));
expect(XmuProblemArchive::extractYbtOjSections($load()) === $sections, '自动生成的样例混入手写说明');
$ids = static fn() => array_column(array_filter($rows(), static fn(array $r) => !$r['sample']), 'testcaseid');
$originalIds = array_column(array_filter($repaired, static fn(array $r) => !$r['sample']), 'testcaseid');
expect($ids() === $originalIds, '编辑公开样例重建了正式点');
$problem = $load();
$problem->getProblemStatementContent()->setContent(XmuProblemArchive::syncSamples($html, []));
$db->transactional(static fn() => $archive->replaceSamples($problem, []));
expect($ids() === $originalIds && array_column($rows(), 'ranknumber') === [1, 2], '清空样例后原正式点或序号错误');
$upload(['sample1.in' => '3 3', 'sample1.ans' => '9', '1.in' => 'secret-only', '1.ans' => '0']);
$body = $load()->getProblemstatement();
expect(str_contains($body, '3 3') && !str_contains($body, 'secret-only')
    && XmuProblemArchive::extractYbtOjSections($load()) === $sections, '上传数据未正确同步题面或暴露了正式数据');
expect($snapshot()['attachment'] === '原附件', '同步样例丢失原附件');
echo "题面和测试数据保留检查通过。\n";
