<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\{Contest, SubmissionSource};
use Doctrine\DBAL\Connection;

final class XmuContestCheck
{
    // 只有本站创建、未发布且没有实际参赛记录的草稿可以走简化编辑。题包验题不算参赛。
    public const EDITABLE_DRAFT = "c.enabled = 0 AND c.is_locked = 0 AND c.finalizetime IS NULL
        AND a.cid IS NOT NULL AND a.published_at IS NULL
        AND NOT EXISTS (SELECT 1 FROM contestteam t WHERE t.cid = c.cid)
        AND NOT EXISTS (SELECT 1 FROM xmu_contest_registration r WHERE r.cid = c.cid)
        AND NOT EXISTS (SELECT 1 FROM xmu_virtual_participation v WHERE v.cid = c.cid)
        AND NOT EXISTS (SELECT 1 FROM xmu_history_player h WHERE h.cid = c.cid)
        AND NOT EXISTS (SELECT 1 FROM submission s WHERE s.cid = c.cid
            AND (s.source IS NULL OR s.source <> '" . SubmissionSource::PROBLEM_IMPORT->value . "' OR s.expected_results IS NULL))";

    private readonly XmuStatementLint $lint;

    public function __construct(
        private readonly Connection $db,
        private readonly ConfigurationService $config,
        private readonly XmuJudgeStatus $judge,
        ?XmuStatementLint $lint = null,
    ) {
        $this->lint = $lint ?? new XmuStatementLint();
    }

