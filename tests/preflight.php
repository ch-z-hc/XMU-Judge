<?php declare(strict_types=1);

// 临时表仅在本次 MariaDB 连接内生效，断开后自动清理。验题结果为人工构造的测试数据。
use App\Entity\Contest;
use App\Kernel;
use App\Service\{ConfigurationService, XmuContestCheck, XmuImportProblemService, XmuJudgeStatus};
use Doctrine\DBAL\DriverManager;
use Symfony\Component\Dotenv\Dotenv;

$webapp = $argv[1] ?? throw new RuntimeException('请指定 DOMserver 的 webapp 目录。');
require_once $webapp . '/config/load_db_secrets.php';
(new Dotenv())->bootEnv(WEBAPPDIR . '/.env');
$kernel = new Kernel($_ENV['APP_ENV'], false);
$kernel->boot();
// 与 scripts/install.sh 一样使用本机预览的 Unix 套接字。Web 账号没有建临时表的权限。
$db = DriverManager::getConnection([
    'driver' => 'pdo_mysql', 'dbname' => 'domjudge', 'charset' => 'utf8mb4',
    'unix_socket' => getenv('MYSQL_UNIX_PORT') ?: throw new RuntimeException('请先加载 scripts/env.sh'),
    'user' => trim((string)getenv('USER')),
]);
$config = $kernel->getContainer()->get(ConfigurationService::class);
$judge = new XmuJudgeStatus($db, $config);
$service = new XmuContestCheck($db, $config, $judge);
$contest = new class extends Contest {
    public function getCid(): int { return 1; }
};
$check = fn() => $service->inspect($contest);
function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

