<?php declare(strict_types=1);

// 加载预览环境 scripts/env.sh 后执行 php tests/problem_preservation.php <webapp 目录>。
use App\Command\XmuAssistCommand;
use App\Entity\{Problem, ProblemAttachment, ProblemAttachmentContent};
use App\Kernel;
use App\Service\{ConfigurationService, EventLogService, ImportProblemService, XmuAssistJobs, XmuBuildFiles, XmuBuildJobs,
    XmuBuildSandbox, XmuPrivateSubmissions,
    XmuPractice, XmuProblemAccess, XmuProblemArchive, XmuProblemEditor, XmuProblemReview, XmuReviewEvidence, XmuReviewStatement, XmuStatementLint};
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\InputBag;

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
foreach (['user', 'userrole', 'role', 'team', 'team_category', 'problem', 'problem_statement_content', 'problem_attachment', 'problem_attachment_content',
          'executable', 'executable_file', 'testcase', 'testcase_content', 'judging_run', 'contest', 'contestproblem', 'submission',
          'xmu_problem_author', 'xmu_problem_deleted', 'xmu_contest_author', 'xmu_rated_contest', 'xmu_problem_build', 'xmu_problem_assist',
          'contestteamcategory', 'xmu_history_submission', 'xmu_virtual_participation', 'xmu_roster', 'xmu_contest_registration',
          'xmu_person', 'xmu_upsolve', 'xmu_history_player', 'language', 'problemlanguage', 'xmu_private_submission'] as $table) {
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
), '旧验题无法追溯原测试数据');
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
$sameText = [['input' => "1\n", 'output' => "2\n"], ['input' => "1\r\n", 'output' => "2\r\n"]];
$kept = XmuProblemEditor::pairs(['samples' => [['origin' => '1'] + $sameText[0]]], $sameText);
expect($kept === [array_values($sameText[1])], '浏览器中相同的旧样例应保留未删除那组的原始换行');
$matching = [['input' => '1', 'output' => "ok\n"], ['input' => "2\r\n", 'output' => "ok\r\n"]];
$moved = XmuProblemEditor::pairs(['samples' => [['origin' => '1'] + $matching[0]]], $matching);
expect($moved === [["1\n", "ok\r\n"]], '编辑后的样例与已删除组内容相同，不应复用已删除组的字节');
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
$sampleIds = static fn() => array_column(array_filter($rows(), static fn(array $r) => $r['sample']), 'testcaseid');
// 在临时事务里填满整题额度，后续仍用原样例和原正式点。
$db->beginTransaction();
try {
    $archive->appendCases($load(), array_map(static fn(int $n) => [(string)$n, 'y'], range(1, 252)), false);
    $sameCount = [['a', 'b'], $pairs[1]];
    $archive->replaceSamples($load(), $sameCount);
    $full = $rows();
    expect(count($full) === 256 && array_column(array_filter($full, static fn(array $r) => $r['sample']), 'input')
        === ['a', $pairs[1][0]], '达到上限后无法原位替换样例');
    try {
        $archive->replaceSamples($load(), [...$sameCount, ['c', 'd']]);
        throw new RuntimeException('允许通过编辑样例突破 256 组上限');
    } catch (DomainException $e) {
        expect(str_contains($e->getMessage(), '256 组') && $rows() === $full, '超限时原样例或正式点被改写');
    }
    // 用实际正式点总量计算剩余额度，不分配 256 MiB 的字符串。
    $capacity = XmuProblemArchive::MAX_TOTAL_BYTES;
    foreach ($full as $case) {
        if (!$case['sample']) {
            $capacity -= strlen($case['input']) + strlen($case['output']);
        }
    }
    $limits = (new ReflectionMethod(XmuProblemArchive::class, 'checkCaseLimits'))->getClosure($archive);
    $limits($load(), count($sameCount), $capacity, true);
    try {
        $limits($load(), count($sameCount), $capacity + 1, true);
        throw new RuntimeException('允许替换样例时超出整题上限一个字节');
    } catch (DomainException $e) {
        expect(str_contains($e->getMessage(), '256 MiB') && $rows() === $full, '样例总量校验错误');
    }
    $db->insert('testcase', ['probid' => 1, 'ranknumber' => 257, 'sample' => 0,
        'md5sum_input' => md5('z'), 'md5sum_output' => md5('z')]);
    $db->insert('testcase_content', ['testcaseid' => $db->lastInsertId(), 'input' => 'z', 'output' => 'z']);
    $archive->replaceSamples($load(), $sameCount);
    $archive->replaceSamples($load(), [$pairs[1]]);
    expect(count($rows()) === 256 && count($sampleIds()) === 1, '存量超限时不能保留或减少样例');
} finally {
    $db->rollBack();
}
$keep = $sampleIds()[1];
$problem = $load();
$db->transactional(static fn() => $archive->replaceSamples($problem, [$pairs[1]]));
expect($sampleIds() === [$keep] && $ids() === $originalIds, '去掉第一组后，后续样例或正式点被重建');
$problem = $load();
$problem->getProblemStatementContent()->setContent(XmuProblemArchive::syncSamples($html, []));
$db->transactional(static fn() => $archive->replaceSamples($problem, []));
expect($ids() === $originalIds && array_column($rows(), 'ranknumber') === [1, 2], '清空样例后原正式点或序号错误');
$upload(['sample1.in' => '3 3', 'sample1.ans' => '9', '1.in' => 'secret-only', '1.ans' => '0']);
$body = $load()->getProblemstatement();
expect(str_contains($body, '3 3') && !str_contains($body, 'secret-only')
    && XmuProblemArchive::extractYbtOjSections($load()) === $sections, '上传数据未正确同步题面或暴露了正式数据');
expect($snapshot()['attachment'] === '原附件', '同步样例丢失原附件');

