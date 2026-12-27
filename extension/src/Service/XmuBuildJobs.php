<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\Problem;
use Doctrine\DBAL\Connection;
use DomainException;

/** 每名作者对每道题保存一份草稿。版本号用于拒绝旧标签页的写入和已取消的任务结果。 */
final class XmuBuildJobs
{
    private const MAX_DRAFT = 4 * 1024 * 1024;
    // 锁定的旧点摘要最多 100 项，另留请求编号的空间。内部字段不占用作者的草稿额度。
    private const MAX_METADATA = 4096;

    public function __construct(
        private readonly Connection $db,
        private readonly XmuBuildFiles $files,
        private readonly XmuProblemArchive $archive,
    ) {}

    public static function draft(string $text): array
    {
        if (strlen($text) > self::MAX_DRAFT + self::MAX_METADATA) {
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
        if (strlen($text) > self::MAX_DRAFT) {
            $content = $draft;
            unset($content['base']);
            if (strlen(json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) > self::MAX_DRAFT) {
                throw new DomainException('草稿超过 4 MiB，请使用生成器构造大数据。');
            }
        }
        return $draft;
    }

    public function status(int $pid, int $uid, bool $withDraft = false): array
    {
        $row = $this->db->fetchAssociative("SELECT version, state, message, report, fingerprint, JSON_VALUE(draft, '$.lastRequest') AS lastRequest"
            . ($withDraft ? ', draft' : '') . ' FROM xmu_problem_build WHERE probid = ? AND userid = ?', [$pid, $uid]);
        if (!$row) {
            return ['version' => 0, 'state' => 'new', 'message' => '', 'report' => null, 'lastRequest' => null];
        }
        $row['version'] = (int)$row['version'];
        $row['report'] = json_decode($row['report'] ?? 'null', true);
        if ($withDraft) {
            $row['draft'] = json_decode($row['draft'], true, flags: JSON_THROW_ON_ERROR);
            unset($row['draft']['lastRequest']);
        }
        return $row;
    }

    /** 只读交接只提供本人的源文件。手填点、运行参数、评测报告和题包均留在私有草稿中。 */
    public function programs(int $pid, int $uid): array
    {
        $text = $this->db->fetchOne(
            'SELECT draft FROM xmu_problem_build WHERE probid = ? AND userid = ?', [$pid, $uid]
        );
        if ($text === false) {
            return [];
        }
        $draft = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        $names = ['solution' => '标程', 'generator' => '生成器', 'validator' => '输入校验器'];
        foreach ($draft['trials'] as $i => $trial) {
            $key = 'trial-' . ($i + 1);
            $names[$key] = ['ac' => '正解', 'wa' => '错解', 'tle' => '慢解'][$trial['expected']] . ' ' . ($i + 1);
            $draft[$key] = $trial;
        }
        $files = [];
        foreach ($names as $key => $name) {
            $source = $draft[$key];
            if ($source['code'] === '') {
                continue;
            }
            $files[$key] = [
                'name' => $name,
                'language' => ['cpp' => 'C++17', 'cpp23' => 'C++23', 'py3' => 'Python 3'][$source['lang']],
                'filename' => $key . ($source['lang'] === 'py3' ? '.py' : '.cpp'),
                'code' => $source['code'],
            ];
        }
        return $files;
    }

    private static function encode(array $draft, string $requestId): string
    {
        $draft['lastRequest'] = $requestId;
        $text = json_encode($draft, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($text) > self::MAX_DRAFT + self::MAX_METADATA) {
            throw new DomainException('草稿超过 4 MiB，请使用生成器构造大数据。');
        }
        return $text;
    }

    /** 旧题确认关联时，只清理当前作者草稿中已经写入的公开样例引用，保留正式点和程序。 */
    public function linkSamples(int $pid, int $uid, array $oldPairs): void
    {
        $row = $this->db->fetchAssociative("SELECT state, draft, version FROM xmu_problem_build
            WHERE probid = ? AND userid = ? AND state NOT IN ('queued', 'running') FOR UPDATE", [$pid, $uid]);
        if (!$row || !$oldPairs) {
            return;
        }
        $original = $draft = json_decode($row['draft'], true, flags: JSON_THROW_ON_ERROR);
        $inputs = [];
        foreach ($oldPairs as [$input, $output]) {
            $inputs[md5($input)] = $output;
        }
        if ($draft['keep'] === 'previous') {
            $draft['base'] = array_values(array_diff($draft['base'], array_keys($inputs)));
            if (!$draft['base']) {
                $draft['keep'] = 'none';
                unset($draft['base']);
            }
        }
        if ($row['state'] === 'applied') {
            $draft['manual'] = array_values(array_filter($draft['manual'], static function (array $case) use ($inputs) {
                $text = str_replace(["\r\n", "\r"], "\n", $case['input']);
                $key = md5(str_ends_with($text, "\n") ? $text : "$text\n");
                return !$case['sample'] || !isset($inputs[$key]) || ($case['output'] !== '' && $case['output'] !== $inputs[$key]);
            }));
        }
        if ($draft !== $original) {
            $this->db->update('xmu_problem_build', ['version' => $row['version'] + 1, 'draft' => self::encode($draft, '')],
                ['probid' => $pid, 'userid' => $uid]);
        }
    }

    /** 调用方已在同一事务中锁定题目并复核编辑权限。 */
    public function change(Problem $problem, int $uid, int $version, string $action, string $text, string $fingerprint,
                           string $requestId = ''): void
    {
        if ($requestId !== '' && !preg_match('/\A[a-zA-Z0-9_-]{16,64}\z/', $requestId)) {
            throw new DomainException('请求标识无效，请刷新页面。');
        }
        $pid = $problem->getProbid();
        $key = ['probid' => $pid, 'userid' => $uid];
        $this->db->fetchOne('SELECT userid FROM user WHERE userid = ? FOR UPDATE', [$uid]);
        $row = $this->db->fetchAssociative('SELECT version, state, fingerprint, report, draft FROM xmu_problem_build
            WHERE probid = ? AND userid = ? FOR UPDATE', [$pid, $uid]);
        if ($version !== (int)($row['version'] ?? 0)) {
            if ($requestId !== '' && $row && $version + 1 === (int)$row['version']
                && (json_decode($row['draft'], true)['lastRequest'] ?? null) === $requestId) {
                return;
            }
            throw new DomainException('这个草稿已在另一页更新。请先保留当前修改再刷新。');
        }
        if (in_array($row['state'] ?? '', ['queued', 'running'], true)) {
            if ($action !== 'cancel') {
                throw new DomainException('正在试判，请等试判结束或先取消任务。');
            }
            $this->db->update('xmu_problem_build', ['state' => 'draft', 'version' => $version + 1,
                'draft' => self::encode(json_decode($row['draft'], true, flags: JSON_THROW_ON_ERROR), $requestId),
                'message' => '试判已取消，草稿已保留。', 'report' => null], $key);
            return;
        }
        if ($action === 'apply' && ($row['state'] ?? '') === 'ready') {
            $before = $this->files->snapshot($pid, $row['fingerprint']);
            $report = json_decode($row['report'], true, flags: JSON_THROW_ON_ERROR);
            if ($before['reportOnly'] || !empty($report['reportOnly'])) {
                throw new DomainException('本题仅生成试判报告，不能替换测试数据。');
            }
            $draft = json_decode($row['draft'], true, flags: JSON_THROW_ON_ERROR);
            // 已关联的公开样例只由题面维护。重跑只沿用原先选中的旧点，其余用草稿重建。
            $linked = XmuProblemArchive::linkedSamples($problem);
            if ($linked) {
                $draft['manual'] = array_values(array_filter($draft['manual'], static fn(array $c) => !$c['sample']));
            }
            $base = [];
            foreach ($before['cases'] as $case) {
                if ($linked && $case['sample']) {
                    continue;
                }
                if ($draft['keep'] === 'all' || ($draft['keep'] === 'samples' && $case['sample'])
                    || ($draft['keep'] === 'previous' && in_array($case['md5sum_input'], $draft['base'], true))) {
                    $base[] = $case['md5sum_input'];
                }
            }
            unset($draft['base']);
            if (!$draft['manual'] && trim($draft['generator']['code']) === '') {
                $draft['keep'] = 'all';
            } elseif (!$base) {
                $draft['keep'] = 'none';
            } else {
                $draft['keep'] = 'previous';
                $draft['base'] = $base;
            }
            $this->files->apply($problem, $this->download($pid, $uid, $version), $report['rows'], $this->archive);
            $this->db->update('xmu_problem_build', ['state' => 'applied', 'version' => $version + 1,
                'draft' => self::encode($draft, $requestId),
                'fingerprint' => $this->files->snapshot($pid)['fingerprint'], 'message' => '已应用到题目。'], $key);
            return;
        }
        if (!in_array($action, ['run', 'save'], true)) {
            throw new DomainException('试判状态已变化，请刷新后重试。');
        }
        $run = $action === 'run';
        $draft = self::draft($text);
        if ($run && trim($draft['solution']['code']) === '') {
            throw new XmuTrialException('请先填写标程。', ['source' => 'solution']);
        }
        if ($run && $this->db->fetchOne("SELECT 1 FROM xmu_problem_build
                WHERE userid = ? AND state IN ('queued','running') LIMIT 1 FOR UPDATE", [$uid])) {
            throw new DomainException('你已有题目在试判，请等它完成后再试。');
        }
        $snapshot = $this->files->snapshot($pid, $run ? $fingerprint : null);
        if ($run) {
            $existing = $this->files->existing($snapshot, $pid, $draft, XmuProblemArchive::linkedSamples($problem));
            XmuProblemTrial::validatePlan($draft, $existing);
        }
        $values = ['version' => $version + 1, 'state' => $run ? 'queued' : 'draft',
            'fingerprint' => $snapshot['fingerprint'], 'draft' => self::encode($draft, $requestId),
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
        if ($this->files->snapshot($pid, $row['fingerprint'])['reportOnly']) {
            throw new DomainException('本题仅生成试判报告，不能下载题包。');
        }
        return $row['package'];
    }
}
