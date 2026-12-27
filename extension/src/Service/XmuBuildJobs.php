<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\Problem;
use Doctrine\DBAL\Connection;
use DomainException;

/** 每名作者对每道题保存一份草稿。版本号用于拒绝旧标签页的写入和已取消的任务结果。 */
final class XmuBuildJobs
{
    public function __construct(
        private readonly Connection $db,
        private readonly XmuBuildFiles $files,
        private readonly XmuProblemArchive $archive,
    ) {}

    public static function draft(string $text): array
    {
        if (strlen($text) > 4 * 1024 * 1024) {
            throw new DomainException('草稿超过 4 MiB，请使用生成器构造大数据。');
        }
        $input = json_decode($text, true, 8);
        if (!is_array($input) || !in_array($input['keep'] ?? null, ['none', 'samples', 'all', 'previous'], true)
            || !is_string($input['seeds'] ?? null) || strlen($input['seeds']) > 131072
            || str_contains($input['seeds'], "\0") || !is_array($input['manual'] ?? null)
            || !is_array($input['trials'] ?? null) || count($input['manual']) > 100 || count($input['trials']) > 5) {
            throw new DomainException('请检查参数和数据，最多 100 个测试点和 5 个对拍程序。');
        }
        $source = static function ($entry): array {
            if (!in_array($entry['lang'] ?? null, ['cpp', 'cpp23', 'py3'], true)
                || !is_string($entry['code'] ?? null) || strlen($entry['code']) > 131072 || str_contains($entry['code'], "\0")) {
                throw new DomainException('请检查程序语言和源码，每份代码最多 128 KiB。');
            }
            return ['lang' => $entry['lang'], 'code' => $entry['code']];
        };
        $draft = ['keep' => $input['keep'], 'seeds' => $input['seeds'], 'manual' => [], 'trials' => []];
        if ($draft['keep'] === 'previous') {
            $base = $input['base'] ?? [];
            if (!is_array($base) || !$base || count($base) > 100 || !array_is_list($base)) {
                throw new DomainException('请重新选择保留范围。');
            }
            foreach ($base as $hash) {
                if (!is_string($hash) || !preg_match('/^[a-f0-9]{32}$/D', $hash)) {
                    throw new DomainException('请重新选择保留范围。');
                }
            }
            $draft['base'] = $base;
        }
        foreach (['solution', 'generator', 'validator'] as $role) {
            $draft[$role] = $source($input[$role] ?? null);
        }
        foreach ($input['manual'] as $item) {
            if (!is_bool($item['sample'] ?? null) || !is_string($item['input'] ?? null) || !is_string($item['output'] ?? null)) {
                throw new DomainException('手填测试数据的格式有误。');
            }
            $draft['manual'][] = ['input' => $item['input'], 'output' => $item['output'], 'sample' => $item['sample']];
        }
        foreach ($input['trials'] as $trial) {
            if (!in_array($trial['expected'] ?? null, ['ac', 'wa', 'tle'], true)) {
                throw new DomainException('请选择对拍程序的预期结果。');
            }
            $draft['trials'][] = $source($trial) + ['expected' => $trial['expected']];
        }
        return $draft;
    }

    public function status(int $pid, int $uid, bool $withDraft = false): array
    {
        $row = $this->db->fetchAssociative('SELECT version, state, message, report, fingerprint'
            . ($withDraft ? ', draft' : '') . ' FROM xmu_problem_build WHERE probid = ? AND userid = ?', [$pid, $uid]);
        if (!$row) {
            return ['version' => 0, 'state' => 'new', 'message' => '', 'report' => null];
        }
        $row['version'] = (int)$row['version'];
        $row['report'] = json_decode($row['report'] ?? 'null', true);
        if ($withDraft) {
            $row['draft'] = json_decode($row['draft'], true, flags: JSON_THROW_ON_ERROR);
        }
        return $row;
    }