foreach (['contest', 'contestteam', 'xmu_contest_author', 'xmu_contest_registration',
          'xmu_virtual_participation', 'xmu_history_player', 'contestproblem', 'problem', 'problem_statement_content', 'language', 'executable',
          'contestlanguage', 'problemlanguage', 'testcase', 'testcase_content', 'submission',
          'judging', 'judging_run', 'judgetask', 'judgehost', 'version', 'xmu_rated_contest'] as $table) {
    $db->executeStatement("CREATE TEMPORARY TABLE test_schema_$table LIKE $table");
    $db->executeStatement("CREATE TEMPORARY TABLE $table LIKE test_schema_$table");
}
$goodStmt = "## 题目描述\n\n给定一个正整数 \$n\$，输出 \$n\$。\n\n## 输入格式\n\n一行一个正整数 \$n\$。\n\n## 输出格式\n\n一行一个整数。\n\n## 数据范围\n\n\$1 \\leq n \\leq 10^{5}\$。\n";
$db->executeStatement("INSERT INTO contestproblem (cid, probid, shortname, lazy_eval_results) VALUES (1, 1, 'A', 0)");
$db->executeStatement("INSERT INTO problem (probid, name, timelimit, problemstatement_type, types) VALUES (1, 'A', 1, 'txt', 0)");
$db->executeStatement("INSERT INTO problem_statement_content (probid, content) VALUES (1, ?)", [$goodStmt]);
$db->executeStatement("INSERT INTO language (langid, name, compile_script, compiler_version_command)
                       VALUES ('cpp', 'C++', 'test-cpp', 'g++ --version')");
$db->executeStatement("INSERT INTO executable (execid, type, immutable_execid) VALUES
                       ('test-cpp', 'compile', 1), (?, 'run', 2), (?, 'compare', 3)",
                       [$config->get('default_run'), $config->get('default_compare')]);
$db->executeStatement("INSERT INTO testcase (testcaseid, probid, ranknumber, sample, md5sum_input, md5sum_output)
                       VALUES (1, 1, 1, 1, MD5('1'), MD5('1')), (2, 1, 2, 0, MD5('2'), MD5('2'))");
$db->executeStatement("INSERT INTO testcase_content (testcaseid, input, output) VALUES (1, '1', '1'), (2, '2', '2')");
$db->executeStatement("INSERT INTO contest (cid, name, shortname, activatetime, starttime, endtime, activatetime_string,
    starttime_string, endtime_string, enabled) VALUES (1, '草稿', 'draft', 1, 2, 3, '-1:00:00', '2026-01-01', '+5:00:00', 0)");
$editable = fn() => (bool)$db->fetchOne('SELECT (' . XmuContestCheck::EDITABLE_DRAFT . ')
    FROM contest c LEFT JOIN xmu_contest_author a ON a.cid = c.cid WHERE c.cid = 1');
expect(!$editable(), '仅停用原生比赛不能将其变成可删除的草稿');
$db->insert('xmu_contest_author', ['cid' => 1, 'userid' => 1]);
expect($editable(), '新建草稿应可编辑');
foreach (['c.enabled = 1', 'c.is_locked = 1', 'c.finalizetime = 123', 'a.published_at = NOW()'] as $set) {
    $db->executeStatement("UPDATE contest c JOIN xmu_contest_author a USING (cid) SET $set WHERE c.cid = 1");
    expect(!$editable(), '已启用、已锁定、已结束或已发布的比赛不可作为草稿删除');
    $db->executeStatement('UPDATE contest c JOIN xmu_contest_author a USING (cid) SET c.enabled = 0, c.is_locked = 0,
        c.finalizetime = NULL, a.published_at = NULL WHERE c.cid = 1');
}
$db->insert('xmu_contest_registration', ['cid' => 1, 'teamid' => 1]);
expect(!$editable(), '已有报名记录的比赛不可作为草稿删除');
$db->executeStatement('DELETE FROM xmu_contest_registration WHERE cid = 1');
$draft = $check();
expect(!$draft['errors'] && $draft['token'] && $draft['notice'], '离线、未验题时须提醒作者');
expect($draft['token'] === $draft['fingerprint'], '训练赛确认必须使用当前检查版本');
$db->executeStatement('INSERT INTO xmu_rated_contest VALUES (1, UNIX_TIMESTAMP())');
$rated = $check();
expect($rated['review'] && !$rated['token'], '积分赛不能用训练赛确认跳过检查');
$db->executeStatement('DELETE FROM xmu_rated_contest WHERE cid = 1');
$db->executeStatement("UPDATE testcase SET sample = 1 WHERE testcaseid = 2");
$onlySamples = $check();
expect($onlySamples['errors'] && $onlySamples['rows'][0]['repair'] === 'data', '仅有样例须引导补数据');
$db->executeStatement("UPDATE problem_statement_content SET content = ''");
expect($check()['rows'][0]['repair'] === 'statement', '同时缺题面和正式点时先修题面');
$db->executeStatement("UPDATE contestproblem SET allow_judge = 0");
expect($check()['rows'][0]['repair'] === 'config', '未开放评测时先处理比赛设置');
$db->executeStatement("UPDATE contestproblem SET allow_judge = 1");
$db->executeStatement("UPDATE problem_statement_content SET content = ?", [$goodStmt]);
$db->executeStatement("UPDATE testcase SET sample = 0, md5sum_input = MD5('1') WHERE testcaseid = 2");
$db->executeStatement("UPDATE testcase_content SET input = '1' WHERE testcaseid = 2");
expect(str_contains($check()['errors'][0], '答案不同'), '未检出冲突答案');
$db->executeStatement("UPDATE testcase SET md5sum_output = MD5('1') WHERE testcaseid = 2");
$db->executeStatement("UPDATE testcase_content SET output = '1' WHERE testcaseid = 2");
expect(str_contains($check()['errors'][0], '重复样例'), '未检出只有样例副本的题');
$db->executeStatement("UPDATE testcase_content SET input = '3' WHERE testcaseid = 2");
expect((bool)$check()['errors'], '未检出内容变更');
$db->executeStatement("UPDATE testcase SET md5sum_input = MD5('3') WHERE testcaseid = 2");
expect($check()['token'] !== $draft['token'], '数据变化后旧确认仍有效');
$db->executeStatement("UPDATE language SET allow_judge = 0");
expect((bool)$check()['errors'], '没有可评测语言时不应通过');
$db->executeStatement("UPDATE language SET allow_judge = 1");

$db->executeStatement("INSERT INTO judgehost (judgehostid, hostname, polltime, enabled)
                       VALUES (1, 'test1', UNIX_TIMESTAMP(), 1), (2, 'test2', UNIX_TIMESTAMP(), 0)");
$db->executeStatement("INSERT INTO language (langid, name, compile_script, runner_version_command, compiler_version_command)
                       VALUES ('py3', 'Python 3', 'py3', 'pypy3 --version', NULL), ('java', 'Java', 'java', NULL, 'javac -version')");
$db->executeStatement("INSERT INTO version (langid, judgehostid, compiler_version, compiler_version_command, runner_version, runner_version_command)
                       VALUES ('cpp', 1, 'g++ (Ubuntu 13.3.0) 13.3.0\nnotes', 'g++ --version', NULL, NULL),
                              ('cpp', 2, 'g++ 14.1.0', 'g++ --version', NULL, NULL),
                              ('py3', 1, NULL, NULL, 'Python 3.9.18 (build)\n[PyPy 7.3.15 with GCC]', 'pypy3 --version'),
                              ('java', 1, 'javac 21.0.13.1', 'javac -version', NULL, NULL)");
$labels = $judge->languageLabels();
ksort($labels);
expect($labels === ['cpp' => 'GNU C++17', 'java' => 'Java 21', 'py3' => 'PyPy 3.9'], '提交表单只显示简短的语言名称');
$db->executeStatement("UPDATE judgehost SET enabled = 1");
expect(!$judge->languageLabels(), '版本不一致或上报不完整时应使用语言原名');
$db->executeStatement("UPDATE judgehost SET polltime = 0 WHERE judgehostid = 2");
$db->executeStatement("UPDATE version SET compiler_version = 'unknown', runner_version = 'Python 3.12.3'");
expect(!$judge->languageLabels(), '未知版本和 CPython 不得显示错误的环境名称');
$db->executeStatement("DELETE FROM language WHERE langid IN ('java', 'py3')");

$runConfig = json_encode(['time_limit' => 1, 'memory_limit' => $config->get('memory_limit'),
                          'output_limit' => $config->get('output_limit')]);
foreach (['correct', 'wrong-answer', 'timelimit'] as $index => $result) {
    $id = $index + 1;
    $db->executeStatement("INSERT INTO submission (submitid, cid, probid, langid, source, expected_results, submittime)
                           VALUES (?, 1, 1, 'cpp', 'problem import', ?, UNIX_TIMESTAMP())", [$id, json_encode([strtoupper($result)])]);
    $db->executeStatement("INSERT INTO judging (judgingid, submitid, cid, result, endtime, uuid) VALUES (?, ?, 1, ?, UNIX_TIMESTAMP(), UUID())",
                          [$id, $id, $result]);
    $db->executeStatement("INSERT INTO judgetask (submitid, jobid, type, priority, testcase_id, testcase_hash,
                             compile_script_id, run_script_id, compare_script_id, run_config, compare_config)
                           SELECT ?, ?, 'judging_run', 0, testcaseid, CONCAT(md5sum_input, '_', md5sum_output),
                                  1, 2, 3, ?, '{}' FROM testcase", [$id, $id, $runConfig]);
    $db->executeStatement("INSERT INTO judging_run (judgingid, judgetaskid, testcaseid, runresult)
                           SELECT jobid, judgetaskid, testcase_id, ? FROM judgetask WHERE jobid = ?", [$result, $id]);
}
expect($editable(), '导入题包的验题不应阻止修改草稿');
$mayUpdate = fn() => XmuImportProblemService::allowsDraftUpdate($db, 1, 1);
expect($mayUpdate(), '本场已有验题不应阻止继续更新本场');
$db->executeStatement("INSERT INTO contest (cid, name, shortname, activatetime, starttime, endtime, activatetime_string,
    starttime_string, endtime_string, enabled) VALUES (2, '共享草稿', 'other', 1, 2, 3, '-1:00:00', '2026-01-01', '+5:00:00', 0)");
$db->executeStatement("INSERT INTO contestproblem (cid, probid, shortname, lazy_eval_results) VALUES (2, 1, 'B', 0)");
expect(!$mayUpdate(), '停用的非草稿赛事仍应受保护');
$db->insert('xmu_contest_author', ['cid' => 2, 'userid' => 1]);
expect($mayUpdate(), '另一场未提交的草稿可以共享');
$db->executeStatement('UPDATE contest SET enabled = 1 WHERE cid = 2');
expect(!$mayUpdate(), '不能通过本场验题覆盖另一场已发布赛事的题目');
$db->executeStatement('UPDATE contest SET enabled = 0 WHERE cid = 2');
$db->executeStatement('INSERT INTO xmu_rated_contest VALUES (2, UNIX_TIMESTAMP())');
expect(!$mayUpdate(), '其他场次的积分赛需单独保护');
$db->executeStatement('DELETE FROM xmu_rated_contest WHERE cid = 2');
$db->executeStatement("INSERT INTO submission (cid, probid, langid, source, expected_results, submittime)
    VALUES (2, 1, 'cpp', 'problem import', '[\"CORRECT\"]', UNIX_TIMESTAMP())");
expect(!$mayUpdate(), '另一场已开始验题时不得覆盖本题');
$db->executeStatement('DELETE FROM submission WHERE cid = 2');
$db->executeStatement('DELETE FROM contestproblem WHERE cid = 2');
$db->executeStatement('DELETE FROM xmu_contest_author WHERE cid = 2');
$db->executeStatement('DELETE FROM contest WHERE cid = 2');
$db->executeStatement('UPDATE submission SET expected_results = NULL WHERE submitid = 1');
expect(!$editable(), '已有正式提交时不可作为草稿删除');
$db->executeStatement("UPDATE submission SET expected_results = ? WHERE submitid = 1", [json_encode(['CORRECT'])]);
$ok = $check();
expect(!$ok['errors'] && !$ok['token'] && !$ok['notice'], '标程、错解、慢解应符合预期 ' . json_encode($ok, JSON_UNESCAPED_UNICODE));
expect($ok['rows'][0]['repair'] === null && !$ok['rows'][0]['pending'], '验题完成后不再显示修复入口');
foreach ([null, ''] as $empty) {
    $db->executeStatement('UPDATE problem SET special_compare_args = ?', [$empty]);
    foreach ([[], ['compare_args' => null], ['compare_args' => '']] as $args) {
        $db->executeStatement('UPDATE judgetask SET compare_config = ?', [json_encode((object)$args)]);
        expect(!$check()['errors'], '未填比较参数时，原生导入和手动保存的空值等价');
    }
}
$db->executeStatement("UPDATE problem SET special_compare_args = 'Flag'");
expect($check()['rows'][0]['rejudgeIds'] === [1, 2, 3], '有实际比较参数时不能沿用空参数判定');
$db->executeStatement('UPDATE judgetask SET compare_config = ?', [json_encode(['compare_args' => 'Flag'])]);
expect(!$check()['errors'], '实际比较参数一致时不应误报');
foreach (['flag', 'Flag ', 'New'] as $other) {
    $db->executeStatement('UPDATE judgetask SET compare_config = ? WHERE submitid = 2', [json_encode(['compare_args' => $other])]);
    $row = $check()['rows'][0];
    expect($row['stale'] && $row['rejudgeIds'] === [2] && $row['repair'] === null, '仅本场参数发生变化的判定需要重判');
}
$db->executeStatement('UPDATE problem SET special_compare_args = NULL');
$db->executeStatement("UPDATE judgetask SET compare_config = '{}'");
$db->executeStatement('UPDATE submission SET rejudgingid = 4 WHERE submitid = 2');
$row = $check()['rows'][0];
expect($row['errors'] && $row['pending'] && !$row['stale'], '重判未完成时不能沿用旧判定发布或再次发起重判');
$db->executeStatement('UPDATE submission SET rejudgingid = NULL');
$db->executeStatement("UPDATE submission SET valid = 0 WHERE submitid = 3");
expect(!$check()['review'], '不强制所有题目提供慢解');
$db->executeStatement("UPDATE submission SET valid = 1 WHERE submitid = 3");
$db->executeStatement("UPDATE judging SET result = 'compiler-error' WHERE judgingid = 2");
expect(str_contains($check()['errors'][0], 'COMPILER-ERROR'), '编译错误不能当成成功检出错解');
$db->executeStatement("UPDATE judging SET result = 'wrong-answer' WHERE judgingid = 2");
$db->executeStatement("UPDATE judging SET valid = 0 WHERE judgingid = 1");
$missing = $check()['rows'][0];
expect($missing['errors'] && !$missing['pending'] && !$missing['stale'], '缺少有效判定时不可显示等待或沿用无效判定');
$db->executeStatement("UPDATE judging SET valid = 1");
$db->executeStatement("UPDATE judging SET cid = 2 WHERE judgingid = 1");
expect((bool)$check()['errors'], '其他比赛的判定不能计入本场验题');
$db->executeStatement("UPDATE judging SET cid = 1 WHERE judgingid = 1");
$db->executeStatement("UPDATE problem SET timelimit = 2");
$changed = $check();
expect($changed['rows'][0]['stale'] && $ok['fingerprint'] !== $changed['fingerprint'], '时限改变后应重判并更新检查版本');
$db->executeStatement("UPDATE problem SET timelimit = 1");
$db->executeStatement("UPDATE judgetask SET testcase_hash = 'old' WHERE testcase_id = 2");
expect((bool)$check()['errors'], '旧数据的判定不能用于新数据');
$db->executeStatement("UPDATE judgetask j JOIN testcase t ON t.testcaseid = j.testcase_id SET j.testcase_hash = CONCAT(t.md5sum_input, '_', t.md5sum_output) WHERE j.testcase_id = 2");
$db->executeStatement("UPDATE problem_statement_content SET content = ? WHERE probid = 1",
    ['给定正整数$n$，要求 1 <= n <= 10^5，子任务 1 占 30% 分数']);
$badStmt = $check();
expect($badStmt['rows'][0]['pid'] === 1 && $badStmt['rows'][0]['lintFailed'] && $badStmt['rows'][0]['repair'] === 'lint', '赛前检查应指向对应题目的验题');
expect($badStmt['errors'] && str_contains($badStmt['errors'][0], '题面规范') && !$badStmt['token'], '不合规范的题面必须拦截发布');
$db->executeStatement("UPDATE problem_statement_content SET content = ? WHERE probid = 1", [str_replace('\leq', '\le', $goodStmt)]);
$style = $check();
expect($style['rows'][0]['lintFailed'] && $style['errors'] && !$style['token'], '验题可采纳排版提醒时，赛前仍须核对全文规范');
$db->executeStatement("UPDATE problem_statement_content SET content = ? WHERE probid = 1", [$goodStmt]);
expect(!$check()['errors'], '修复题面后赛前检查应恢复通过');
echo "赛前检查和版本显示测试通过。\n";
