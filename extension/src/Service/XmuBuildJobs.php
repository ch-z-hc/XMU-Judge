<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\Problem;
use Doctrine\DBAL\{ArrayParameterType, Connection, ParameterType};
use DomainException;

/** 每名作者对每道题保存一份草稿。版本号用于拒绝旧标签页的写入和已取消的任务结果。 */
final class XmuBuildJobs
{
    public const LABELS = [
        'verified' => ['验题通过', '已用当前题目的全部测试数据验题通过'],
        'applied' => ['验题通过', '已将通过验题的数据应用到当前题目'],
        'ready' => ['草稿通过', '仅本人的验题草稿通过，当前题目数据未更改'],
        'unverified' => ['待复检', '请按当前要求补齐验题材料并重新验题'],
        'review' => ['待核对', '本次验题未完成'],
        'stale' => ['需重新验题', '当前版本与上次验题时不同'],
        'failed' => ['验题未通过', '打开验题报告查看原因'],
        'queued' => ['等待验题', '验题任务正在排队'],
        'running' => ['验题中', '正在检查程序和测试数据'],
    ];

    private const MAX_DRAFT = 4 * 1024 * 1024;
    // 锁定的旧点摘要最多 100 项，另留请求编号的空间。内部字段不占用作者的草稿额度。
    private const MAX_METADATA = 4096;
    private const PRIVATE_CHECKER = "(JSON_CONTAINS_PATH(draft, 'one', '$.checker')
        OR COALESCE(JSON_VALUE(report, '$.privateChecker'), 0))";

    public function __construct(
        private readonly Connection $db,
        private readonly XmuBuildFiles $files,
        private readonly XmuProblemArchive $archive,
        private readonly XmuProblemAccess $access,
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
        if (array_key_exists('checker', $input)) {
            $draft['checker'] = XmuProblemTrial::checkerSpec($input['checker']);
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

    /** 旧报告仍可查看、下载和补点，只有新版实测记录才能确认当前题目通过。 */
    private static function verification(string $state, array $report, bool $private): array
    {
        $proof = $report['qualification'] ?? null;
        $missing = !empty($report['passed']) && ($proof['rule'] ?? null) === XmuReviewEvidence::RULE
            && is_bool($proof['current'] ?? null) && is_array($proof['missing'] ?? null) && array_is_list($proof['missing'])
            && in_array($proof['comparison'] ?? '', ['standard', 'existing', 'custom'], true)
            ? $proof['missing'] : ['本轮 AI 检查'];
        $state = match (true) {
            (bool)$missing => 'unverified',
            $private => 'ready',
            $state === 'applied' => 'applied',
            !empty($report['currentData']) && !empty($proof['current']) => 'verified',
            default => 'ready',
        };
        return compact('state', 'missing');
    }

    /** 列表和详情可传入已核对的公开题号。刷新时按题库归档范围重查，不接受客户端指定的公开范围。 */
    public function indicators(int $uid, array $pids, ?array $publicPids = null): array
    {
        if (!$pids) {
            return [];
        }
        $publicPids ??= $this->access->publicProblemIds($pids);
        // 只读取判定所需的证据。其他账号的草稿、任务进度和失败报告不参与展示。
        $jobs = $this->db->fetchAllAssociative(
            "SELECT b.probid, b.userid, a.userid AS author, version, state, fingerprint, JSON_VALUE(report, '$.passed') AS passed,
                    JSON_VALUE(report, '$.currentData') AS currentData, JSON_EXTRACT(report, '$.qualification') AS qualification,
                    CASE WHEN state IN ('ready', 'applied') THEN " . self::PRIVATE_CHECKER . " END AS private_checker
               FROM xmu_problem_build b LEFT JOIN xmu_problem_author a ON a.probid = b.probid
              WHERE b.probid IN (?) AND NOT EXISTS (SELECT 1 FROM xmu_problem_deleted d WHERE d.probid = b.probid)
                AND (b.userid = ? OR (b.probid IN (?) AND state IN ('ready', 'applied')))
                AND state IN ('ready', 'applied', 'failed', 'queued', 'running', 'draft')",
            [$pids, $uid, $publicPids], [ArrayParameterType::INTEGER, ParameterType::INTEGER, ArrayParameterType::INTEGER]
        );
        $actors = $this->access->trialActors(array_unique(array_column($jobs, 'userid')));
        $jobs = array_filter($jobs, static fn(array $job) => isset($actors[$job['userid']])
            && ($actors[$job['userid']]['admin'] || $job['author'] === $job['userid']));
        $blocked = XmuAssistJobs::blockedVersions($this->db, array_keys($actors), array_unique(array_column($jobs, 'probid')));
        $states = $pending = [];
        foreach ($jobs as $job) {
            $pid = (int)$job['probid'];
            $owner = (int)$job['userid'];
            $block = $blocked[$owner][$pid] ?? null;
            $state = ($block['version'] ?? null) === (int)$job['version'] ? $block['state'] : $job['state'];
            if (in_array($state, ['queued', 'running'], true) || $job['state'] === 'draft') {
                if ($owner === $uid && $state !== 'draft') {
                    $states[$pid] = $state;
                }
            } else {
                $pending[$pid][] = [$job, $state];
            }
        }
        $versions = $this->files->fingerprints(array_keys($pending));
        foreach ($pending as $pid => $reports) {
            foreach ($reports as [$job, $state]) {
                if ($job['fingerprint'] !== ($versions[$pid] ?? null)) {
                    $state = 'stale';
                } elseif (in_array($state, ['ready', 'applied'], true)) {
                    $job['qualification'] = json_decode($job['qualification'] ?? 'null', true);
                    $state = self::verification($state, $job, (bool)$job['private_checker'])['state'];
                }
                $mine = (int)$job['userid'] === $uid;
                if (in_array($state, ['verified', 'applied'], true)) {
                    // 公开题任一有效结论即可亮绿勾。对外不区分谁验过、是否应用过数据。
                    $states[$pid] = $mine ? $state : 'verified';
                    if ($mine) {
                        break;
                    }
                } elseif ($mine) {
                    $states[$pid] ??= $state;
                }
            }
        }
        return $states;
    }

    private function blocked(int $pid, int $uid, int $version): bool
    {
        return (XmuAssistJobs::blockedVersions($this->db, [$uid], [$pid])[$uid][$pid]['version'] ?? null) === $version;
    }

    public function status(int $pid, int $uid, bool $withDraft = false, ?string $principal = null, ?array $snapshot = null): array
    {
        $row = $this->db->fetchAssociative("SELECT version, state, message, report, fingerprint,
                   package IS NOT NULL AS packed, JSON_VALUE(draft, '$.lastRequest') AS lastRequest, "
            . self::PRIVATE_CHECKER . ' AS private_checker'
            . ($withDraft ? ', draft' : ($principal !== null ? ", IF(state = 'ready', draft, NULL) AS draft" : ''))
            . ' FROM xmu_problem_build WHERE probid = ? AND userid = ?', [$pid, $uid]);
        if (!$row) {
            return ['version' => 0, 'state' => 'new', 'message' => '', 'report' => null, 'lastRequest' => null];
        }
        $row['version'] = (int)$row['version'];
        $row['report'] = json_decode($row['report'] ?? 'null', true);
        if (!empty($row['report']['preparing']) && in_array($row['state'], ['queued', 'running'], true)) {
            $row['preparing'] = true;
        }
        if ($principal !== null && !in_array($row['state'], ['queued', 'running'], true)) {
            $snapshot ??= $this->files->snapshot($pid);
            $row['stale'] = $snapshot['fingerprint'] !== $row['fingerprint'];
        }
        if ($row['private_checker'] && in_array($row['state'], ['ready', 'applied'], true)) {
            $row['state'] = 'ready';
            $row['report']['privateChecker'] = $row['report']['reportOnly'] = true;
            $row['report']['currentData'] = false;
        }
        if (in_array($row['state'], ['ready', 'applied'], true)) {
            $row['verification'] = self::verification($row['state'], $row['report'] ?? [], (bool)$row['private_checker']);
            $row['blockPrevious'] = $this->blocked($pid, $uid, $row['version']);
            if ($row['state'] === 'ready' && $principal !== null && !$row['stale']) {
                $plan = $this->appendPlan($pid, $uid, $principal, $snapshot, $row);
                if ($plan) {
                    unset($row['report']['prepareError']);
                    $row['append'] = $plan;
                } elseif (!$row['private_checker'] && !empty($row['report']['reportOnly'])
                    && $row['verification']['state'] !== 'verified') {
                    $reason = match (true) {
                        $snapshot['testBytes'] >= XmuProblemArchive::MAX_TOTAL_BYTES => '原题数据已达 256 MiB，无法追加正式点。',
                        count($snapshot['cases']) >= 100 => '原题已有至少 100 个测试点，验题页无法追加。',
                        default => $row['report']['packageError'] ?? '',
                    };
                    if ($reason !== '') {
                        $row['verification']['reason'] = $reason;
                    }
                }
            }
            $row['report']['currentData'] = !empty($row['report']['currentData']);
        }
        unset($row['private_checker'], $row['packed'], $row['report']['qualification'], $row['report']['review']);
        if ($withDraft) {
            $row['draft'] = json_decode($row['draft'], true, flags: JSON_THROW_ON_ERROR);
            unset($row['draft']['lastRequest']);
        } else {
            unset($row['draft']);
        }
        return $row;
    }

    private function appendPlan(int $pid, int $uid, string $principal, array $snapshot, array $row): ?array
    {
        $report = $row['report'];
        // 仅旧版增量包的 8 MiB 限制已解除，实际复核仍须本人发起。
        if (!$row['packed'] && ($report['reportOnly'] ?? false) === true
            && !isset($report['additionDigest']) && !isset($report['digest'])
            && ($report['prepareError'] ?? '') === '压缩包超过 8 MiB，请减少本次新增数据。') {
            unset($report['prepareError']);
        }
        if (empty($report['passed']) || !empty($report['preparing']) || !empty($report['privateChecker'])
            || !empty($report['prepareError']) || !is_bool($report['reportOnly'] ?? null)
            || (!$report['reportOnly'] && $this->access->permissions($pid, $uid, true)[2])) {
            return null;
        }
        $draft = json_decode($row['draft'], true, flags: JSON_THROW_ON_ERROR);
        if (isset($draft['checker']) || !($count = XmuBuildFiles::additions($snapshot, $draft, $report))) {
            return null;
        }
        $prepared = (bool)$row['packed'];
        $digest = $report[$report['reportOnly'] ? 'additionDigest' : 'digest'] ?? null;
        if ($prepared !== is_string($digest) || (!$prepared && !$report['reportOnly'])) {
            return null;
        }
        $binding = hash('sha256', serialize([(int)$row['version'], $row['fingerprint'], $row['draft'], $row['report'], $count]));
        return compact('count', 'prepared') + $this->access->appendPolicy($pid, $uid, $principal, $binding);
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

    /** 下次重建时，草稿中的手填和生成点仍由原程序产生，不能再沿用一份。 */
    private static function rebase(array $draft, array $snapshot, bool $linked): array
    {
        if ($linked) {
            $draft['manual'] = array_values(array_filter($draft['manual'], static fn(array $c) => !$c['sample']));
        }
        $base = [];
        foreach ($snapshot['cases'] as $case) {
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
        return $draft;
    }

    /** 只用服务器保存的通过稿。准备只入本地队列，追加须重新确认这次复核过的文件。 */
    private function append(Problem $problem, int $uid, array $row, string $action, string $fingerprint, string $requestId,
                            array $confirmation): void
    {
        $pid = $problem->getProbid();
        $key = ['probid' => $pid, 'userid' => $uid];
        $version = (int)$row['version'];
        if ($requestId === '' || $row['state'] !== 'ready' || $fingerprint !== $row['fingerprint']
            || $this->blocked($pid, $uid, $version)) {
            throw new DomainException('本次验题不可追加，请刷新后核对。');
        }
        $snapshot = $this->files->snapshot($pid, $fingerprint);
        $row['report'] = $report = json_decode($row['report'], true, flags: JSON_THROW_ON_ERROR);
        $plan = $this->appendPlan($pid, $uid, $confirmation['principal'], $snapshot, $row);
        if (!$plan || $plan['reason'] || $plan['count'] !== $confirmation['count']
            || !hash_equals($plan['approval'], $confirmation['approval']) || $plan['prepared'] !== ($action === 'append')) {
            throw new DomainException(($plan['reason'] ?? '') ?: '补充数据或确认范围已变化，请刷新后核对。');
        }
        $draft = self::draft($row['draft']);
        if ($action === 'prepare') {
            unset($report['prepareError']);
            $report['preparing'] = true;
            $this->db->update('xmu_problem_build', ['state' => 'queued', 'version' => $version + 1,
                'draft' => self::encode($draft, $requestId), 'report' => XmuAssistJobs::encode($report),
                'message' => '等待本机复核补充数据'], $key);
            return;
        }
        if (!$confirmation['confirmed']) {
            throw new DomainException('请先确认追加正式点。');
        }
        $package = $this->db->fetchOne('SELECT package FROM xmu_problem_build WHERE probid = ? AND userid = ?', [$pid, $uid]);
        $pairs = $this->files->additionPairs($snapshot, $draft, $report, $package);
        if (!$pairs || count($pairs) !== $plan['count']) {
            throw new DomainException('可追加的正式点数与确认时不一致。');
        }
        $draft = self::rebase($draft, $snapshot, XmuProblemArchive::linkedSamples($problem));
        $this->archive->appendCases($problem, $pairs, false, verified: true);
        $report['currentData'] = true;
        $report['appended'] = count($pairs);
        unset($report['additionDigest']);
        $this->db->update('xmu_problem_build', ['state' => 'applied', 'version' => $version + 1,
            'draft' => self::encode($draft, $requestId), 'report' => XmuAssistJobs::encode($report),
            'fingerprint' => $this->files->snapshot($pid)['fingerprint'], 'message' => '已追加 ' . count($pairs) . ' 个正式点。']
            + ($report['reportOnly'] ? ['package' => null] : []), $key);
    }

    /** 调用方已在同一事务中锁定题目并复核编辑权限。 */
    public function change(Problem $problem, int $uid, int $version, string $action, string $text, string $fingerprint,
                           string $requestId = '', bool $reviewed = false, bool $removeChecker = false, ?array $append = null,
                           ?array $review = null): void
    {
        if ($requestId !== '' && !preg_match('/\A[a-zA-Z0-9_-]{16,64}\z/', $requestId)) {
            throw new DomainException('请求标识无效，请刷新页面。');
        }
        $pid = $problem->getProbid();
        $key = ['probid' => $pid, 'userid' => $uid];
        $this->db->fetchOne('SELECT userid FROM user WHERE userid = ? FOR UPDATE', [$uid]);
        $row = $this->db->fetchAssociative('SELECT version, state, fingerprint, report, draft, package IS NOT NULL AS packed FROM xmu_problem_build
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
                throw new DomainException('正在验题，请等待完成或先取消任务。');
            }
            $report = json_decode($row['report'] ?? 'null', true);
            $preparing = !empty($report['preparing']);
            unset($report['preparing']);
            $this->db->update('xmu_problem_build', ['state' => $preparing ? 'ready' : 'draft', 'version' => $version + 1,
                'draft' => self::encode(json_decode($row['draft'], true, flags: JSON_THROW_ON_ERROR), $requestId),
                'message' => $preparing ? '复核已取消，原验题结果已保留。' : '验题已取消，草稿已保留。',
                'report' => $preparing ? XmuAssistJobs::encode($report) : null], $key);
            return;
        }
        if ($row && $append !== null && in_array($action, ['prepare', 'append'], true)) {
            $this->append($problem, $uid, $row, $action, $fingerprint, $requestId, $append);
            return;
        }
        if ($action === 'apply' && ($row['state'] ?? '') === 'ready') {
            $before = $this->files->snapshot($pid, $row['fingerprint']);
            $report = json_decode($row['report'], true, flags: JSON_THROW_ON_ERROR);
            $draft = json_decode($row['draft'], true, flags: JSON_THROW_ON_ERROR);
            if ($before['reportOnly'] || !empty($report['reportOnly']) || !empty($report['privateChecker']) || isset($draft['checker'])) {
                throw new DomainException('本题仅生成验题报告，不能替换测试数据。');
            }
            $draft = self::rebase($draft, $before, XmuProblemArchive::linkedSamples($problem));
            $this->files->apply($problem, $this->download($pid, $uid, $version), $report['rows'], $this->archive);
            $this->db->update('xmu_problem_build', ['state' => 'applied', 'version' => $version + 1,
                'draft' => self::encode($draft, $requestId),
                'fingerprint' => $this->files->snapshot($pid)['fingerprint'], 'message' => '已应用到题目。'], $key);
            return;
        }
        if (!in_array($action, ['run', 'save'], true)) {
            throw new DomainException('验题状态已变化，请刷新后重试。');
        }
        $run = $action === 'run';
        $draft = self::draft($text);
        $previous = $row ? json_decode($row['draft'], true, flags: JSON_THROW_ON_ERROR)['checker'] ?? null : null;
        if (!$previous && isset($draft['checker']) && !$reviewed) {
            throw new DomainException('请先复核并采纳通过自测的判题器。');
        }
        if ($previous && $previous !== ($draft['checker'] ?? null) && (!$removeChecker || isset($draft['checker']))) {
            throw new DomainException('草稿已有判题器，请先确认移除后再验题。');
        }
        if ($run && trim($draft['solution']['code']) === '') {
            throw new XmuTrialException('请先填写标程。', ['source' => 'solution']);
        }
        if ($run && !$reviewed && $this->db->fetchOne("SELECT 1 FROM xmu_problem_build
                WHERE userid = ? AND state IN ('queued','running') LIMIT 1 FOR UPDATE", [$uid])) {
            throw new DomainException('你已有题目在验题，请等它完成后再试。');
        }
        $snapshot = $this->files->snapshot($pid, $run ? $fingerprint : null);
        if (isset($draft['checker']) && $snapshot['checker'] !== null) {
            throw new DomainException('本题已有正式判题规则，请先移除草稿判题器。');
        }
        // AI 在后台交接，计划错误由验题进程写入报告，保留出错的字段和序号。
        if ($run && !$reviewed) {
            $existing = $this->files->existing($snapshot, $pid, $draft, XmuProblemArchive::linkedSamples($problem));
            XmuProblemTrial::validatePlan($draft, $existing);
        }
        $values = ['version' => $version + 1, 'state' => $run ? 'queued' : 'draft',
            'fingerprint' => $snapshot['fingerprint'], 'draft' => self::encode($draft, $requestId),
            'message' => $run ? '等待验题' : '草稿已保存。', 'package' => null,
            'report' => $run && $reviewed && $review ? XmuAssistJobs::encode(['review' => $review]) : null];
        if ($row) {
            $this->db->update('xmu_problem_build', $values, $key);
        } else {
            $this->db->insert('xmu_problem_build', $key + $values);
        }
    }

    public function download(int $pid, int $uid, int $version): string
    {
        $row = $this->db->fetchAssociative("SELECT state, package, report, fingerprint FROM xmu_problem_build
            WHERE probid = ? AND userid = ? AND version = ? AND state IN ('ready','applied')
            AND NOT " . self::PRIVATE_CHECKER, [$pid, $uid, $version]);
        $report = json_decode($row['report'] ?? 'null', true);
        if (!$row || !$row['package'] || !empty($report['reportOnly']) || hash('sha256', $row['package']) !== ($report['digest'] ?? null)) {
            throw new DomainException('没有可用的题包，请先完成验题。');
        }
        if ($row['state'] === 'ready' && $this->blocked($pid, $uid, $version)) {
            throw new DomainException('本次验题未完成，请先核对检查结果。');
        }
        if ($this->files->snapshot($pid, $row['fingerprint'])['reportOnly']) {
            throw new DomainException('本题仅生成验题报告，不能下载题包。');
        }
        return $row['package'];
    }
}
