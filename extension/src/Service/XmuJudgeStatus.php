<?php declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;

final class XmuJudgeStatus
{
    public function __construct(
        private readonly Connection $db,
        private readonly ConfigurationService $config,
    ) {}

    private function cutoff(): int
    {
        return time() - (int)$this->config->get('judgehost_critical');
    }

    public function notice(bool $forJury = false, bool $inContest = false): ?string
    {
        if (!$this->db->fetchOne(
            'SELECT 1 FROM judgehost WHERE enabled = 1 AND polltime >= ? LIMIT 1', [$this->cutoff()]
        )) {
            if ($inContest) {
                return '当前没有在线评测机。提交会进入队列，恢复后才能评测，请勿重复提交。';
            }
            return $forJury ? '暂无在线评测机，新提交将排队等待。' : '评测暂停。提交将排队等待，恢复后自动评测，无需重复提交。';
        }
        // 使用 judgetask.specific_type 索引，只查未被领取的有效评测任务。
        if ($this->db->fetchOne(
            "SELECT 1 FROM judgetask t JOIN submission s ON s.submitid = t.submitid
              WHERE t.judgehostid IS NULL AND t.starttime IS NULL AND t.valid = 1 AND t.type = 'judging_run'
                AND s.valid = 1 AND s.submittime < ? LIMIT 1",
            [time() - 300]
        )) {
            if ($inContest) {
                return '评测队列中有超过 5 分钟的待判提交，请耐心等待。';
            }
            return $forJury ? '部分提交已等待超过 5 分钟，请检查评测机和任务队列。' : '部分提交已等待超过 5 分钟。';
        }
        return null;
    }

    /** @return array<string,string> 只为已核实且在线评测机上报一致的环境提供短名称。 */
    public function languageLabels(): array
    {
        $rows = $this->db->iterateAssociative(
            "SELECT l.langid,
                    CASE WHEN l.langid = 'py3' AND v.runner_version_command = l.runner_version_command THEN v.runner_version
                         WHEN l.langid IN ('cpp', 'java') AND v.compiler_version_command = l.compiler_version_command THEN v.compiler_version
                    END AS reported
               FROM language l CROSS JOIN judgehost h
               LEFT JOIN version v ON v.langid = l.langid AND v.judgehostid = h.judgehostid AND v.active = 1
              WHERE l.langid IN ('cpp', 'py3', 'java') AND l.allow_submit = 1 AND l.allow_judge = 1
                AND h.enabled = 1 AND h.polltime >= ?",
            [$this->cutoff()]
        );
        $versions = [];
        foreach ($rows as $row) {
            $versions[$row['langid']][trim((string)$row['reported'])] = true;
        }

        $labels = [];
        foreach ($versions as $id => $outputs) {
            if (count($outputs) !== 1 || isset($outputs[''])) {
                continue;
            }
            $version = (string)array_key_first($outputs);
            // 本站的 g++ 13 编译脚本使用默认 GNU++17。工具链升级后先回退到语言原名。
            if ($id === 'cpp' && preg_match('/^g\+\+ (?:\([^\r\n]*\) )?13\./', $version)) {
                $labels[$id] = 'GNU C++17';
            } elseif ($id === 'py3' && preg_match('/^Python (3\.\d+)\b[^\r\n]*\R\[PyPy /', $version, $match)) {
                $labels[$id] = 'PyPy ' . $match[1];
            } elseif ($id === 'java' && preg_match('/^javac (\d+)\b/', $version, $match)) {
                $labels[$id] = 'Java ' . $match[1];
            }
        }
        return $labels;
    }
}