    /** 调用方已在同一事务中锁定题目并复核编辑权限。 */
    public function change(Problem $problem, int $uid, int $version, string $action, string $text, string $fingerprint): void
    {
        $pid = $problem->getProbid();
        $key = ['probid' => $pid, 'userid' => $uid];
        $this->db->fetchOne('SELECT userid FROM user WHERE userid = ? FOR UPDATE', [$uid]);
        $row = $this->db->fetchAssociative('SELECT version, state, fingerprint, report, draft FROM xmu_problem_build
            WHERE probid = ? AND userid = ? FOR UPDATE', [$pid, $uid]);
        if ($version !== (int)($row['version'] ?? 0)) {
            throw new DomainException('这个草稿已在另一页更新。请先保留当前修改再刷新。');
        }
        if (in_array($row['state'] ?? '', ['queued', 'running'], true)) {
            if ($action !== 'cancel') {
                throw new DomainException('正在试判，请等试判结束或先取消任务。');
            }
            $this->db->update('xmu_problem_build', ['state' => 'draft', 'version' => $version + 1,
                'message' => '试判已取消，草稿已保留。', 'report' => null], $key);
            return;
        }
        if ($action === 'apply' && ($row['state'] ?? '') === 'ready') {
            $before = $this->files->snapshot($pid, $row['fingerprint']);
            $report = json_decode($row['report'], true, flags: JSON_THROW_ON_ERROR);
            $draft = json_decode($row['draft'], true, flags: JSON_THROW_ON_ERROR);
            // 再次试判时只沿用原题中的输入，手填点和生成点仍由原草稿重新构造。
            if (in_array($draft['keep'], ['all', 'samples'], true)) {
                $kept = $draft['keep'] === 'all' ? $before['cases']
                    : array_filter($before['cases'], static fn(array $case) => $case['sample']);
                if ($kept && count($kept) < count($report['rows'])) {
                    $draft['keep'] = 'previous';
                    $draft['base'] = array_column($kept, 'md5sum_input');
                }
            }
            $this->files->apply($problem, $this->download($pid, $uid, $version), $report['rows'], $this->archive);
            $this->db->update('xmu_problem_build', ['state' => 'applied', 'version' => $version + 1,
                'draft' => json_encode($draft, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'fingerprint' => $this->files->snapshot($pid)['fingerprint'], 'message' => '已应用到题目。'], $key);
            return;
        }
        if (!in_array($action, ['run', 'save'], true)) {
            throw new DomainException('试判状态已变化，请刷新后重试。');
        }
        $run = $action === 'run';
        $draft = self::draft($text);
        if ($run && trim($draft['solution']['code']) === '') {
            throw new DomainException('请先填写标程。');
        }
        if ($run && $this->db->fetchOne("SELECT 1 FROM xmu_problem_build
                WHERE userid = ? AND state IN ('queued','running') LIMIT 1 FOR UPDATE", [$uid])) {
            throw new DomainException('你已有题目在试判，请等它完成后再试。');
        }
        $snapshot = $this->files->snapshot($pid, $run ? $fingerprint : null);
        $values = ['version' => $version + 1, 'state' => $run ? 'queued' : 'draft',
            'fingerprint' => $snapshot['fingerprint'], 'draft' => json_encode($draft, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'message' => $run ? '等待试判' : '草稿已保存。', 'report' => null, 'package' => null];
        if ($row) {
            $this->db->update('xmu_problem_build', $values, $key);
        } else {
            $this->db->insert('xmu_problem_build', $key + $values);
        }
    }

    public function download(int $pid, int $uid, int $version): string
    {
        $row = $this->db->fetchAssociative("SELECT package, report, fingerprint FROM xmu_problem_build
            WHERE probid = ? AND userid = ? AND version = ? AND state IN ('ready','applied')", [$pid, $uid, $version]);
        if (!$row || !$row['package'] || hash('sha256', $row['package']) !== (json_decode($row['report'], true)['digest'] ?? null)) {
            throw new DomainException('没有可用的题包，请先完成试判。');
        }
        $this->files->snapshot($pid, $row['fingerprint']);
        return $row['package'];
    }
}
