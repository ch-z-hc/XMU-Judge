<?php declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;
use DomainException;

/** 私有提交不进入比赛队列，和验题草稿只共用隔离进程与题目判定规则。 */
final class XmuPrivateSubmissions
{
    public function __construct(
        private readonly Connection $db,
        private readonly XmuProblemAccess $access,
        private readonly XmuBuildFiles $files,
        private readonly ConfigurationService $config,
    ) {}

    public function allowed(int $pid, int $uid): bool
    {
        $mode = $this->access->trialMode($pid, $uid);
        if ($mode === 'admin') {
            if (!$this->access->permissions($pid, $uid, true)[2]) {
                return false;
            }
        } elseif ($mode !== 'author' || !$this->db->fetchOne(
            'SELECT 1 FROM xmu_problem_author WHERE probid = ? AND userid = ?', [$pid, $uid]
        )) {
            return false;
        }
        return (bool)$this->db->fetchOne('SELECT 1 FROM problem p WHERE p.probid = ?
            AND NOT EXISTS (SELECT 1 FROM xmu_history_submission h WHERE h.probid = p.probid)', [$pid]);
    }

    public function limit(): int
    {
        return min(128, (int)$this->config->get('sourcesize_limit'));
    }

    public function languages(int $pid): array
    {
        $allowed = $this->db->fetchFirstColumn('SELECT langid FROM problemlanguage WHERE probid = ?', [$pid]);
        $languages = $this->db->fetchAllAssociative("SELECT langid, name FROM language
            WHERE allow_submit = 1 AND allow_judge = 1 AND langid IN ('cpp', 'cpp23', 'py3')
            ORDER BY FIELD(langid, 'cpp', 'cpp23', 'py3')");
        $result = [];
        foreach ($languages as $lang) {
            if (!$allowed || in_array($lang['langid'], $allowed, true)) {
                $result[$lang['langid']] = $lang + ['requireEntryPoint' => false];
            }
        }
        return $result;
    }

    private function snapshot(int $pid, ?string $fingerprint): array
    {
        $snapshot = $this->files->snapshot($pid);
        if ($fingerprint !== null && $fingerprint !== $snapshot['fingerprint']) {
            throw new DomainException('题目或评测数据已变化，请刷新后重新提交。');
        }
        if (count($snapshot['cases']) <= $snapshot['samples']) {
            throw new DomainException('请先为本题添加正式数据。');
        }
        if (XmuContestCheck::shouldPauseProblemJobs($this->db)) {
            throw new DomainException('比赛进行中，暂不开放私有题提交。');
        }
        if (!$this->db->fetchOne("SELECT IS_USED_LOCK('xmu_build_worker') IS NOT NULL")) {
            throw new DomainException('私有评测服务暂时离线。');
        }
        return $snapshot;
    }

    public function form(int $pid): array
    {
        try {
            $snapshot = $this->snapshot($pid, null);
            $languages = $this->languages($pid);
            if (!$languages) {
                throw new DomainException('本题没有可用的私有评测语言。');
            }
            return [$snapshot['fingerprint'], array_values($languages), ''];
        } catch (DomainException $e) {
            return ['', [], $e->getMessage()];
        }
    }

    private function validate(int $pid, int $uid, string $fingerprint, string $lang): array
    {
        if (!$this->allowed($pid, $uid)) {
            throw new DomainException('无权提交这道私有题。');
        }
        if (!isset($this->languages($pid)[$lang])) {
            throw new DomainException('该语言未开放提交。');
        }
        return $this->snapshot($pid, $fingerprint);
    }

    public function enqueue(int $pid, int $uid, string $fingerprint, string $lang, string $code): int
    {
        if (strlen($code) > $this->limit() * 1024 || trim($code) === '' || str_contains($code, "\0")
            || !mb_check_encoding($code, 'UTF-8')) {
            throw new DomainException('请提交非空的 UTF-8 源代码，最多 ' . $this->limit() . ' KiB。');
        }
        return $this->db->transactional(function () use ($pid, $uid, $fingerprint, $lang, $code): int {
            $this->db->fetchOne('SELECT probid FROM problem WHERE probid = ? FOR UPDATE', [$pid]);
            $this->db->fetchOne('SELECT userid FROM user WHERE userid = ? FOR UPDATE', [$uid]);
            $this->validate($pid, $uid, $fingerprint, $lang);
            if ($this->db->fetchOne("SELECT 1 FROM xmu_private_submission
                    WHERE userid = ? AND state IN ('queued', 'running') LIMIT 1", [$uid])) {
                throw new DomainException('上次私有提交尚未完成，请稍后再提交。');
            }
            $this->db->insert('xmu_private_submission', [
                'probid' => $pid, 'userid' => $uid, 'fingerprint' => $fingerprint, 'langid' => $lang,
                'sourcecode' => $code, 'state' => 'queued', 'message' => '',
            ]);
            return (int)$this->db->lastInsertId();
        });
    }

    /** 只允许查看自己的记录，即使管理员也不能通过编号读取他人的源码。 */
    private function records(int $pid, int $uid, ?int $id, int $offset = 0, int $limit = 1): array
    {
        $extra = $id === null ? '' : ', s.sourcecode, s.report, s.message';
        $where = $id === null ? '' : ' AND s.submitid = ?';
        $rows = $this->db->fetchAllAssociative("SELECT s.submitid, s.probid, s.state, s.result, s.langid,
            s.fingerprint, UNIX_TIMESTAMP(s.submittime) AS submittime, l.name AS lang_name,
            p.name AS prob_name, u.username AS team_name, NULL AS teamid $extra
            FROM xmu_private_submission s JOIN problem p ON p.probid = s.probid
            JOIN user u ON u.userid = s.userid LEFT JOIN language l ON l.langid = BINARY s.langid
            WHERE s.probid = ? AND s.userid = ? $where ORDER BY s.submitid DESC LIMIT $limit OFFSET $offset",
            $id === null ? [$pid, $uid] : [$pid, $uid, $id]);
        $current = $rows ? ($this->files->fingerprints([$pid])[$pid] ?? null) : null;
        foreach ($rows as &$row) {
            $row['lang_name'] ??= $row['langid'];
            $row['stale'] = $row['fingerprint'] !== $current;
            unset($row['fingerprint']);
            if ($row['state'] === 'failed') {
                $row['result'] = '未完成';
            }
        }
        return $rows;
    }

    public function page(int $pid, int $uid, int $page, int $pageSize = 10): array
    {
        if (!$this->allowed($pid, $uid)) {
            throw new DomainException('无权查看这道私有题的提交。');
        }
        $pageSize = min(10, max(1, $pageSize));
        $count = (int)$this->db->fetchOne('SELECT COUNT(*) FROM xmu_private_submission WHERE probid = ? AND userid = ?', [$pid, $uid]);
        $pageCount = max(1, (int)ceil($count / $pageSize));
        $page = min($pageCount, max(1, $page));
        $items = $this->records($pid, $uid, null, ($page - 1) * $pageSize, $pageSize);
        return compact('items', 'page', 'pageSize', 'pageCount');
    }

    public function detail(int $pid, int $uid, int $submitId, bool $poll = false): ?array
    {
        if (!$this->allowed($pid, $uid)) {
            return null;
        }
        if ($poll) {
            $row = $this->db->fetchAssociative('SELECT state, result FROM xmu_private_submission
                WHERE probid = ? AND userid = ? AND submitid = ?', [$pid, $uid, $submitId]);
            if ($row && $row['state'] === 'failed') {
                $row['result'] = '未完成';
            }
            return $row ?: null;
        }
        return $this->records($pid, $uid, $submitId)[0] ?? null;
    }

    public function process(int $submitId, XmuBuildSandbox $sandbox): void
    {
        $key = ['submitid' => $submitId, 'state' => 'running'];
        if (!$this->db->update('xmu_private_submission', ['state' => 'running'], ['submitid' => $submitId, 'state' => 'queued'])) {
            return;
        }
        $job = $this->db->fetchAssociative('SELECT * FROM xmu_private_submission WHERE submitid = ?', [$submitId]);
        if (!$job) {
            return;
        }
        $pid = (int)$job['probid'];
        $uid = (int)$job['userid'];
        $started = $last = microtime(true);
        $progress = function () use ($pid, $uid, $started, &$last): void {
            $now = microtime(true);
            if ($now - $started > 480) {
                throw new DomainException('本次评测超过 8 分钟，已停止。');
            }
            if ($now - $last >= 1) {
                $last = $now;
                if (XmuContestCheck::shouldPauseProblemJobs($this->db) || !$this->allowed($pid, $uid)) {
                    throw new DomainException('比赛开始或权限已变化，已停止评测。');
                }
            }
        };
        $report = $result = null;
        $state = 'failed';
        $message = '';
        try {
            $snapshot = $this->validate($pid, $uid, $job['fingerprint'], $job['langid']);
            $problem = $snapshot['problem'];
            $cases = $this->files->existing(['reportOnly' => true] + $snapshot, $pid, ['keep' => 'all'], false);
            $checker = $this->files->problemChecker($snapshot, $sandbox, $progress);
            $progress();
            try {
                $program = $sandbox->compile(['lang' => $job['langid'], 'code' => $job['sourcecode']],
                    '程序', ['source' => 'submission'], min(XmuProblemTrial::OUTPUT_LIMIT, (int)$problem['outputlimit'] * 1024));
                $judged = XmuProblemTrial::submission($cases, $problem, $program, $checker, $progress);
            } catch (XmuTrialException $e) {
                if (($e->diagnostics['kind'] ?? '') !== 'CE') {
                    throw $e;
                }
                $judged = ['result' => 'compiler-error', 'cases' => [], 'compile' => $e->diagnostics['stderr']];
            }
            $progress();
            $this->validate($pid, $uid, $job['fingerprint'], $job['langid']);
            $report = json_encode($judged, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            $result = $judged['result'];
            $state = 'done';
        } catch (DomainException $e) {
            $message = $e->getMessage();
        } catch (\Throwable) {
            $message = '评测中断，请稍后重新提交。';
        }
        $this->db->update('xmu_private_submission', compact('state', 'result', 'report', 'message'), $key);
    }
}