    public static function shouldPauseProblemJobs(Connection $db): bool
    {
        return (bool)$db->fetchOne('SELECT 1 FROM contest WHERE enabled = 1 AND starttime_enabled = 1
            AND starttime <= UNIX_TIMESTAMP() AND endtime > UNIX_TIMESTAMP() LIMIT 1');
    }

    // 两个发布入口在同一事务内重新读取最终题单。选题、换序后 ORM 集合可能仍是旧值。
    public function inspect(Contest $contest): array
    {
        $cid = $contest->getCid();
        $notice = $this->judge->notice();
        $items = $this->db->fetchAllAssociative(
            'SELECT cp.probid, cp.shortname, cp.allow_submit, cp.allow_judge, p.name,
                    p.timelimit, p.memlimit, p.outputlimit, p.special_compare, p.special_compare_args,
                    p.special_run, p.problemstatement_type, OCTET_LENGTH(ps.content) AS statement_size,
                    MD5(ps.content) AS statement_hash, ps.content AS statement_content,
                    EXISTS (SELECT 1 FROM contestproblem other JOIN contest c ON c.cid = other.cid
                            WHERE other.probid = cp.probid AND other.cid <> cp.cid AND other.allow_submit = 1
                              AND c.public = 1 AND c.enabled = 1 AND c.endtime <= UNIX_TIMESTAMP()) AS reused
               FROM contestproblem cp JOIN problem p ON p.probid = cp.probid
               LEFT JOIN problem_statement_content ps ON ps.probid = p.probid
              WHERE cp.cid = ? ORDER BY LENGTH(cp.shortname), cp.shortname', [$cid]
        );
        $languages = $this->languages($cid);
        $cases = $this->testcases($cid);
        $trials = $this->trials($cid);
        $errors = [];
        $review = $notice !== null;
        $rows = [];
        foreach ($items as $item) {
            $pid = (int)$item['probid'];
            $data = $cases[$pid] ?? [];
            $langs = $languages[$pid] ?? [];
            $issues = [];
            $notes = [];
            $lintFailed = false;
            $repair = null;
            if (!$item['allow_submit'] || !$item['allow_judge'] || !$contest->getAllowSubmit()) {
                $repair = 'config';
                $issues[] = '未开放提交或评测';
            }
            if (!$item['problemstatement_type'] || !$item['statement_size']) {
                $repair ??= 'statement';
                $issues[] = '缺少题面';
            } elseif ($this->lint->lint((string)$item['problemstatement_type'], (string)$item['statement_content'])) {
                $repair ??= 'lint';
                $lintFailed = true;
                $issues[] = '题面规范未通过';
            }
            if (!$langs) {
                $repair = 'config';
                $issues[] = '没有可用的评测语言';
            }
            if ($item['reused']) {
                $notes[] = '公开赛旧题，数据可能已公开';
            }
            $samples = 0;
            $inputs = [];
            $secret = [];
            $examples = [];
            foreach ($data as $case) {
                $input = $case['input_hash'];
                $output = $case['output_hash'];
                $rank = $case['ranknumber'];
                $samples += (int)$case['sample'];
                if ($input === null || $output === null || !$case['intact']) {
                    $issues[] = "测试点 #$rank 内容缺失或校验失败";
                    continue;
                }
                if (isset($inputs[$input]) && $inputs[$input] !== $output && !$item['special_compare']) {
                    $issues[] = "测试点 #$rank 与其他测试点输入相同、答案不同";
                }
                $inputs[$input] = $output;
                if ($case['sample']) {
                    $examples[$input] = true;
                } else {
                    $secret[$input] = true;
                }
            }
            $tests = count($data) - $samples;
            if (!$tests) {
                $issues[] = '缺少正式数据';
            } elseif (!$issues && !array_diff_key($secret, $examples)) {
                $issues[] = '正式输入全部重复样例';
            } elseif (count($secret) < $tests) {
                $notes[] = '正式输入有重复';
            }
            if ($issues) {
                $repair ??= 'data';
            }
            $ac = $wa = $tle = 0;
            $pending = false;
            $rejudgeIds = [];
            foreach ($trials[$pid] ?? [] as $run) {
                $expected = json_decode($run['expected_results'], true);
                if (!is_array($expected) || !$expected || array_filter($expected, 'is_string') !== $expected) {
                    $issues[] = '本场验题缺少有效的预期结果';
                    continue;
                }
                $actual = strtoupper((string)$run['result']);
                $id = $run['submitid'];
                if ($run['rejudgingid'] !== null || ($run['judgingid'] && !$run['endtime'] && $run['errorid'] === null)) {
                    $pending = true;
                    $issues[] = "本场验题 #$id " . ($run['rejudgingid'] !== null ? '重判中' : '尚未完成');
                } elseif (!$run['judgingid']) {
                    $issues[] = "本场验题 #$id 没有有效判定，请核对提交";
                } elseif ($run['errorid'] !== null || !$actual) {
                    $issues[] = "本场验题 #$id 发生内部错误";
                } elseif (!isset($langs[$run['langid']])) {
                    $issues[] = "本场验题 #$id 的语言已停用，请先核对语言设置";
                } elseif ($actual === 'COMPILER-ERROR' && !$run['total']) {
                    $issues[] = "本场验题 #$id 编译失败（COMPILER-ERROR），请核对程序和语言";
                } elseif ((int)$run['matched'] !== count($data) || (int)$run['total'] !== count($data)
                    || !$run['current_config']) {
                    $rejudgeIds[] = (int)$run['judgingid'];
                    $issues[] = "本场验题 #$id 的数据或环境已变，请重判";
                } elseif (!in_array($actual, $expected, true)) {
                    $issues[] = "本场验题 #$id 预期 " . implode('/', $expected) . "，实际 $actual";
                } elseif ($actual === 'CORRECT' && (int)$run['passed'] !== count($data)) {
                    $issues[] = "本场验题 #$id 未通过全部测试点";
                } elseif ($expected === ['CORRECT']) {
                    $ac++;
                } elseif ($actual === 'WRONG-ANSWER' && !in_array('CORRECT', $expected, true)) {
                    $wa++;
                } elseif ($actual === 'TIMELIMIT' && !in_array('CORRECT', $expected, true)) {
                    $tle++;
                }
            }
            if ($issues) {
                $errors[] = $item['shortname'] . " (#$pid) " . implode('，', $issues);
            }
            // 慢解按题目需要提供。若有慢解，同样须核对实际判定。
            $review = $review || $notes || !$ac || !$wa;
            $rows[] = [
                'pid' => $pid, 'lintFailed' => $lintFailed, 'repair' => $repair,
                'label' => $item['shortname'], 'name' => $item['name'], 'languages' => array_values($langs),
                'samples' => $samples, 'tests' => $tests, 'ac' => $ac, 'wa' => $wa, 'tle' => $tle,
                'errors' => $issues, 'notes' => $notes, 'pending' => $pending,
                'stale' => (bool)$rejudgeIds, 'rejudgeIds' => $rejudgeIds,
            ];
        }
        // 确认只对应已查看的这一版，换题、换数据、改题面、改时限或改变验题结论后需重看。
        $review = $review && $rows && !$errors;
        $tokenItems = array_map(static function (array $row): array {
            unset($row['statement_content']);
            return $row;
        }, $items);
        $fingerprint = hash('sha256', serialize([$cid, $notice, $tokenItems, $languages, $cases, $trials]));
        $token = $review && !$this->db->fetchOne('SELECT 1 FROM xmu_rated_contest WHERE cid = ?', [$cid])
            ? $fingerprint : null;
        return compact('rows', 'errors', 'notice', 'review', 'token', 'fingerprint');
    }

    private function testcases(int $cid): array
    {
        $result = [];
        $rows = $this->db->iterateAssociative(
            'SELECT t.probid, t.testcaseid, t.ranknumber, t.sample, t.md5sum_input AS input_hash,
                    t.md5sum_output AS output_hash,
                    (t.md5sum_input = MD5(tc.input) AND t.md5sum_output = MD5(tc.output)) AS intact
               FROM contestproblem cp JOIN testcase t ON t.probid = cp.probid AND t.deleted = 0
               LEFT JOIN testcase_content tc ON tc.testcaseid = t.testcaseid
              WHERE cp.cid = ? ORDER BY t.probid, t.ranknumber, t.testcaseid', [$cid]
        );
        foreach ($rows as $row) {
            $result[$row['probid']][] = $row;
        }
        return $result;
    }

    // 与 XmuPractice::languages 一致，题目单独配置的语言优先于比赛设置。
    private function languages(int $cid): array
    {
        $result = [];
        $rows = $this->db->iterateAssociative(
            'SELECT cp.probid, l.langid, l.name
               FROM contestproblem cp CROSS JOIN language l
               JOIN executable e ON e.execid = l.compile_script AND e.immutable_execid IS NOT NULL
              WHERE cp.cid = ? AND ' . XmuPractice::LANGUAGE_ALLOWED . ' ORDER BY cp.probid, l.langid', [$cid]
        );
        foreach ($rows as $row) {
            $result[$row['probid']][$row['langid']] = $row['name'];
        }
        return $result;
    }

    // 只读取本场评委通过原生题包导入的程序。错误解可能提前结束，但任务必须覆盖当前题目数据。
    private function trials(int $cid): array
    {
        $result = [];
        // 原生题包更新会把未设置的比较参数写成空串。MariaDB 的 JSON_VALUE 可能读回 NULL。
        // 只有空串与 NULL 等价，其余参数按字节比较，保留大小写和空格。
        $rows = $this->db->iterateAssociative(
            "SELECT s.probid, s.submitid, s.langid, s.expected_results, s.rejudgingid, j.judgingid, j.endtime, j.result, j.errorid,
                    COUNT(r.runid) AS total, SUM(r.runresult = 'correct') AS passed,
                    COUNT(DISTINCT CASE WHEN jt.testcase_hash = CONCAT(t.md5sum_input, '_', t.md5sum_output)
                                        THEN t.testcaseid END) AS matched,
                    MIN(CASE WHEN jt.compile_script_id = compiler.immutable_execid
                              AND jt.run_script_id = runner.immutable_execid
                              AND jt.compare_script_id = checker.immutable_execid
                              AND (jt.versionid IS NULL OR v.active = 1)
                              AND ABS(JSON_VALUE(jt.run_config, '$.time_limit') - p.timelimit * l.time_factor) < 0.00001
                              AND JSON_VALUE(jt.run_config, '$.memory_limit') = COALESCE(NULLIF(p.memlimit, 0), ?)
                              AND JSON_VALUE(jt.run_config, '$.output_limit') = COALESCE(NULLIF(p.outputlimit, 0), ?)
                              AND BINARY COALESCE(JSON_VALUE(jt.compare_config, '$.compare_args'), '')
                                = BINARY COALESCE(p.special_compare_args, '')
                             THEN 1 ELSE 0 END) AS current_config
               FROM submission s JOIN problem p ON p.probid = s.probid
               JOIN language l ON l.langid = s.langid
               LEFT JOIN executable compiler ON compiler.execid = l.compile_script
               LEFT JOIN executable runner ON runner.execid = COALESCE(p.special_run, ?)
               LEFT JOIN executable checker ON checker.execid = COALESCE(p.special_compare, ?)
               LEFT JOIN judging j ON j.submitid = s.submitid AND j.cid = s.cid AND j.valid = 1
               LEFT JOIN judging_run r ON r.judgingid = j.judgingid
               LEFT JOIN judgetask jt ON jt.judgetaskid = r.judgetaskid
               LEFT JOIN version v ON v.versionid = jt.versionid
               LEFT JOIN testcase t ON t.testcaseid = r.testcaseid AND t.probid = s.probid AND t.deleted = 0
              WHERE s.cid = ? AND s.valid = 1 AND s.source = ? AND s.expected_results IS NOT NULL
              GROUP BY s.probid, s.submitid, s.langid, s.expected_results, s.rejudgingid, j.judgingid, j.endtime, j.result, j.errorid
              ORDER BY s.probid, s.submitid",
            [$this->config->get('memory_limit'), $this->config->get('output_limit'),
             $this->config->get('default_run'), $this->config->get('default_compare'),
             $cid, SubmissionSource::PROBLEM_IMPORT->value]
        );
        foreach ($rows as $row) {
            $result[$row['probid']][] = $row;
        }
        return $result;
    }
}