// 旧版题面有可能同时含手写样例、自动追加的表格和真实样例文件。按新版表单完整预览并保存。
$config = $kernel->getContainer()->get(ConfigurationService::class);
$files = new XmuBuildFiles($db, $config);
$practice = (new ReflectionClass(XmuPractice::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(XmuPractice::class, 'em'))->setValue($practice, $em);
$access = new XmuProblemAccess($db, random_bytes(32), $practice);
$jobs = new XmuBuildJobs($db, $files, $archive, $access);
$editor = new XmuProblemEditor($db, $config, $archive, $jobs);
$legacy = XmuProblemEditor::submitted(new InputBag([
    'samples_form' => '1', 'sample_input' => ["4 5\n"], 'sample_output' => ['20'],
]), $editor->fields());
expect(XmuProblemEditor::pairs($legacy, $old) === [$pairs[1]], '旧表单没有原组编号时仍须匹配整对内容');
$formFor = static function (array $fields): InputBag {
    $data = array_intersect_key($fields, array_flip(['title', 'revision', 'description', 'input_format', 'output_format', 'limit_and_hint']));
    if ($fields['samplesEditable']) {
        $data += ['samples_form' => '1', 'sample_input' => array_column($fields['samples'], 'input'),
            'sample_output' => array_column($fields['samples'], 'output')];
    }
    return new InputBag($data);
};
$saveForm = static function (Problem $problem, array $original, InputBag $form, bool $canApply = true) use ($editor, $em, $db): void {
    $db->transactional(static function () use ($problem, $original, $form, $canApply, $editor, $em): void {
        $editor->save($problem, 7, $original, XmuProblemEditor::submitted($form, $original),
            $form->getString('samples_form') === '1', $canApply);
        $em->flush();
    });
};
$handwritten = "#### 样例输入 1\n\n```\n3 3\n```\n\n#### 样例输出 1\n\n```\n9\n```";
// 旧标签页可能尚未保存新题。即使时限校验失败，重提时也能从现有控件取回样例与新写的说明。
$legacyInput = new InputBag([
    'title' => '旧版新题', 'time_limit' => '1', 'description' => '矩形的面积',
    'example' => str_replace("\n", "\r\n", "$handwritten\n\n请注意单位。"),
    'samples_form' => '1', 'sample_input' => [''], 'sample_output' => [''],
]);
$pending = XmuProblemEditor::submitted($legacyInput, $editor->fields());
try {
    XmuProblemEditor::limits($pending);
    throw new RuntimeException('时限校验未触发');
} catch (DomainException $e) {
    expect(str_contains($e->getMessage(), '时间限制'), '旧版表单应只报告时限错误');
}
$retried = XmuProblemEditor::submitted($formFor($pending), $editor->fields());
expect(XmuProblemEditor::pairs($retried) === [["3 3\n", "9\n"]]
    && substr_count(XmuProblemEditor::markdown($retried), '请注意单位。') === 1, '新版新建表单不能重提旧样例和说明');

$scripts = '从 $2^n$ 个集合中取出 $a_i^2$，另有 $$b_j$$。' . "\r\n$$\r\nx^5\r\n$$";
$grouped = '从 $2^{n}$ 个集合中取出 $a_{i}^{2}$，另有 $$b_{j}$$。' . "\r\n$$\r\nx^{5}\r\n$$";
$unchanged = <<<'MD'
正文 x^n、\$x_i\$、`$a_k$` 和 $2^10 + 2^-1 + 2^1.5 + x_ab + y^{i} + z_{k} + x^{a_i} + \text{item_n} + a\_b + x\^n$。
```text
$2^n$
```
### 样例说明
$a_i$
MD;
expect(XmuReviewStatement::normalizeScripts($scripts) === $grouped
    && XmuReviewStatement::normalizeScripts($grouped) === $grouped
    && XmuReviewStatement::normalizeScripts($unchanged) === $unchanged, 'AI 候选题面的公式上下标分组错误');

// 未关联的旧版手写样例须按原位置和原格式保留，审阅候选时不提前迁移题面。
$reviewFields = ['example' => "$handwritten\n\n这是正方形。"] + $sections;
$reviewBody = XmuProblemArchive::renderMarkdownHtml(XmuProblemEditor::markdown($reviewFields));
$problem = $load();
$problem->getProblemStatementContent()->setContent($reviewBody);
$original = $editor->fields($problem);
$editable = XmuReviewStatement::editable($problem, $original, true);
expect($original['extractedSamples'] && $editable && $editable['example'] === $reviewFields['example']
    && $editable['limit_and_hint'] === $sections['limit_and_hint'] && $editable['savedSamples'] === $original['savedSamples'],
    'AI 读入旧题时丢失样例或把说明并入可修改的字段');
$clarify = ['description' => '求矩形的面积。'];
expect(XmuReviewStatement::render($problem, $editable, $clarify) === str_replace($sections['description'], $clarify['description'], $reviewBody)
    && $problem->getProblemstatement() === $reviewBody, '审阅旧题时改动了原文、样例或关联状态');
expect(!XmuReviewStatement::editable($problem, $original, false)
    && !XmuReviewStatement::editable($problem, $editor->fields($problem, false), true), '只读题面允许 AI 写入');
$code = "\n\n~~~text\n1 2 3\n~~~";
$withBlock = ['description' => "原文。$code"] + $editable;
expect(str_contains(XmuReviewStatement::render($problem, $withBlock, ['description' => "新文字。$code"]), '1 2 3'),
    '正文修订不应破坏完整代码块');
foreach (['新文字。', '原文。' . str_replace('1 2 3', '2 3', $code)] as $changed) {
    try {
        XmuReviewStatement::render($problem, $withBlock, ['description' => $changed]);
        throw new RuntimeException('允许 AI 删除或篡改题面代码块');
    } catch (DomainException) {
    }
}
foreach ([['example' => '新样例'], ['description' => "题目\n\n## 样例"], ['input_format' => "#### 样例输入 1\n\n3 4"]] as $invalid) {
    try {
        XmuReviewStatement::render($problem, $editable, $invalid);
        throw new RuntimeException('AI 修改了样例或加入额外分栏');
    } catch (DomainException) {
    }
}
$linkedBody = XmuProblemArchive::renderMarkdownHtml($markdown, [['3 3', '9']], true);
$problem->getProblemStatementContent()->setContent($linkedBody);
$editable = XmuReviewStatement::editable($problem, $editor->fields($problem), true);
expect($editable && XmuReviewStatement::render($problem, $editable, $clarify)
    === str_replace($sections['description'], $clarify['description'], $linkedBody), 'AI 修改关联题面时改变了原样例或说明');

$legacy = "矩形的面积\n\n## 样例\n\n$handwritten\n\n这是正方形。\n\n## 数据范围与提示\n\n原始提示。";
$problem = $load();
$problem->getProblemStatementContent()->setContent(XmuProblemArchive::renderMarkdownHtml($legacy, [['3 3', '9']]));
$em->flush();
$problem = $load();
$before = $rows();
$fields = $editor->fields($problem);
expect($fields['samples'] === [['input' => '3 3', 'output' => '9']] && $fields['samplesNotice'] === '', '旧样例未直接带入');
expect(!XmuReviewStatement::editable($problem, $fields, true), '允许 AI 重建不能无损还原的旧题面');
$form = $formFor($fields);
$preview = $editor->preview($form, $problem, true);
expect(substr_count($preview, '3 3') === 1 && str_contains($preview, '这是正方形。') && str_contains($preview, '原始提示。'),
    '预览重复展示样例或丢失说明');
$saveForm($problem, $fields, $form);
$problem = $load();
expect(XmuProblemArchive::linkedSamples($problem) && $rows() === $before && substr_count($problem->getProblemstatement(), '3 3') === 1
    && str_contains($problem->getProblemstatement(), '这是正方形。'), '关联已有样例时重复展示、重写了数据或丢失说明');
$again = $editor->fields($problem);
expect($again['samples'] === $fields['samples'] && $again['limit_and_hint'] === $fields['limit_and_hint'], '重复编辑导致样例说明不断变化');
$edited = XmuProblemEditor::submitted(new InputBag([
    'title' => $again['title'], 'revision' => $again['revision'], 'limit_and_hint' => '原始提示。',
    'example' => "$handwritten\n\n这是正方形。\n\n请注意单位。",
]), $again);
$preview = $editor->preview($formFor($edited), $problem, true);
expect(substr_count($preview, '3 3') === 1 && substr_count($preview, '请注意单位。') === 1
    && substr_count($preview, '这是正方形。') === 1, '从旧版表单重提编辑时丢失说明或重复显示样例');

// 匹配输入还不够。不同答案、编号错误和不完整的手写段落仍应可以修改。
$different = str_replace("\n9\n", "\n另一个答案\n", $handwritten);
$unpaired = str_replace('样例输出 1', '样例输出 2', $handwritten);
$problem->getProblemStatementContent()->setContent(XmuProblemArchive::renderMarkdownHtml(
    "其他内容\n\n## 样例\n\n$handwritten\n\n$different\n\n$unpaired\n\n#### 样例输入 3\n\n```\n单独输入\n```",
    [['3 3', '9']], true));
$em->flush();
$problem = $load();
$fields = $editor->fields($problem);
expect(str_contains($fields['limit_and_hint'], '另一个答案') && str_contains($fields['limit_and_hint'], '样例输出 2')
    && str_contains($fields['limit_and_hint'], '单独输入'), '未匹配的手写内容丢失');
$form = $formFor($fields);
$form->set('description', '修改正文');
$saveForm($problem, $fields, $form);
$problem = $load();
expect($rows() === $before && substr_count($problem->getProblemstatement(), '3 3') === 3
    && str_contains($problem->getProblemstatement(), '另一个答案'), '关联后的题目保留了重复样例或清除了独有样例');

// 已锁定题目的公开样例只供查看，无论是否伪造结构化表单都不能改写文件。
$fields = $editor->fields($problem, false);
expect(!$fields['samplesEditable'] && $fields['samples'] === [['input' => '3 3', 'output' => '9']], '锁定后不能只读查看公开样例');
$form = $formFor($fields);
$form->set('title', '只改标题');
$body = $problem->getProblemstatement();
$saveForm($problem, $fields, $form, false);
expect($rows() === $before && $load()->getProblemstatement() === $body, '仅修改已锁定题目的标题改动了正文或样例');
$form->set('samples_form', '1');
try {
    XmuProblemEditor::submitted($form, $fields);
    throw new RuntimeException('接受了锁定题目的样例变更');
} catch (DomainException $e) {
    expect(str_contains($e->getMessage(), '不能修改公开样例'), '锁定时未给出明确提示');
}

// 仅修改 TXT 题目标题时，自动带入的样例不应把原文件变为 HTML。
$problem = $load();
XmuProblemArchive::updateStatement($problem, $raw, true, null);
$em->flush();
$problem = $load();
$fields = $editor->fields($problem);
$form = $formFor($fields);
$form->set('title', '纯文本标题');
$saveForm($problem, $fields, $form);
expect($load()->getProblemstatement() === $raw && $rows() === $before, '原样提交公开样例导致 TXT 原件或数据变化');

// 导入的原件也能在编辑页维护样例。只改输出时，不给已有输入文件补换行。
foreach (['txt' => $raw, 'pdf' => "%PDF-1.4\n\x00原件", 'html' => '<iframe sandbox srcdoc="原件"></iframe>'] as $type => $source) {
    $problem = $load();
    $problem->setProblemstatementType($type);
    $problem->getProblemStatementContent()->setContent($source);
    $em->flush();
    $fields = $editor->fields($problem);
    expect($fields['samplesEditable'] && $fields['samplesNotice'] === '' && count($fields['samples']) === 1,
        "$type 题面未带入公开样例");
    $form = $formFor($fields);
    $form->set('sample_output', [$type]);
    expect(str_contains($editor->preview($form, $problem, true), "<pre>$type\n</pre>"), "$type 预览未显示修改后的样例");
    $saveForm($problem, $fields, $form);
    $problem = $load();
    expect($problem->getProblemstatementType() === $type && $problem->getProblemstatement() === $source
        && $rows()[0]['input'] === '3 3' && $rows()[0]['output'] === "$type\n", "$type 原件或未编辑的输入已改变");
}

$prefix = '<!doctype html><html><head><title>旧题</title></head><body><main>'
    . '<h2>题目描述</h2><p>原公式 <math><mi>x</mi></math>。</p><h2>输出格式</h2><p>一个数。</p>';
$suffix = '<p>本例取正数。</p><h2>数据范围</h2><p>只有整数。</p></main></body></html>';
$table = '<h2>样例</h2><table><thead><tr><th>样例输入 01</th><th>样例输出 01</th></tr></thead>'
    . '<tbody><tr><td><pre>3 3</pre></td><td><pre>9</pre></td></tr></tbody></table>';
$upload(['sample1.in' => '3 3', 'sample1.ans' => "9 \n", '1.in' => 'secret-only', '1.ans' => '0']);
$problem = $load();
$problem->getProblemStatementContent()->setContent($prefix . $table . $suffix);
$em->flush();
$prior = $rows();
$fields = $editor->fields($problem);
expect($fields['samples'] === [['input' => '3 3', 'output' => "9 \n"]]
    && !str_contains($fields['limit_and_hint'], '样例输入') && str_contains($fields['limit_and_hint'], '本例取正数。'),
    '导入题面重复样例、丢失解释或改写样例空格');
$form = $formFor($fields);
$form->set('title', '旧题新标题');
$saveForm($problem, $fields, $form);
$problem = $load();
expect($problem->getProblemstatement() === $prefix . $table . $suffix && $rows() === $prior,
    '只修改导入题的标题时改动了原题面或文件');
$fields = $editor->fields($problem, false);
$form = $formFor($fields);
$form->set('description', '修改题面正文。');
$saveForm($problem, $fields, $form, false);
$problem = $load();
expect($rows() === $prior && substr_count($problem->getProblemstatement(), '3 3') === 1,
    '样例只读时编辑正文丢失样例或改写文件');
$problem->getProblemStatementContent()->setContent($prefix . $table . $suffix);
$em->flush();
$fields = $editor->fields($problem);
$form = $formFor($fields);
$form->set('sample_output', ['<10>']);
$saveForm($problem, $fields, $form);
$body = $load()->getProblemstatement();
expect(str_starts_with($body, $prefix) && str_ends_with($body, $suffix) && substr_count($body, '<table>') === 1
    && str_contains($body, '&lt;10&gt;') && $rows()[1] === $prior[1], '编辑旧题样例破坏原公式、说明或正式点');
$problem = $load();
$problem->getProblemStatementContent()->setContent(str_replace('<pre>9</pre>', '<pre>&lt;10&gt;</pre>', $prefix . $table . $suffix));
$em->flush();
$db->transactional(static function () use ($editor, $archive, $problem): void {
    $changed = $editor->dataStatement($problem, 'delete', [], [1]);
    expect($changed !== null, '未识别带解释的旧样例表');
    $problem->getProblemStatementContent()->setContent($changed);
    $archive->removeCases($problem, [1]);
});
$problem = $load();
$fields = $editor->fields($problem);
expect(!$fields['samples'] && str_contains($problem->getProblemstatement(), '本例取正数。')
    && !str_contains($problem->getProblemstatement(), '<table>'), '删除后复活了原样例或清空了解释');
$form = $formFor($fields);
$form->set('title', '删空后改标题');
$saveForm($problem, $fields, $form);
expect(count($rows()) === 1 && $rows()[0]['testcaseid'] === $prior[1]['testcaseid'], '重新保存后恢复已删除的样例');

// 没有样例文件时，确切的输入输出对自动回填，保存前不写入。中间穿插的说明、其他代码、原正式点原样保留。
$problem = $load();
$db->transactional(static fn() => $archive->replaceSamples($problem, []));
$idsBefore = $ids();
$another = "## 样例输入 #2\n\n```\n  5 6\n7\n```\n\n## 样例输出 #2\n\n```\n30\n```";
XmuProblemArchive::updateStatement($problem,
    "题目\n\n## 样例\n\n$handwritten\n\n说明甲\n\n```\n独立代码\n```\n\n$another\n\n说明乙", false, null);
$em->flush();
$problem = $load();
$fields = $editor->fields($problem);
expect($fields['samples'] === [['input' => '3 3', 'output' => '9'], ['input' => "  5 6\n7", 'output' => '30']],
    '未准确提取连续、有编号的手写样例');
$form = $formFor($fields);
$preview = $editor->preview($form, $problem, true);
expect(substr_count($preview, '<table>') === 2 && str_contains($preview, '说明甲') && str_contains($preview, '说明乙')
    && str_contains($preview, '独立代码') && count($rows()) === count($idsBefore), '预览未保留说明或提前修改了数据');
$saveForm($problem, $fields, $form);
$problem = $load();
expect($ids() === $idsBefore && array_column(array_filter($rows(), static fn(array $r) => $r['sample']), 'input')
    === ["3 3\n", "  5 6\n7\n"] && substr_count($problem->getProblemstatement(), '<table>') === 2,
    '手写样例未保存为真实样例文件或影响了正式点');

// 旧编辑器中另外写过的样例与实际文件不一致。删掉最后一组时保留原说明，不能把说明变成新文件。
XmuProblemArchive::updateStatement($problem, "题目\n\n## 样例\n\n$handwritten\n\n$different", false, null);
$em->flush();
$problem = $load();
$sampleRanks = array_column(array_filter($rows(), static fn(array $r) => $r['sample']), 'ranknumber');
$db->transactional(static function () use ($editor, $archive, $problem, $sampleRanks): void {
    expect($editor->hasSampleTemplate($problem), '旧版在线题面未提示将同步公开样例');
    $problem->getProblemStatementContent()->setContent($editor->dataStatement($problem, 'delete', [], $sampleRanks));
    $archive->removeCases($problem, $sampleRanks);
});
$fields = $editor->fields($load());
expect(!$fields['samples'] && substr_count($fields['limit_and_hint'], '3 3') === 1
    && str_contains($fields['limit_and_hint'], '另一个答案'), '数据页删除后恢复了文件或丢失了原有的不同答案');
$added = $editor->dataStatement($load(), 'append', [['7 8', '56']]);
expect(substr_count($added, '<table>') === 1 && str_contains($added, '另一个答案')
    && str_contains($added, '7 8'), '再次追加样例时丢失手写说明');

// 编辑器不能将同一个输入的两个不同答案静默合并。
$problem = $load();
XmuProblemArchive::updateStatement($problem, "题目\n\n## 样例\n\n$handwritten\n\n$different", false, null);
$em->flush();
$fields = $editor->fields($load());
expect(!$fields['samples'] && substr_count($fields['limit_and_hint'], '3 3') === 2
    && str_contains($fields['limit_and_hint'], '另一个答案'), '答案冲突时未保留手写的两份内容');

// 从确认到提交期间，新增或移除配题、锁定比赛、产生验题提交都必须重新核对。
$db->insert('xmu_problem_author', ['probid' => 1, 'userid' => 7]);
$db->executeStatement("INSERT INTO contest (cid, name, shortname, activatetime, starttime, endtime, activatetime_string,
    starttime_string, endtime_string, enabled) VALUES
    (1, '甲场', 'draft-a', 1, 2, 3, '-1:00:00', '2026-01-01', '+5:00:00', 0),
    (2, '乙场', 'draft-b', 1, 2, 3, '-1:00:00', '2026-01-02', '+5:00:00', 0)");
$db->executeStatement('INSERT INTO xmu_contest_author (cid, userid) VALUES (1, 8), (2, 8)');
$db->executeStatement("INSERT INTO contestproblem (cid, probid, shortname, lazy_eval_results) VALUES (1, 1, 'K', 0)");
$one = $access->impact(1, false);
expect(!$access->permissions(1, 7, false, true)[1] && !$access->permissions(1, 9, true)[1]
    && $access->permissions(1, 7, true, true)[1] && $access->permissions(1, 7, true, true)[4],
    '已配题的草稿比赛仅允许本人登录的管理员从题库移除题目');
$db->executeStatement("INSERT INTO contestproblem (cid, probid, shortname, lazy_eval_results) VALUES (2, 1, 'A', 0)");
$both = $access->impact(1, false);
expect($both['count'] === 2 && !$both['names'] && $access->impact(1, true)['names'] === ['甲场', '乙场'],
    '关联比赛的数量或名称可见范围错误');
$checkImpact = static function (array $seen, bool $ok) use ($access, $db): void {
    $current = $access->contests(1);
    try {
        $db->transactional(static fn() => $access->lockForApply(1, $current, $seen['token']));
        expect($ok, '未拒绝过期的比赛影响范围');
    } catch (DomainException $e) {
        expect(!$ok && str_contains($e->getMessage(), '重新核对'), '不应拒绝已核对的范围');
    }
};
$checkImpact($one, false);
$checkImpact($both, true);
$db->update('contest', ['is_locked' => 1], ['cid' => 1]);
$checkImpact($both, false);
expect(!$access->permissions(1, 7, false)[0] && $access->impact(1, true)['locked'], '比赛锁定后仍能修改题目');
[, $canRemove, $canApply, , $removeOnly] = $access->permissions(1, 7, true, true);
expect($canRemove && $removeOnly && !$canApply, '锁题后管理员应能仅从题库移除，不能应用数据');
$db->update('contest', ['is_locked' => 0], ['cid' => 1]);
$db->delete('contestproblem', ['cid' => 2, 'probid' => 1]);
$checkImpact($both, false);
$checkImpact($one, true);
expect($access->permissions(1, 7, false)[2], '未验题的私有题无法应用数据');
$db->executeStatement("INSERT INTO submission (submitid, cid, probid, langid, source, expected_results, submittime)
    VALUES (1, 1, 1, 'cpp', 'problem import', '[\"CORRECT\"]', UNIX_TIMESTAMP())");
$checkImpact($one, false);
[$edit, , $apply, $reason] = $access->permissions(1, 7, false);
expect(!$edit && !$apply && str_contains($reason, '提交') && $access->permissions(1, 9, false)[3] === null,
    '已有验题记录时应锁定个人作者且仅向有权限者解释原因');
expect($access->permissions(1, 8, true)[0] && !$access->permissions(1, 8, true)[2], '评委权限与应用验题权限混淆');
$db->executeStatement('UPDATE xmu_contest_author SET published_at = NOW() WHERE cid = 1');
expect(str_contains($access->permissions(1, 7, false)[3], '发布'), '已发布的比赛未显示锁定原因');

// 已锁定的题目只能取回指定用户自己保存的程序，不能混入其他用户的程序、参数、报告或数据。
foreach ([7, 8] as $author) {
    $draft = ['solution' => ['lang' => 'cpp23', 'code' => "solution-$author"],
        'generator' => ['lang' => 'py3', 'code' => ''], 'validator' => ['lang' => 'py3', 'code' => "validator-$author"],
        'trials' => [['lang' => 'py3', 'code' => "trial-$author", 'expected' => 'wa']],
        'manual' => [['input' => 'private-data']], 'seeds' => 'private-parameters'];
    $db->insert('xmu_problem_build', ['probid' => 1, 'userid' => $author, 'state' => 'applied', 'version' => 1,
        'fingerprint' => str_repeat('0', 64), 'draft' => json_encode($draft), 'report' => 'private-report', 'message' => '']);
}
$mine = $jobs->programs(1, 7);
expect(array_column($mine, 'code') === ['solution-7', 'validator-7', 'trial-7']
    && $mine['solution']['language'] === 'C++23' && $mine['trial-1']['filename'] === 'trial-1.py'
    && !str_contains(serialize($mine), 'private-') && $jobs->programs(1, 9) === [], '交接后源文件的用户范围或内容错误');

// 旧模型可以改写对拍程序。升级后所有旧建议都需要重新检查。
$assist = new XmuAssistJobs($db, $em, $access, $editor, $files, $jobs);
$db->insert('problem', ['probid' => 2, 'name' => '面积', 'timelimit' => 1, 'types' => 1, 'problemstatement_type' => 'html']);
$db->insert('problem_statement_content', ['probid' => 2, 'content' => $reviewBody]);
$change = ['label' => '题目描述', 'before' => $sections['description'], 'after' => '正方形的面积为 $a^2$。',
    'reason' => '明确计算方法。', 'prose' => true];
$oldReport = ['passed' => false, 'canEdit' => true, 'statement' => true, 'questions' => [], 'changes' => [$change],
    'checks' => ['题面检查有 1 项提醒', '复测通过，1 组样例、1 个正式点'], 'lint' => [XmuStatementLint::UNBRACED_SCRIPT]];
$program = ['lang' => 'py3', 'code' => ''];
$db->insert('xmu_problem_assist', ['probid' => 2, 'userid' => 7, 'version' => 0, 'request_id' => str_repeat('a', 32),
    'state' => 'ready', 'fingerprint' => $files->snapshot(2)['fingerprint'], 'impact' => $access->impact(2, false)['token'],
    'draft' => XmuAssistJobs::encode(['keep' => 'all', 'seeds' => '', 'manual' => [], 'trials' => [],
        'solution' => ['code' => 'print(int(input())**2)'] + $program, 'generator' => $program, 'validator' => $program]),
    'message' => '', 'review' => XmuAssistJobs::encode($oldReport)]);
$status = $assist->status(2, 7);
$restored = $status['review'];
expect($status['stale'] && !$restored['approval'] && !$restored['canRevise'] && !isset($restored['candidate'])
    && $restored['changes'] === $oldReport['changes']
    && $db->fetchOne('SELECT content FROM problem_statement_content WHERE probid = 2') === $reviewBody
    && $db->fetchOne('SELECT review FROM xmu_problem_assist WHERE probid = 2') === XmuAssistJobs::encode($oldReport),
    '旧版报告仍可采纳，或核对时发生写入');
foreach ([['checks' => ['复测未通过']], ['questions' => [['question' => '请确认。']]],
          ['changes' => [$change, ['prose' => false] + $change]], ['changes' => [['after' => '面积为 $a^10$。'] + $change]]] as $blocked) {
    $db->update('xmu_problem_assist', ['review' => XmuAssistJobs::encode($blocked + $oldReport)], ['probid' => 2]);
    expect(empty($assist->status(2, 7)['review']['approval']), '不能恢复未通过复测、含待确认项、混合修改或未修正的建议');
}
// 本机拒收后只能经本人确认重新开始，不能采纳、修复或带回被拒回复。
$rejected = ['policy' => XmuProblemReview::POLICY, 'passed' => false, 'trialPassed' => false, 'statement' => false,
    'canEdit' => false, 'questions' => [], 'changes' => [], 'checks' => [], 'confirmations' => [], 'repair' => [],
    'evidence' => 'none', 'missing' => '', 'pauseReason' => XmuProblemReview::PRIVACY_REJECTED,
    'comparison' => ['mode' => 'uncertain', 'reason' => XmuProblemReview::PRIVACY_REJECTED]];
$db->update('xmu_problem_assist', ['review' => XmuAssistJobs::encode($rejected)], ['probid' => 2]);
$status = $assist->status(2, 7);
expect(!$status['stale'] && $status['review']['canRetry'] === true && !$status['review']['approval']
    && !$status['review']['canRevise'] && !$status['review']['canRepair'] && !isset($status['original'])
    && $db->fetchOne('SELECT review FROM xmu_problem_assist WHERE probid = 2') === XmuAssistJobs::encode($rejected),
    '隐私拒收后缺少重新验题入口，或状态查询改变了建议');
foreach ([['comparison' => ['mode' => 'uncertain', 'reason' => '输出要求不明确。']], ['changes' => [$change]],
          ['questions' => [['question' => '请确认。']]], ['trialPassed' => true], ['repair' => ['source' => 'validator']],
          ['missing' => '缺少标程。'], ['candidate' => []], ['policy' => 3]] as $other) {
    $db->update('xmu_problem_assist', ['review' => XmuAssistJobs::encode($other + $rejected)], ['probid' => 2]);
    expect(empty($assist->status(2, 7)['review']['canRetry']), '将其他建议误判为本机拒收');
}
$db->update('xmu_problem_assist', ['review' => XmuAssistJobs::encode($rejected), 'version' => 1], ['probid' => 2]);
$status = $assist->status(2, 7);
expect($status['stale'] && empty($status['review']['canRetry']), '过期的隐私拒收仍显示重新验题入口');
$db->update('xmu_problem_assist', ['review' => XmuAssistJobs::encode($oldReport), 'version' => 0], ['probid' => 2]);

$db->insert('user', ['userid' => 7, 'username' => 'reviewer', 'name' => 'Reviewer', 'enabled' => 1]);
$db->insert('role', ['roleid' => 1, 'role' => 'admin', 'description' => 'Admin']);
$db->insert('userrole', ['userid' => 7, 'roleid' => 1]);
$db->executeStatement("INSERT INTO team_category (categoryid, externalid, name, sortorder, visible)
    VALUES (1, 'xmu-solo', 'Solo', 1, 1), (2, 'xmu-team', 'Team', 2, 1)");
$db->executeStatement("INSERT INTO team (teamid, externalid, name, categoryid, enabled)
    VALUES (10, 'solo', 'Solo', 1, 1), (11, 'shared', 'Shared', 2, 1)");
$db->executeStatement("INSERT INTO user (userid, username, name, enabled, teamid) VALUES
    (8, 'author', 'Author', 1, 10), (9, 'jury', 'Jury', 1, NULL), (10, 'shared', 'Team', 1, 11)");
$db->executeStatement("INSERT INTO role (roleid, role, description) VALUES
    (2, 'team', 'Team'), (3, 'jury', 'Jury'), (4, 'judgehost', 'Judgehost')");
$db->executeStatement('INSERT INTO userrole (userid, roleid) VALUES (8, 2), (9, 3), (10, 2)');
$db->insert('xmu_problem_author', ['probid' => 2, 'userid' => 8]);

// 列表、题目和报告页必须使用相同的版本及旧报告兼容规则。
$db->update('problem', ['types' => 1, 'special_run' => null, 'special_compare' => 'test-cmp'], ['probid' => 1]);
$db->insert('executable_file', ['immutable_execid' => 2, 'filename' => 'check.cc', 'ranknumber' => 1, 'file_content' => 'v1']);
$versions = $files->fingerprints([2, 1]);
expect($versions[1] === $files->snapshot(1)['fingerprint'] && $versions[2] === $files->snapshot(2)['fingerprint'],
    '列表和单题的版本不一致');
$db->update('xmu_problem_build', ['fingerprint' => $versions[1]], ['probid' => 1, 'userid' => 7]);
$jobKey = ['probid' => 2, 'userid' => 7];
$oldDraft = ['keep' => 'all', 'manual' => [], 'generator' => ['code' => '']];
$db->insert('xmu_problem_build', $jobKey + ['state' => 'ready', 'version' => 1, 'fingerprint' => $versions[2],
    'draft' => json_encode($oldDraft), 'report' => '{"passed":true}', 'message' => '']);
$states = $jobs->indicators(7, [1, 2]);
expect($states[1] === 'unverified' && $states[2] === 'unverified'
    && $jobs->status(1, 7)['state'] === 'applied' && $jobs->status(1, 7)['verification']['state'] === 'unverified'
    && $jobs->status(2, 7)['verification']['missing'] === ['本轮 AI 检查'], '旧通过标识未复位或已应用记录丢失');
expect($jobs->indicators(7, []) === [] && $jobs->indicators(8, [1, 2]) === []
    && $jobs->indicators(9, [1, 2]) === [], '验题标识跨账号或跨题目泄漏');
foreach ([['keep' => 'samples'], ['manual' => [['sample' => false]]], ['generator' => ['code' => 'generator']], ['generator' => []]] as $edit) {
    $db->update('xmu_problem_build', ['draft' => json_encode($edit + $oldDraft)], $jobKey);
    expect($jobs->indicators(7, [2]) === [2 => 'unverified'] && !$jobs->status(2, 7)['report']['currentData'],
        '部分沿用或新增的数据不能标记当前题目已通过');
}
$proof = ['rule' => XmuReviewEvidence::RULE, 'missing' => [], 'current' => true, 'comparison' => 'standard'];
$verified = ['currentData' => true, 'passed' => true, 'qualification' => $proof, 'digest' => hash('sha256', 'old')];
foreach ([[], ['rule' => 0] + $proof, ['missing' => ['输入校验器']] + $proof, ['current' => null] + $proof] as $incomplete) {
    $db->update('xmu_problem_build', ['report' => json_encode(['qualification' => $incomplete] + $verified)], $jobKey);
    expect($jobs->indicators(7, [2]) === [2 => 'unverified'] && $jobs->status(2, 7)['verification']['state'] === 'unverified',
        '原数据通过但缺少本版完整核验，仍然显示绿勾');
}
$planned = ['qualification' => ['current' => false] + $proof] + $verified;
$db->update('xmu_problem_build', ['report' => json_encode($planned)], $jobKey);
expect($jobs->indicators(7, [2]) === [2 => 'ready'] && $jobs->status(2, 7)['verification']['state'] === 'ready',
    '仅草稿含边界数据时提前显示原题通过');
$db->update('xmu_problem_build', ['report' => json_encode($verified)], $jobKey);
$db->update('executable_file', ['file_content' => 'v2'], ['immutable_execid' => 2]);
$states = $jobs->indicators(7, [1, 2]);
expect($states[1] === 'stale' && $states[2] === 'verified', '比较器更新应只使使用它的题目过期');

// 模拟公开、复验和撤回。其他账号只收到当前题目的通过结论。
expect($jobs->indicators(8, [2]) === [] && $jobs->indicators(9, [2]) === [], '私有题泄漏管理员的验题结果');
$db->beginTransaction();
try {
    $db->executeStatement("INSERT INTO contest (cid, name, shortname, activatetime, starttime, endtime, activatetime_string,
        starttime_string, endtime_string, enabled, public, open_to_all_teams, scoreboard_type)
        VALUES (3, '归档', 'archive', 1, 2, 3, '-1:00:00', '2026-01-03', '+5:00:00', 1, 1, 0, 'pass-fail')");
    $db->insert('contestteamcategory', ['cid' => 3, 'categoryid' => 1]);
    $db->insert('contestproblem', ['cid' => 3, 'probid' => 2, 'shortname' => 'A', 'allow_submit' => 1, 'lazy_eval_results' => 0]);
    $db->insert('xmu_contest_author', ['cid' => 3, 'userid' => 9, 'published_at' => '2026-01-03']);
    $public = static fn(int $uid) => $jobs->indicators($uid, [1, 2]);
    foreach ([8, 9, 10] as $viewer) {
        expect($public($viewer) === [2 => 'verified'], '公开题的绿勾对出题人、评委和队伍应一致');
    }
    expect($access->canRun(2, 7) && $assist->canReview(2, 8) && !$access->permissions(2, 8, false)[2]
        && !(new XmuPrivateSubmissions($db, $access, $files, $config))->allowed(2, 8)
        && !$access->canRun(2, 9) && !$assist->canReview(2, 9), '公开后复验、写回、私有提交或办赛权限混淆');
    $db->update('contest', ['freezetime' => 2, 'unfreezetime' => null], ['cid' => 3]);
    expect(!$access->canRun(2, 8) && $public(10) === [], '重新封榜后仍沿用旧权限或公开验题通过');
    $db->update('contest', ['unfreezetime' => 4], ['cid' => 3]);
    expect($access->canRun(2, 8), '解冻后未恢复出题人的复验资格');
    $db->insert('xmu_virtual_participation', ['cid' => 3, 'userid' => 8, 'teamid' => 10,
        'starttime' => time() - 60, 'endtime' => time() + 60]);
    expect(!$access->canRun(2, 8) && $public(8) === [2 => 'verified'], '虚拟参赛期间不得通过复验读取测试点');
    $db->delete('xmu_virtual_participation', ['cid' => 3]);
    $db->update('xmu_problem_build', ['state' => 'applied'], $jobKey);
    expect($public(10) === [2 => 'verified'], '对外不应区分已应用和原题通过');
    $db->update('xmu_problem_assist', ['version' => 1], $jobKey);
    expect($public(10) === [], '重检待核对时公开了旧结论');
    $owner = ['probid' => 2, 'userid' => 8];
    $db->insert('xmu_problem_build', $owner + ['state' => 'ready', 'version' => 1, 'fingerprint' => $versions[2],
        'draft' => '{}', 'report' => json_encode($verified), 'message' => '']);
    expect($public(10) === [2 => 'verified'] && $public(7)[2] === 'verified', '个人重检不应遮挡其他人的有效通过记录');
    foreach ([['state' => 'failed'], ['state' => 'running'], ['state' => 'draft'], ['fingerprint' => str_repeat('0', 64)],
              ['report' => json_encode($planned)], ['report' => '{"passed":true}'], ['draft' => '{"checker":{}}']] as $change) {
        $db->update('xmu_problem_build', $change + ['state' => 'ready', 'fingerprint' => $versions[2],
            'draft' => '{}', 'report' => json_encode($verified)], $owner);
        expect($public(10) === [], '未完成、过期或仅草稿通过时对外泄漏了标识');
    }
    $db->update('xmu_problem_build', ['draft' => '{}', 'userid' => 9], $owner);
    expect($public(10) === [] && $public(9) === [], '非出题评委的历史记录不能产生绿勾');
    $db->update('xmu_problem_assist', ['version' => 0], $jobKey);
    $db->update('contestproblem', ['allow_submit' => 0], ['cid' => 3]);
    expect($public(10) === [] && !$access->canRun(2, 8), '撤回公开题后仍可查询或复验');
    $db->update('contestproblem', ['allow_submit' => 1], ['cid' => 3]);
    $db->insert('xmu_problem_deleted', ['probid' => 2, 'deleted_by' => 7]);
    expect($public(10) === [] && !isset($public(7)[2]), '已移除的题目仍返回验题标识');
} finally {
    $db->rollBack();
    $em->clear();
}

$db->update('problem_statement_content', ['content' => '新版'], ['probid' => 2]);
expect($jobs->indicators(7, [2]) === [2 => 'stale'], '修改题面后仍标为验题通过');
foreach (['draft', 'queued', 'running', 'failed'] as $state) {
    $db->update('xmu_problem_build', ['state' => $state, 'fingerprint' => $files->snapshot(2)['fingerprint']], $jobKey);
    expect($jobs->indicators(7, [2]) === ($state === 'draft' ? [] : [2 => $state]), '未完成的任务显示了旧结果');
}

$concurrency = (new ReflectionClass(XmuAssistCommand::class))->getConstant('CONCURRENCY');
$model = parse_ini_file(__DIR__ . '/../scripts/build/xmu-judge-assist-model.socket', true, INI_SCANNER_RAW);
expect($concurrency === 4 && (string)$concurrency === $model['Socket']['MaxConnections'],
    'AI 调度器和模型套接字必须同时支持 4 路检查');

expect($assist->canReview(2, 8) && !$assist->canReview(1, 8) && !$assist->canReview(2, 9)
    && $access->trialMode(2, 9) === null && !$access->canRun(2, 9)
    && $access->trialMode(2, 10) === null && !$access->canRun(2, 10), '作者、评委、团队的验题权限混淆');
expect($access->permissions(2, 8, false)[1] && !$access->permissions(2, 7, true, true)[4],
    '无引用私有题应保留作者的原删除权限');
$db->insert('xmu_problem_deleted', ['probid' => 2, 'deleted_by' => 7]);
expect($access->isDeleted(2) && !array_filter($access->permissions(2, 7, true, true)),
    '已移除题目仍允许编辑、应用或重复删除');
foreach ([7, 8, 9] as $uid) {
    expect($access->trialMode(2, $uid) === null && !$access->canRun(2, $uid) && !$assist->canReview(2, $uid),
        '已移除题目仍允许验题或 AI 检查');
}
$db->delete('xmu_problem_deleted', ['probid' => 2]);
$db->insert('userrole', ['userid' => 8, 'roleid' => 4]);
expect(!$assist->canReview(2, 8), '评测机账号不应开启 AI 检查');
$db->delete('userrole', ['userid' => 8, 'roleid' => 4]);
$draft = $db->fetchOne('SELECT draft FROM xmu_problem_assist WHERE probid = 2');
$versions = $files->fingerprints([1, 2]);
// 只在当前连接的临时表中入队，不把测试题交给实际的模型服务。
$lock = $db->fetchOne("SELECT GET_LOCK('xmu_assist_worker', 0)");
try {
    $id = str_repeat('b', 32);
    $assist->enqueue(1, 7, 1, $versions[1], $draft, requestId: $id);
    $first = $assist->status(1, 7);
    expect($first['state'] === 'queued' && $first['version'] === 2 && $first['id'] === $id, '首题未保存并入队');
    $task = $assist->claim(1, 7, $id);
    expect($task['state'] === 'running' && $assist->claim(1, 7, $id) === null, '同一检查请求只能领取一次');
    $assist->enqueue(2, 7, 1, $versions[2], $draft, requestId: $id);
    $second = $assist->status(2, 7);
    expect($second['state'] === 'queued' && $second['id'] === $id, '不同题目未独立排队');
    $childKey = (new ReflectionMethod(XmuAssistCommand::class, 'childKey'))->getClosure(null);
    expect($childKey($task) !== $childKey(['probid' => 2] + $task)
        && $childKey($task) !== $childKey(['userid' => 8] + $task), '同名请求覆盖了其他题目或用户的进程');
    foreach ([1 => $first, 2 => $second] as $pid => $job) {
        try {
            $assist->enqueue($pid, 7, $job['version'], $versions[$pid], $draft);
            throw new RuntimeException('重复请求覆盖了进行中的检查');
        } catch (DomainException) {
            expect($assist->status($pid, 7)['id'] === $job['id'], '重复提交后检查编号变化');
        }
    }
    $assist->discard(1, 7, $id);
    $assist->runOriginal($task);
    expect($assist->status(1, 7)['state'] === 'none' && $assist->status(2, 7) === $second, '取消检查影响其他题目');
    $saved = $jobs->status(1, 7, true);
    expect($saved['state'] === 'draft' && $saved['lastRequest'] === $id && $saved['draft'] === XmuBuildJobs::draft($draft),
        '取消后丢失输入或迟到的回复启动了验题');
    $assist->enqueue(1, 7, $saved['version'], $versions[1], $draft);
    $new = $assist->status(1, 7);
    expect($assist->claim(1, 7, $id) === null && $new['state'] === 'queued' && $new['version'] === $saved['version'],
        '旧请求领取了新检查或相同输入覆盖了原稿');
    foreach ([1 => $new['id'], 2 => $id] as $pid => $requestId) {
        $original = $assist->claim($pid, 7, $requestId);
        $assist->runOriginal($original);
        $assist->runOriginal($original);
        $assist->discard($pid, 7, $requestId);
        $running = $jobs->status($pid, 7);
        $handoff = $assist->status($pid, 7);
        expect($handoff['state'] === 'started' && $handoff['version'] === $running['version']
            && $running['version'] === (int)$original['version'] + 1 && $running['lastRequest'] === $requestId
            && $running['state'] === 'queued', '自动交接没有且仅有一次，或被另一题阻止');
    }

    $assist->enqueue(2, 8, 0, $versions[2], $draft, requestId: $id);
    $author = $assist->claim(2, 8, $id);
    $db->update('team', ['enabled' => 0], ['teamid' => 10]);
    try {
        $assist->runOriginal($author);
        throw new RuntimeException('账号停用后仍交接了验题任务');
    } catch (DomainException) {
        expect($jobs->status(2, 8)['state'] === 'draft', '账号停用后覆盖了作者原稿');
    }
    $db->update('team', ['enabled' => 1], ['teamid' => 10]);
    $db->delete('xmu_problem_author', ['probid' => 2]);
    try {
        $assist->checkPermission(2, 8);
        throw new RuntimeException('撤销出题关系后仍能继续检查');
    } catch (DomainException) {
        expect(!$assist->canReview(2, 8), '撤销作者权限后仍可以重新发起');
    }
    $db->insert('xmu_problem_author', ['probid' => 2, 'userid' => 9]);
    expect($access->trialMode(2, 9) === 'author' && $access->trialMode(1, 9) === null,
        '独立评委仅能对自己有编辑权的题目使用 AI 检查');
    $assist->enqueue(2, 9, 0, $versions[2], $draft);
    $db->executeStatement("INSERT INTO contestproblem (cid, probid, shortname, lazy_eval_results) VALUES (1, 2, 'B', 0)");
    expect($access->trialMode(2, 9) === null, '题目锁定后不能回退到评委本地验题');
    try {
        $assist->checkPermission(2, 9);
        throw new RuntimeException('题目发布后仍可向模型发送评委的草稿');
    } catch (DomainException) {
        expect(!$assist->canReview(2, 9), '题目锁定后仍可以重新发起');
    }
} finally {
    if ($lock) {
        $db->fetchOne("SELECT RELEASE_LOCK('xmu_assist_worker')");
    }
}

$checker = ['lang' => 'cpp', 'code' => 'checker-7', 'tests' => [
    ['input' => "2\n", 'answer' => "1\n", 'alternative' => "2\n", 'wrong' => "3\n", 'reason' => '任选范围内的整数。'],
]];
// 即使旧报告和普通题包看似完整，也不能把私有判题结果当作当前题目已通过。
$key = ['probid' => 2, 'userid' => 7];
$plain = XmuBuildJobs::draft($draft);
expect(!array_key_exists('checker', $plain), '旧稿被补入空判题器');
$private = $plain + ['checker' => $checker];
expect(XmuBuildJobs::draft(XmuAssistJobs::encode($private)) === $private, '草稿丢失判题器或自测');
$fingerprint = $files->snapshot(2)['fingerprint'];
$problem = $em->find(Problem::class, 2);
$db->update('xmu_problem_build', ['draft' => json_encode($private), 'state' => 'ready', 'version' => 10,
    'fingerprint' => $fingerprint, 'report' => json_encode($verified),
    'package' => 'old'], $key);
$status = $jobs->status(2, 7);
expect(!$status['report']['currentData'] && $status['report']['reportOnly'] && $status['report']['privateChecker']
    && $jobs->indicators(7, [2]) === [2 => 'ready'], '草稿判题器被误认作正式规则');
$reject = static function (callable $action, string $needle): void {
    try {
        $action();
        throw new RuntimeException("没有拒绝异常操作，期望 $needle");
    } catch (DomainException $e) {
        expect(str_contains($e->getMessage(), $needle), '操作拒绝原因不符');
    }
};
$reject(fn() => $jobs->download(2, 7, 10), '没有可用的题包');
$reject(fn() => $jobs->change($problem, 7, 10, 'apply', '', $fingerprint), '不能替换测试数据');
$reject(fn() => $jobs->change($problem, 7, 10, 'save', json_encode($plain), $fingerprint), '确认移除');
$other = $private;
$other['checker']['code'] = 'changed';
$reject(fn() => $jobs->change($problem, 7, 10, 'save', json_encode($other), $fingerprint, removeChecker: true), '确认移除');
$jobs->change($problem, 7, 10, 'save', json_encode($plain), $fingerprint, removeChecker: true);
expect(!isset($jobs->status(2, 7, true)['draft']['checker']), '明确移除后仍使用草稿判题器');
$reject(fn() => $jobs->change($problem, 7, 11, 'save', json_encode($private), $fingerprint), '复核并采纳');

$db->update('xmu_problem_assist', ['version' => 10, 'state' => 'queued'], $key);
expect($jobs->indicators(7, [2]) === [], '过期任务给未验题的草稿新增了标识');
$db->update('xmu_problem_assist', ['version' => 11, 'state' => 'failed', 'review' => '{"resume":{}}'], $key);
expect($jobs->indicators(7, [2]) === [2 => 'review'], '修复中断后未提示核对已保存的建议');
foreach (['queued', 'running'] as $state) {
    $db->update('xmu_problem_assist', ['version' => 11, 'state' => $state], $key);
    expect($jobs->indicators(7, [2]) === [2 => $state], '首次检查未进入列表轮询');
}
$db->update('xmu_problem_build', ['state' => 'ready', 'package' => 'old', 'report' => json_encode($verified)], $key);
expect($jobs->indicators(7, [2]) === [2 => 'running'] && $jobs->status(2, 7)['blockPrevious'],
    '同版本重新检查时仍展示旧结果');
$reject(fn() => $jobs->download(2, 7, 11), '核对');
$db->update('xmu_problem_assist', ['state' => 'failed', 'review' => '{"resume":{}}'], $key);
expect($jobs->indicators(7, [2]) === [2 => 'review'], '修复中断后不应恢复上次绿勾');
foreach (['custom', 'uncertain', 'unsupported'] as $mode) {
    $db->update('xmu_problem_assist', ['state' => 'ready', 'version' => 11,
        'review' => json_encode(['comparison' => ['mode' => $mode]])], $key);
    expect($jobs->status(2, 7)['blockPrevious'] && $jobs->indicators(7, [2]) === [2 => 'review'], '待处理的特判建议仍展示旧绿勾');
    $reject(fn() => $jobs->download(2, 7, 11), '核对');
}
$db->update('xmu_problem_assist', ['version' => 10], $key);
expect($jobs->indicators(7, [2]) === [2 => 'verified'] && $jobs->download(2, 7, 11) === 'old', '过期建议仍遮挡当前结果');
$db->update('xmu_problem_assist', ['version' => 11, 'state' => 'ready',
    'review' => json_encode(['comparison' => ['mode' => 'standard'], 'missing' => '未完成对拍正解。'])], $key);
expect($jobs->indicators(7, [2]) === [2 => 'review'], '必需项目未完成仍展示旧绿勾');
$reject(fn() => $jobs->download(2, 7, 11), '核对');
$db->update('xmu_problem_assist', ['review' => json_encode([
    'policy' => 4, 'trialPassed' => false, 'passed' => false, 'canEdit' => false, 'questions' => [],
    'pauseReason' => '正式点 1 的输入未通过校验器检查。', 'comparison' => ['mode' => 'standard'], 'missing' => '',
    'changes' => [['path' => 'validator', 'before' => '', 'after' => 'test']],
])], $key);
expect($jobs->indicators(7, [2]) === [2 => 'review'] && $jobs->status(2, 7)['blockPrevious'],
    '旧版未保留候选稿的失败报告仍显示原绿勾');
$reject(fn() => $jobs->download(2, 7, 11), '核对');
$reject(fn() => $jobs->change($problem, 7, 11, 'apply', '', $fingerprint), '核对');
foreach (['applied', 'failed'] as $state) {
    $db->update('xmu_problem_build', ['state' => $state], $key);
    expect($jobs->indicators(7, [2]) === [2 => 'review'] && $jobs->status(2, 7)['state'] === $state,
        '同版复测待核对时仍显示旧结论或损坏原记录');
}
$db->update('xmu_problem_build', ['state' => 'ready'], $key);
$db->update('xmu_problem_assist', ['version' => 10], $key);
expect($jobs->indicators(7, [2]) === [2 => 'verified'], '旧版失败报告遮挡了新版通过结果');
$db->update('xmu_problem_assist', ['version' => 11, 'review' => json_encode([
    'policy' => 4, 'trialPassed' => true, 'rounds' => 2, 'comparison' => ['mode' => 'standard'], 'missing' => '',
])], $key);
expect($jobs->indicators(7, [2]) === [2 => 'review'], '复测通过但未采纳时恢复了旧绿勾');
$reject(fn() => $jobs->download(2, 7, 11), '核对');
$db->delete('xmu_problem_assist', $key);
expect($jobs->indicators(7, [2]) === [2 => 'verified'] && !$jobs->status(2, 7)['blockPrevious'], '放弃建议未恢复原结果');

// 旧报告在本机准备完整补点，录入时只追加，保留原判题规则和历史赛果。
$db->delete('submission', ['probid' => 1]);
$db->update('contest', ['enabled' => 1, 'starttime_enabled' => 1, 'deactivatetime' => 4], ['cid' => 1]);
$db->insert('xmu_history_submission', ['cid' => 1, 'source_id' => 11, 'slot' => 1, 'probid' => 1,
    'rel_time' => 1, 'result' => 'correct']);
$history = static fn() => $db->fetchAllAssociative('SELECT * FROM xmu_history_submission ORDER BY source_id');
$oldHistory = $history();
$archive->replacePairs($load(), [["1\n", "2\n"]], [["2\n", "4\n"]]);
$problem = $load();
$before = $rows();
$meta = $snapshot();
$source = $files->snapshot(1);
$fingerprint = $source['fingerprint'];
$key = ['probid' => 1, 'userid' => 7];
$addition = $plain;
$addition['manual'][] = ['input' => "3\n", 'output' => "6\n", 'sample' => false];
$addition['generator']['code'] = 'print(input())';
$addition['seeds'] = '4';
$row = static function (string $name, int $index, int $value): array {
    $input = "$value\n";
    return ['sample' => $name === 'sample', 'target' => ['source' => $name, 'index' => $index],
        'results' => [['verdict' => 'AC']], 'inputBytes' => strlen($input), 'input' => $input, 'output' => 2 * $value . "\n"]
        + ($name === 'seeds' ? ['inputHash' => hash('sha256', $input)] : []);
};
$report = ['reportOnly' => true, 'passed' => true, 'currentData' => false, 'expected' => ['AC'],
    'rows' => [$row('sample', 1, 1), $row('keep', 1, 2), $row('manual', 1, 3), $row('seeds', 1, 4)]];
$db->update('xmu_problem_build', ['state' => 'ready', 'version' => 20, 'fingerprint' => $fingerprint, 'package' => null,
    'draft' => XmuAssistJobs::encode($addition), 'report' => XmuAssistJobs::encode($report)], $key);
$status = static fn() => $jobs->status(1, 7, false, 'admin');
$offer = $status()['append'];
expect(!$offer['reason'] && $offer['published'] && $offer['historyCount'] === 1 && $offer['count'] === 2
    && !$offer['prepared'] && !isset($status()['draft']), '旧报告补点范围或草稿可见性错误');
expect(!$access->permissions(1, 7, true)[2] && !$jobs->status(1, 7, false, '')['append']['approval']
    && !$access->appendPolicy(1, 9, 'admin', 'test')['approval'], '已发布比赛允许非管理员或非本人追加');
$change = static function (int $version, string $action, array $offer, string $id, bool $confirm = false)
    use ($db, $access, $jobs, $load, &$fingerprint): void {
    $problem = $load();
    $db->transactional(static function () use ($version, $action, $offer, $id, $confirm, $access, $jobs, $problem, $fingerprint) {
        $access->lockForApply(1, $access->contests(1), $access->impact(1, true)['token']);
        $jobs->change($problem, 7, $version, $action, '', $fingerprint, str_repeat($id, 32),
            append: ['principal' => 'admin', 'count' => $offer['count'], 'approval' => $offer['approval'], 'confirmed' => $confirm]);
    });
};
$legacyLimit = ['prepareError' => '压缩包超过 8 MiB，请减少本次新增数据。'] + $report;
foreach ([['prepareError' => '新增正式点的判定已变化。'], ['prepareError' => '压缩包超过 33 MiB，请减少本次新增数据。'],
          ['additionDigest' => str_repeat('a', 64)], ['digest' => str_repeat('b', 64)], ['privateChecker' => true],
          ['expected' => ['AC', 'WA']], ['reportOnly' => false]] as $invalid) {
    $db->update('xmu_problem_build', ['report' => XmuAssistJobs::encode($invalid + $legacyLimit)], $key);
    expect(!isset($status()['append']), '旧增量包放宽时放行了不匹配的报告或其他错误');
}
$db->update('xmu_problem_build', ['report' => XmuAssistJobs::encode($legacyLimit), 'package' => 'bad'], $key);
expect(!isset($status()['append']), '旧报告仍有残包时允许重新准备');
$db->update('xmu_problem_build', ['package' => null, 'fingerprint' => str_repeat('0', 64)], $key);
expect(!isset($status()['append']), '原题变化后允许恢复旧增量包');
$db->update('xmu_problem_build', ['fingerprint' => $fingerprint], $key);
$retry = $status();
expect($retry['append']['count'] === 2 && !$retry['append']['prepared'] && !isset($retry['report']['prepareError'])
    && !$jobs->status(1, 7, false, '')['append']['approval']
    && $db->fetchOne('SELECT report FROM xmu_problem_build WHERE probid = 1 AND userid = 7') === XmuAssistJobs::encode($legacyLimit),
    '旧增量包无法从原报告继续、绕过权限或查看时改写了记录');
$reject(fn() => $change(20, 'prepare', $offer, 'q'), '确认范围');
$offer = $retry['append'];
$reject(fn() => $change(20, 'append', $offer, 'q', true), '确认范围');
$reject(fn() => $change(20, 'prepare', ['count' => 1] + $offer, 'q'), '确认范围');
$change(20, 'prepare', $offer, 'a');
$change(20, 'prepare', $offer, 'a');
expect($status()['preparing'] && !isset($status()['report']['prepareError']) && $status()['version'] === 21
    && $rows() === $before, '准备阶段仍保留旧上限错误、改写原题或重复入队');
$change(21, 'cancel', $offer, 'b');
expect($status()['state'] === 'ready' && $status()['report'] === $report && !$status()['append']['prepared'],
    '取消准备后丢失原验题报告');
$offer = $status()['append'];
$change(22, 'prepare', $offer, 'c');
$package = XmuBuildFiles::additionPackage($source, [
    2 => $addition['manual'][0], 3 => ['sample' => false, 'input' => "4\n", 'output' => "8\n"],
]);
$report['additionDigest'] = hash('sha256', $package);
$db->update('xmu_problem_build', ['state' => 'ready', 'report' => XmuAssistJobs::encode($report), 'package' => $package], $key);
$new = $status()['append'];
expect($new['prepared'] && $new['approval'] !== $offer['approval'], '旧确认可以越过本机复核');
$reject(fn() => $change(23, 'append', $offer, 'd', true), '确认范围');
$reject(fn() => $change(23, 'append', $new, 'd'), '确认追加');
$db->update('xmu_problem_assist', ['version' => 23, 'state' => 'ready', 'review' => '{"comparison":{"mode":"uncertain"}}'], $key);
expect($status()['blockPrevious'] && $status()['append'] === $new, '待处理建议导致同版补点计划丢失');
$reject(fn() => $change(23, 'append', $new, 'd', true), '不可追加');
$db->delete('xmu_problem_assist', $key);
expect(!$status()['blockPrevious'] && $status()['append'] === $new, '放弃建议后不能继续补点');
$reject(fn() => $jobs->download(1, 7, 23), '没有可用的题包');
$reject(fn() => $jobs->change($problem, 7, 23, 'apply', '', $fingerprint), '不能替换');
$db->insert('xmu_rated_contest', ['cid' => 1, 'declared_at' => 1]);
$reject(fn() => $change(23, 'append', $new, 'd', true), '积分赛');
$db->delete('xmu_rated_contest', ['cid' => 1]);
$db->insert('xmu_virtual_participation', ['cid' => 1, 'teamid' => 10, 'userid' => 8, 'starttime' => 1, 'endtime' => time() + 600]);
$reject(fn() => $change(23, 'append', $new, 'd', true), '虚拟参赛');
$db->delete('xmu_virtual_participation', ['cid' => 1]);
$db->executeStatement("INSERT INTO submission (submitid, cid, probid, langid, source, expected_results, submittime)
    VALUES (2, 1, 1, 'cpp', 'problem import', '[\"CORRECT\"]', UNIX_TIMESTAMP())");
$reject(fn() => $change(23, 'append', $new, 'd', true), '原生提交');
$db->delete('submission', ['submitid' => 2]);
$db->executeStatement("INSERT INTO contestproblem (cid, probid, shortname, lazy_eval_results) VALUES (2, 1, 'A', 0)");
$db->update('contest', ['enabled' => 1, 'endtime' => time() + 600], ['cid' => 2]);
$reject(fn() => $change(23, 'append', $new, 'd', true), '结束');
$db->update('contest', ['endtime' => 3], ['cid' => 2]);
expect($status()['append']['approval'] && $status()['append']['approval'] !== $new['approval'], '新增关联比赛未更新确认');
$reject(fn() => $change(23, 'append', $new, 'd', true), '确认范围');
$db->delete('contestproblem', ['cid' => 2, 'probid' => 1]);
foreach ([['is_locked', 1, 0, '锁定'], ['finalizetime', 3, null, '封存'], ['freezetime', 2, null, '解冻'],
          ['endtime', time() + 600, 3, '结束'], ['deactivatetime', 5, 4, '确认范围']] as [$field, $value, $restore, $error]) {
    $db->update('contest', [$field => $value], ['cid' => 1]);
    $reject(fn() => $change(23, 'append', $new, 'd', true), $error);
    $db->update('contest', [$field => $restore], ['cid' => 1]);
}
$db->update('xmu_problem_build', ['package' => 'tampered'], $key);
$reject(fn() => $change(23, 'append', $new, 'd', true), '验题记录');
$db->update('xmu_problem_build', ['package' => $package], $key);
expect($rows() === $before && $history() === $oldHistory, '拒绝追加后已改变测试点或历史记录');
$change(23, 'append', $new, 'd', true);
$change(23, 'append', $new, 'd', true);
$done = $jobs->status(1, 7, true, 'admin');
$after = $rows();
expect($done['state'] === 'applied' && $done['version'] === 24 && $done['report']['appended'] === 2
    && $jobs->indicators(7, [1]) === [1 => 'unverified'] && !isset($done['append']), '旧报告追加后重复写入或恢复旧绿勾');
expect($done['draft']['keep'] === 'previous' && $done['draft']['manual'] === $addition['manual']
    && $done['draft']['generator'] === $addition['generator'] && $done['draft']['seeds'] === $addition['seeds']
    && count($files->existing($files->snapshot(1), 1, $done['draft'], XmuProblemArchive::linkedSamples($problem))) === 2,
    '下次重建会重复追加或丢失原有程序');
expect(count($after) === 4 && array_slice($after, 0, 2) === $before && $after[2]['input'] === "3\n"
    && $after[3]['output'] === "8\n" && $history() === $oldHistory && $snapshot() === $meta,
    '未使用完整补点内容或改动了原点、题面、判题配置、附件或历史赛果');

// 重新检查相同草稿时，base 的键顺序不能覆盖已应用的报告；撤销批次后旧建议原样保留。
$draftText = XmuAssistJobs::encode($done['draft']);
$db->insert('xmu_problem_assist', $key + ['request_id' => str_repeat('a', 32), 'version' => 23,
    'fingerprint' => $done['fingerprint'], 'impact' => $access->impact(1, false)['token'], 'draft' => $draftText,
    'state' => 'ready', 'message' => '原建议', 'review' => '{"previous":true}']);
$previous = static fn() => $db->fetchAssociative('SELECT * FROM xmu_problem_assist WHERE probid = 1 AND userid = 7');
$initial = $previous();
$lock = $db->fetchOne("SELECT GET_LOCK('xmu_assist_worker', 0)");
$db->beginTransaction();
try {
    $assist->enqueue(1, 7, 24, $done['fingerprint'], $draftText, requestId: str_repeat('c', 32));
    expect($previous()['review'] === null && $previous()['state'] === 'queued'
        && $status()['version'] === 24 && $status()['state'] === 'applied' && $status()['report'] === $done['report'],
        '重检误清空原报告或沿用旧建议');
    foreach (['queued' => 'queued', 'running' => 'running', 'failed' => 'failed', 'ready' => 'review'] as $state => $label) {
        $db->update('xmu_problem_assist', ['state' => $state], $key);
        expect($status()['blockPrevious'] && $jobs->indicators(7, [1]) === [1 => $label], '重检期间仍展示已应用记录的旧状态');
    }
} finally {
    $db->rollBack();
    if ($lock) {
        $db->fetchOne("SELECT RELEASE_LOCK('xmu_assist_worker')");
    }
}
expect($previous() === $initial && !$status()['blockPrevious'], '批次回滚后原建议丢失或仍在排队');

// 旧失败建议无候选。按实际沿用范围和复测顺序定位，不能根据报错文字开放修复。
$legacyPoint = static fn(int $index, string $input) => ['path' => 'manual.' . ($index - 1),
    'label' => "新增手填数据 {$index}", 'before' => '', 'after' => "输入\n{$input}\n预期输出\n4",
    'reason' => '独立推导', 'prose' => false];

// 只读题面的旧选项不含候选稿。取消、离线或建议无效后，保留差异和原稿，不能恢复为已选中。
$question = ['path' => 'description', 'question' => '是否包含端点？',
    'options' => [['label' => '包含', 'wording' => '包含端点。', 'impact' => '可取边界值。']], 'section' => '题目描述'];
$pending = ['policy' => 4, 'rounds' => 1, 'statement' => false, 'trialPassed' => true, 'passed' => false, 'canEdit' => false,
    'questions' => [$question], 'comparison' => ['mode' => 'existing'], 'changes' => [$legacyPoint(2, "5\n")]];
$lock = $db->fetchOne("SELECT GET_LOCK('xmu_assist_worker', 0)");
$db->beginTransaction();
try {
    $text = XmuAssistJobs::encode(XmuBuildJobs::draft($draftText));
    $db->update('xmu_problem_assist', ['version' => 24, 'draft' => $text, 'review' => XmuAssistJobs::encode($pending)], $key);
    $resume = $assist->status(1, 7);
    $redo = static fn(string $id, string $selection, string $body) => $assist->enqueue(1, 7, 24, $done['fingerprint'], $body,
        ['id' => $id, 'selection' => $selection, 'note' => '']);
    foreach (['cancel', 'failed'] as $failure) {
        expect($resume['review']['canRevise'] && !$resume['review']['canEdit'] && !$resume['review']['approval']
            && $resume['review']['changes'] === $pending['changes'] && $resume['original'] === XmuBuildJobs::draft($text),
            '只读题意不能继续或取消后丢失原修改');
        $redo($resume['id'], '[0]', $text);
        $queued = $previous();
        $context = json_decode($queued['review'], true);
        expect($context['guidance']['draftOnly'] && $context['guidance']['decisions'][0]['answer'] === $question['options'][0]
            && count($context['resume']['candidate']['draft']['manual']) === 2, '只读续验未保留完整候选与选项');
        if ($failure === 'cancel') {
            $assist->discard(1, 7, $queued['request_id']);
        } else {
            $db->update('xmu_problem_assist', ['state' => 'failed'], $key);
        }
        $resume = $assist->status(1, 7);
    }
    expect($resume['review']['canRevise'] && !isset($resume['review']['meaning']) && $status()['version'] === 24
        && $rows() === $after && $snapshot() === $meta && $history() === $oldHistory, '失败后丢失选项或误写原题');
    $reject(fn() => $redo($resume['id'], '[]', $text), '选项');
    $reject(fn() => $redo($resume['id'], '[0]', XmuAssistJobs::encode($plain)), '已变化');
} finally {
    $db->rollBack();
    if ($lock) {
        $db->fetchOne("SELECT RELEASE_LOCK('xmu_assist_worker')");
    }
}

$legacy = ['policy' => 4, 'rounds' => 1, 'statement' => false, 'trialPassed' => false, 'passed' => false,
    'repair' => [], 'questions' => [], 'comparison' => ['mode' => 'existing'], 'pauseReason' => '输入重复',
    'changes' => [$legacyPoint(2, "2\n"), $legacyPoint(3, "1\t\n")]];
$db->update('xmu_problem_assist', ['version' => 24, 'review' => XmuAssistJobs::encode($legacy)], $key);
$paused = $assist->status(1, 7);
expect(!$paused['stale'] && $paused['review']['canRepair'] && !$paused['review']['approval']
    && !isset($paused['review']['candidate']) && $paused['review']['repair']['manualIndex'] === 3
    && $previous()['review'] === XmuAssistJobs::encode($legacy), '优先选择了后命中的摘要、暴露候选或读取时改写了报告');
$db->update('xmu_problem_assist', ['version' => 23], $key);
expect(!$assist->status(1, 7)['review']['canRepair'], '草稿版本已变仍可修复');
$db->update('xmu_problem_assist', ['version' => 24], $key);
$db->update('user', ['enabled' => 0], ['userid' => 7]);
expect(!$assist->status(1, 7)['review']['canRepair'], '账号停用后仍能修复旧建议');
$db->update('user', ['enabled' => 1], ['userid' => 7]);
foreach (["4\n", "8\n"] as $other) {
    $db->update('xmu_problem_assist', ['review' => XmuAssistJobs::encode(['changes' => [$legacyPoint(2, $other)]] + $legacy)], $key);
    expect(!$assist->status(1, 7)['review']['canRepair'], '未沿用的原点或没有依据的重复提示开放了修复');
}
expect($rows() === $after && $status()['version'] === 24 && $history() === $oldHistory, '旧建议检查影响正式题目或历史数据');

// 失败任务再次进入页面时只显示白名单原因，旧输出超限先复验，补材料仍需作者授权新请求。
$retained = XmuProblemReview::legacyCandidate($legacy, $done['draft']);
$retained['review'] = ['policy' => 4, 'comparison' => 'existing', 'boundary' => ['source' => 'manual', 'indices' => [2, 3]]];
$ole = ['kind' => 'OLE', 'source' => 'solution', 'phase' => 'draft', 'caseSource' => 'seeds'];
$resume = ['candidate' => $retained, 'repair' => $ole, 'canEdit' => false, 'missing' => ''] + $legacy;
$failedStatus = static function (array $review, string $message) use ($db, $key, $assist): array {
    $db->update('xmu_problem_assist', ['state' => 'failed', 'message' => $message,
        'review' => XmuAssistJobs::encode(['policy' => 4, 'resume' => $review])], $key);
    return $assist->status(1, 7);
};
$retry = $failedStatus($resume, '不可展示的原始错误');
expect(!$retry['stale'] && $retry['review']['canRepair'] && $retry['review']['recheckFirst']
    && !$retry['review']['approval'] && !str_contains(serialize($retry), '不可展示')
    && $status()['blockPrevious'] && $jobs->indicators(7, [1]) === [1 => 'review'], '旧输出超限未先复验或绕过审批');
$incomplete = ['changes' => [], 'trialPassed' => true, 'missing' => '未完成输入校验器。',
    'candidate' => ['draft' => $done['draft']], 'repair' => ['kind' => 'incomplete', 'source' => 'materials']] + $resume;
foreach (['missing', 'format', 'scope', 'unchanged'] as $reason) {
    $message = XmuProblemReview::RETRY_REASONS[$reason];
    $retry = $failedStatus($incomplete, $message);
    expect($retry['review']['retryNotice'] === $message && !$retry['review']['approval']
        && $retry['review']['canRepair'] && empty($retry['review']['recheckFirst'])
        && $jobs->indicators(7, [1]) === [1 => 'review'], '缺材料时误放行或重试未使用安全原因');
}
expect($rows() === $after && $status()['version'] === 24 && $history() === $oldHistory, '读取失败状态变更了题目或历史');
$db->delete('xmu_problem_assist', $key);

// 普通题仍有完整验题包。已发布时只允许管理员取出新增正式点。
$db->update('problem', ['special_compare' => null, 'special_compare_args' => null], ['probid' => 1]);
$meta = $snapshot();
$source = $files->snapshot(1);
$fingerprint = $source['fingerprint'];
$addition = $plain;
$addition['manual'][] = ['input' => "5\n", 'output' => "10\n", 'sample' => false];
$cases = array_map(static fn($case) => ['sample' => (bool)$case['sample']] + $case, $after);
$cases[] = $addition['manual'][0];
$package = $files->package($source, $files->statement(1, $source['problem']), $cases);
$report = ['reportOnly' => false, 'passed' => true, 'currentData' => false, 'expected' => ['AC'],
    'rows' => [$row('sample', 1, 1), $row('keep', 1, 2), $row('keep', 2, 3), $row('keep', 3, 4), $row('manual', 1, 5)],
    'digest' => hash('sha256', $package), 'qualification' => $planned['qualification']];
$saved = ['state' => 'ready', 'version' => 25, 'fingerprint' => $fingerprint, 'package' => $package,
    'draft' => XmuAssistJobs::encode($addition), 'report' => XmuAssistJobs::encode($report)];
$db->update('xmu_problem_build', $saved, ['probid' => 1]);
$db->insert('xmu_problem_build', ['probid' => 1, 'userid' => 9, 'message' => ''] + $saved);
$offer = $status()['append'];
expect($offer['prepared'] && $offer['count'] === 1 && $offer['approval'] && !$access->permissions(1, 7, true)[2],
    '已发布普通题未保留仅补点入口');
foreach ([8, 9] as $uid) {
    expect(!$jobs->status(1, $uid, false, 'author')['append']['approval'], '已发布题允许非管理员使用旧稿补点');
    $reject(fn() => $jobs->change($load(), $uid, 25, 'append', '', $fingerprint, str_repeat('e', 32),
        append: ['principal' => 'admin', 'count' => 1, 'approval' => $offer['approval'], 'confirmed' => true]), '无权追加');
}
$db->delete('contestproblem', ['cid' => 1, 'probid' => 1]);
expect($access->permissions(1, 7, true)[2] && !isset($status()['append']), '可整包应用时出现重复入口');
expect($access->permissions(1, 7, true, true)[4] && !$access->permissions(1, 7, true)[1],
    '仅剩历史记录时仍应保护原题');
$db->executeStatement("INSERT INTO contestproblem (cid, probid, shortname, lazy_eval_results) VALUES (1, 1, 'K', 0)");
$db->insert('xmu_problem_deleted', ['probid' => 1, 'deleted_by' => 7]);
expect(!$access->appendPolicy(1, 7, 'admin', 'test')['approval'] && $rows() === $after
    && $history() === $oldHistory && $access->contests(1) === [1], '已移除题目仍可补点或影响原场次、数据与提交');
$db->delete('xmu_problem_deleted', ['probid' => 1]);
$change(25, 'append', $offer, 'f', true);
$final = $rows();
expect($jobs->indicators(7, [1]) === [1 => 'applied'] && $status()['verification']['state'] === 'applied',
    '新版通过稿确认追加后未标出通过');
expect(count($final) === 5 && array_slice($final, 0, 4) === $after && $final[4]['input'] === "5\n"
    && $final[4]['output'] === "10\n" && $history() === $oldHistory && $snapshot() === $meta,
    '从普通验题包追加时覆盖了原题或历史记录');

// 生成输入本身超过 32 MiB，补齐答案后恰好 64 MiB，只走内部增量包。
$source = $files->snapshot(1);
$large = [];
$report['reportOnly'] = $report['incremental'] = true;
unset($report['digest']);
$report['rows'][4] = $row('keep', 4, 5);
for ($i = 1; $i <= 5; ++$i) {
    $input = random_bytes(8 * 1024 * 1024 - 2);
    $large[$i + 4] = ['sample' => false, 'input' => $input, 'output' => "1\n"];
    $report['rows'][] = ['inputBytes' => strlen($input), 'inputHash' => hash('sha256', $input),
        'output' => "1\n"] + $row('seeds', $i, $i);
}
$reject(fn() => $files->package($source, 'demo', array_slice($large, 0, 2)), '压缩包超过 8 MiB');
$large[5]['output'] = $large[6]['output'] = str_repeat("7\n", 6 * 1024 * 1024) . "1\n";
$package = XmuBuildFiles::additionPackage($source, $large, true);
expect(strlen($package) > 40 * 1024 * 1024, '未覆盖 ZIP 开销大于剩余额度的情形');
$report['additionDigest'] = hash('sha256', $package);
$db->update('xmu_problem_build', ['package' => $package, 'report' => XmuAssistJobs::encode($report)], $key);
unset($package);
$package = $db->fetchOne('SELECT package FROM xmu_problem_build WHERE probid = 1 AND userid = 7');
$pairs = $files->additionPairs($source, $addition, $report, $package);
foreach (array_values($large) as $i => $case) {
    expect($pairs[$i] === [$case['input'], $case['output']], '大增量包在保存或读取时丢失数据');
}
$reject(fn() => $archive->checkAppendCases($load(), $pairs, false), '8 MiB');
$archive->checkAppendCases($load(), $pairs, false, verified: true);
$reject(fn() => $archive->checkAppendCases($load(), $pairs, true, verified: true), '8 MiB');
unset($pairs, $package);
$reject(fn() => $files->additionPairs($source, $addition, $report, 'broken'), '验题记录不符');
$report['additionDigest'] = hash('sha256', 'broken');
$reject(fn() => $files->additionPairs($source, $addition, $report, 'broken'), '已损坏');
$large[5]['output'] .= '!';
$reject(fn() => XmuBuildFiles::additionPackage($source, $large, true), '64 MiB');
unset($large, $input);
$bigAnswer = str_repeat("7\n", 7 * 1024 * 1024);
$db->beginTransaction();
try {
    $archive->appendCases($load(), [["999\n", $bigAnswer]], false, verified: true);
    $bigSnapshot = $files->snapshot(1);
    $cases = $files->existing($bigSnapshot, 1, ['keep' => 'all'], true);
    expect($bigSnapshot['reportOnly'] && end($cases)['load']()['output'] === $bigAnswer && $history() === $oldHistory,
        '增量追加后的大答案未能逐点重读或影响了旧提交');
} finally {
    $db->rollBack();
}

// 未配赛的私有题可以提交，记录仅本人可读，不影响验题和正式提交。
$submissions = new XmuPrivateSubmissions($db, $access, $files, $config);
$db->insert('problem', ['probid' => 3, 'name' => '个人题', 'timelimit' => 1, 'types' => 1,
    'memlimit' => 262144, 'outputlimit' => 32768]);
$db->insert('xmu_problem_author', ['probid' => 3, 'userid' => 8]);
$db->executeStatement("INSERT INTO language (langid, name, allow_judge) VALUES
    ('cpp', 'C++', 1), ('cpp23', 'C++23', 0), ('py3', 'Python', 1), ('java', 'Java', 1)");
expect($submissions->allowed(3, 7) && $submissions->allowed(3, 8) && !$submissions->allowed(3, 9)
    && !$submissions->allowed(3, 10) && !$submissions->allowed(1, 7), '私有题提交权限错误');
expect(array_keys($submissions->languages(3)) === ['cpp', 'py3'], '包含已关闭或不支持的语言');
$db->insert('problemlanguage', ['probid' => 3, 'langid' => 'py3']);
foreach ([1 => "1\n", 2 => "2\n"] as $rank => $value) {
    $db->insert('testcase', ['probid' => 3, 'ranknumber' => $rank, 'sample' => (int)($rank === 1),
        'md5sum_input' => md5($value), 'md5sum_output' => md5($value)]);
    $db->insert('testcase_content', ['testcaseid' => $db->lastInsertId(), 'input' => $value, 'output' => $value]);
    if ($rank === 1) {
        expect(str_contains($submissions->form(3)[2], '正式数据'), '仅有样例时允许私有提交');
    }
}
$lock = $db->fetchOne("SELECT GET_LOCK('xmu_build_worker', 0)");
try {
    [$version, $languages, $error] = $submissions->form(3);
    expect($error === '' && $version === $files->fingerprints([3])[3]
        && array_column($languages, 'langid') === ['py3'], '私有提交表单未校验题目版本或限定语言');
    $code = 'print(input())';
    $submit = static fn() => $submissions->enqueue(3, 8, $version, 'py3', $code);
    $reject(fn() => $submissions->enqueue(3, 9, $version, 'py3', $code), '私有题');
    $reject(fn() => $submissions->enqueue(3, 8, $version, 'cpp', $code), '语言');
    $reject(fn() => $submissions->enqueue(3, 8, $version, 'py3', str_repeat('x', 131073)), '源代码');
    $db->update('contest', ['endtime' => time() + 600], ['cid' => 1]);
    $reject($submit, '比赛');
    $db->update('contest', ['endtime' => 3], ['cid' => 1]);
    $id = $submit();
    $reject($submit, '尚未完成');
    $reject(fn() => $submissions->page(3, 9, 1), '私有题');
    expect(!$submissions->page(3, 7, 1)['items'] && !$submissions->detail(3, 7, $id)
        && !$submissions->detail(3, 7, $id, true), '管理员跨账号读取了私有记录');
    $result = ['result' => 'correct', 'cases' => [['ranknumber' => 2, 'runtime' => 0.01,
        'memory' => 1024, 'runresult' => 'correct']]];
    $db->update('xmu_private_submission', ['state' => 'done', 'result' => 'correct', 'report' => json_encode($result)],
        ['submitid' => $id]);
    $item = $submissions->page(3, 8, 1)['items'][0];
    $detail = $submissions->detail(3, 8, $id);
    expect(!$item['stale'] && !array_intersect(['message', 'sourcecode', 'report'], array_keys($item))
        && $detail['sourcecode'] === $code && json_decode($detail['report'], true) === $result
        && $submissions->detail(3, 8, $id, true) === ['state' => 'done', 'result' => 'correct'],
        '私有提交流程丢失结果或公开了不必要的字段');
    $queued = $submit();
    $db->update('problem', ['name' => '新版题目'], ['probid' => 3]);
    $reject($submit, '变化');
    $submissions->process($queued, new XmuBuildSandbox());
    $failed = $submissions->detail(3, 8, $queued);
    expect($failed['state'] === 'failed' && str_contains($failed['message'], '变化')
        && $submissions->detail(3, 8, $id)['stale'], '私有评测未识别排队后变化的题目');
    expect($access->permissions(3, 8, false)[1] && $history() === $oldHistory && !$jobs->indicators(8, [3])
        && !$db->fetchOne('SELECT 1 FROM submission WHERE probid = 3'), '私有提交影响了删除、验题或正式记录');
    $db->insert('xmu_history_submission', ['cid' => 1, 'source_id' => 12, 'slot' => 2, 'probid' => 3,
        'rel_time' => 1, 'result' => 'correct']);
    expect(!$submissions->allowed(3, 7) && !$submissions->detail(3, 8, $id), '导入历史后仍能访问私有提交');
} finally {
    if ($lock) {
        $db->fetchOne("SELECT RELEASE_LOCK('xmu_build_worker')");
    }
}
echo "题面、测试数据保留、验题标识、多题 AI 检查和私有提交通过。\n";
