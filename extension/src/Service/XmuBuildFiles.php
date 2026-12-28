<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\Problem;
use Doctrine\DBAL\{ArrayParameterType, Connection};
use DomainException;
use Symfony\Component\Yaml\Yaml;
use ZipArchive;

/** 验题基于同一版题面、限制和测试点。下载与写回均使用实际通过验题的字节。 */
final class XmuBuildFiles
{
    private const MIB = 1024 * 1024;

    public function __construct(
        private readonly Connection $db,
        private readonly ConfigurationService $config,
    ) {}

    /** 同一份元数据同时用于列表标识和写回校验。保留字段顺序，兼容已保存的版本。 */
    private function versions(array $pids): array
    {
        $types = [ArrayParameterType::INTEGER];
        $problems = $this->db->fetchAllAssociativeIndexed(
            'SELECT p.probid, p.name, p.timelimit, p.memlimit, p.outputlimit, p.types, p.special_run, p.special_compare,
                    p.special_compare_args, p.problemstatement_type, OCTET_LENGTH(s.content) AS size, SHA2(s.content, 256) AS body
               FROM problem p LEFT JOIN problem_statement_content s USING (probid) WHERE p.probid IN (?)', [$pids], $types
        );
        $tests = $files = $comparators = [];
        foreach ($this->db->iterateAssociative(
            'SELECT probid, testcaseid, ranknumber, sample, md5sum_input, md5sum_output
               FROM testcase WHERE probid IN (?) AND deleted = 0 ORDER BY probid, ranknumber', [$pids], $types
        ) as $row) {
            $pid = $row['probid'];
            unset($row['probid']);
            $tests[$pid][] = $row;
        }
        foreach ($this->db->iterateAssociative(
            'SELECT a.probid, a.attachmentid, a.name, OCTET_LENGTH(c.content) AS size, SHA2(c.content, 256) AS digest
               FROM problem_attachment a LEFT JOIN problem_attachment_content c USING (attachmentid)
              WHERE a.probid IN (?) ORDER BY a.probid, a.attachmentid', [$pids], $types
        ) as $row) {
            $pid = $row['probid'];
            unset($row['probid']);
            $files[$pid][] = $row;
        }
        $custom = [];
        foreach ($problems as $pid => $problem) {
            $execid = $problem['special_compare'] ?: $this->config->get('default_compare');
            if ($problem['special_compare'] !== null || $execid !== 'compare' || (string)$problem['special_compare_args'] !== '') {
                $custom[$pid] = $execid;
            }
        }
        // 比较器只读取版本和摘要。源码仅在隔离验题时读取。
        if ($custom) {
            foreach ($this->db->iterateAssociative(
                "SELECT e.execid, e.immutable_execid, f.execfileid, f.filename, OCTET_LENGTH(f.file_content) AS size,
                        SHA2(f.file_content, 256) AS digest
                   FROM executable e JOIN executable_file f USING (immutable_execid)
                  WHERE e.type = 'compare' AND e.execid IN (?) ORDER BY e.execid, f.ranknumber",
                [array_unique($custom)], [ArrayParameterType::STRING]
            ) as $row) {
                $id = $row['execid'];
                unset($row['execid']);
                $comparators[$id][] = $row;
            }
        }
        $versions = [];
        foreach ($problems as $pid => $problem) {
            $problem['memlimit'] = $problem['memlimit'] ?: $this->config->get('memory_limit');
            $problem['outputlimit'] = $problem['outputlimit'] ?: $this->config->get('output_limit');
            $cases = $tests[$pid] ?? [];
            $attachments = $files[$pid] ?? [];
            $checker = null;
            $version = [$problem, $cases, $attachments];
            if (isset($custom[$pid])) {
                $checker = $comparators[$custom[$pid]] ?? [];
                $version[] = [$custom[$pid], $checker];
            }
            $fingerprint = hash('sha256', serialize($version));
            $versions[$pid] = compact('problem', 'cases', 'attachments', 'checker', 'fingerprint');
        }
        return $versions;
    }

    /** @return array<int, string> */
    public function fingerprints(array $pids): array
    {
        $hashes = [];
        foreach (array_chunk($pids, 50) as $batch) {
            foreach ($this->versions($batch) as $pid => $version) {
                $hashes[$pid] = $version['fingerprint'];
            }
        }
        return $hashes;
    }

    public function snapshot(int $pid, ?string $expected = null): array
    {
        $snapshot = $this->versions([$pid])[$pid] ?? null;
        if (!$snapshot) {
            throw new DomainException('找不到这道题。');
        }
        $problem = $snapshot['problem'];
        if ((int)$problem['types'] !== 1 || $problem['special_run']) {
            throw new DomainException('验题仅支持使用默认运行器的普通通过制题目。');
        }
        $cases = $snapshot['cases'];
        $fingerprint = $snapshot['fingerprint'];
        if ($expected !== null && $fingerprint !== $expected) {
            throw new DomainException('题面、限制或数据已更改，请刷新并重新验题。');
        }
        $samples = array_sum(array_column($cases, 'sample'));
        $reportOnly = $snapshot['checker'] !== null || count($cases) > 100;
        $testBytes = 0;
        if (count($cases) <= 100 && $cases) {
            [$total, $largest] = $this->db->fetchNumeric(
                'SELECT SUM(OCTET_LENGTH(c.input) + OCTET_LENGTH(c.output)), MAX(GREATEST(OCTET_LENGTH(c.input), OCTET_LENGTH(c.output)))
                   FROM testcase t JOIN testcase_content c USING (testcaseid) WHERE t.probid = ? AND t.deleted = 0', [$pid]
            );
            $testBytes = (int)$total;
            $reportOnly = $reportOnly || $testBytes > 32 * self::MIB || $largest > 8 * self::MIB;
        }
        return $snapshot + ['probid' => $pid] + compact('samples', 'reportOnly', 'testBytes');
    }

    public function existing(array $snapshot, int $pid, array $draft, bool $linked): array
    {
        $keep = $draft['keep'];
        $base = $draft['base'] ?? [];
        if ($linked && $keep === 'none') {
            $keep = 'samples';
        }
        if ($keep === 'none') {
            return [];
        }
        $selected = [];
        $remaining = array_fill_keys($base, true);
        $sampleNumber = 0;
        foreach ($snapshot['cases'] as $row) {
            $sample = (bool)$row['sample'];
            if ($sample) {
                ++$sampleNumber;
            }
            if (($keep === 'samples' && !$sample) || ($keep === 'previous' && !($linked && $sample)
                    && !in_array($row['md5sum_input'], $base, true))) {
                continue;
            }
            $selected[$row['testcaseid']] = compact('sample', 'sampleNumber') + $row;
            unset($remaining[$row['md5sum_input']]);
        }
        if ($keep === 'previous' && $remaining) {
            throw new DomainException('上次沿用的数据已更改，请重新选择沿用范围。');
        }
        // 普通题一次取回所选文件，允许在排队前提示重复输入。只出报告的大题改由后台逐点读取。
        $pairs = $selected && !$snapshot['reportOnly'] ? $this->readPairs($pid, $selected) : [];
        $cases = [];
        foreach ($selected as $id => $row) {
            $cases[] = ['sample' => $row['sample'], 'sampleNumber' => $row['sampleNumber']]
                + ($pairs[$id] ?? ['inputDigest' => $row['md5sum_input'], 'load' => fn() => $this->readPairs($pid, [$id => $row])[$id]]);
        }
        return $cases;
    }

    /** 旧建议没有结构化冲突定位。只与实际沿用的点比对，状态查询不加载整题或答案。 */
    public function retainedDuplicate(array $snapshot, array $draft, int $manualCount, bool $linked): ?int
    {
        $pid = $snapshot['probid'];
        $existing = $this->existing(['reportOnly' => true] + $snapshot, $pid, $draft, $linked);
        if (!$existing || count($existing) > 100) {
            return null;
        }
        $indices = $exact = [];
        foreach (array_slice($draft['manual'], $manualCount, null, true) as $i => $case) {
            $input = str_replace(["\r\n", "\r"], "\n", $case['input']);
            $key = XmuProblemTrial::inputKey($input);
            if (isset($indices[$key]) || $case['sample']) {
                return null;
            }
            $indices[$key] = $i + 1;
            $exact[md5(str_ends_with($input, "\n") ? $input : $input . "\n")] = $i + 1;
        }
        // 按复测顺序，摘要命中前的短输入仍须核对空白差异。
        usort($existing, static fn($a, $b) => $b['sample'] <=> $a['sample']);
        $digests = [];
        $match = null;
        foreach (array_column($existing, 'inputDigest') as $digest) {
            if (isset($exact[$digest])) {
                $match = $exact[$digest];
                break;
            }
            $digests[] = $digest;
        }
        if (!$digests) {
            return $match;
        }
        foreach ($this->db->iterateColumn(
            'SELECT c.input FROM testcase t JOIN testcase_content c USING (testcaseid)
              WHERE t.probid = ? AND t.deleted = 0 AND t.md5sum_input IN (?)
                AND OCTET_LENGTH(c.input) <= 65536 ORDER BY t.sample DESC, t.ranknumber',
            [$pid, $digests], [1 => ArrayParameterType::STRING]
        ) as $input) {
            $index = $indices[XmuProblemTrial::inputKey($input)] ?? null;
            if ($index !== null) {
                return $index;
            }
        }
        return $match;
    }

    private function readPairs(int $pid, array $selected): array
    {
        $pairs = $this->db->fetchAllAssociativeIndexed(
            'SELECT t.testcaseid, c.input, c.output FROM testcase t JOIN testcase_content c USING (testcaseid)
              WHERE t.probid = ? AND t.testcaseid IN (?) AND t.deleted = 0
                AND OCTET_LENGTH(c.input) <= ? AND OCTET_LENGTH(c.output) <= ?',
            [$pid, array_keys($selected), 32 * self::MIB, XmuProblemTrial::OUTPUT_LIMIT], [1 => ArrayParameterType::INTEGER]
        );
        foreach ($selected as $id => $row) {
            $pair = $pairs[$id] ?? null;
            if (!isset($pair['input'], $pair['output']) || md5($pair['input']) !== $row['md5sum_input']
                || md5($pair['output']) !== $row['md5sum_output']) {
                throw new DomainException('原测试数据已变化、不完整或超出验题限制（输入 32 MiB，答案 64 MiB）。');
            }
        }
        return $pairs;
    }

    /** 私有提交与验题均只编译当前题目绑定的比较器，不执行题包的构建脚本。 */
    public function problemChecker(array $snapshot, XmuBuildSandbox $sandbox, callable $progress): ?\Closure
    {
        if ($snapshot['checker'] === null) {
            return null;
        }
        $p = $snapshot['problem'];
        $sources = array_values(array_filter($snapshot['checker'], static fn(array $f) => $f['filename'] !== 'build'));
        if (count($sources) !== 1 || !preg_match('/\.(?:cc|cpp|cxx)$/iD', $sources[0]['filename'])
            || $sources[0]['size'] > 128 * 1024) {
            throw new DomainException('本题比较器须为不超过 128 KiB 的单个 C++ 源文件。请检查原评测配置。');
        }
        $source = $sources[0];
        $code = $this->db->fetchOne('SELECT file_content FROM executable_file WHERE execfileid = ? AND immutable_execid = ?',
            [$source['execfileid'], $source['immutable_execid']]);
        if (!is_string($code) || hash('sha256', $code) !== $source['digest'] || !mb_check_encoding($code, 'UTF-8')) {
            throw new DomainException('比较器已变化或源码编码有误，请检查后重新验题。');
        }
        $args = preg_split('/[ \t\n]+/', (string)$p['special_compare_args'], -1, PREG_SPLIT_NO_EMPTY);
        $progress('正在编译题目比较器');
        return $sandbox->checker($code, $args);
    }

    public function trial(array $snapshot, int $pid, array $draft, bool $linked, XmuBuildSandbox $sandbox,
                          XmuProblemTrial $trial, callable $progress, ?array $recovery = null): array
    {
        $p = $snapshot['problem'];
        $private = isset($draft['checker']);
        if ($private && $snapshot['checker'] !== null) {
            throw new XmuTrialException('题目已有判题规则，请移除草稿判题器后重新验题。',
                ['source' => 'checker'], ['kind' => 'checker_invalid']);
        }
        $existing = [];
        if ($recovery === null) {
            // 原题逐点核对，只让本轮新增内容占用生成额度。
            $existing = $this->existing(['reportOnly' => true] + $snapshot, $pid, $draft, $linked);
            XmuProblemTrial::validatePlan($draft, $existing);
        }
        $checker = null;
        if ($private) {
            $progress('正在编译草稿判题器');
            try {
                $checker = $sandbox->checker($draft['checker']['code'], []);
            } catch (DomainException) {
                throw new XmuTrialException('草稿判题器编译失败，请核对程序。', ['source' => 'checker'], ['kind' => 'checker_failed']);
            }
        } else {
            $checker = $this->problemChecker($snapshot, $sandbox, $progress);
        }
        $reportOnly = $private || $snapshot['reportOnly'] || $recovery !== null;
        $result = $trial->run($draft, $existing, (float)$p['timelimit'], (int)ceil($p['memlimit'] / 1024),
            $sandbox->compile(...), $progress, (int)$p['outputlimit'] * 1024, $checker, $reportOnly, $recovery);
        $progress('正在核对评测结果');
        if ($recovery !== null) {
            return $result;
        }
        $result['report']['reportOnly'] = $reportOnly = $reportOnly || !empty($result['report']['incremental']);
        if ($private) {
            $result['report']['privateChecker'] = true;
            $result['report']['checkerTests'] = count($draft['checker']['tests']);
        }
        $retained = count($existing);
        if (!$private && $result['report']['passed'] && empty($draft['aiReview']) && $retained < count($snapshot['cases'])) {
            $retained += $this->matchRebuilt($snapshot, $draft, $result);
        }
        $result['report']['currentData'] = !$private && $result['report']['passed']
            && $retained === count($snapshot['cases']) && ($retained === count($result['report']['rows'])
                || ($reportOnly && self::verifiedOriginal($result['report'])));
        return $result;
    }

    /** 追加后仍从手填内容和生成器重建这些点。输入与答案都逐字节一致时才计入原题。 */
    private function matchRebuilt(array $snapshot, array $draft, array &$result): int
    {
        $remaining = [];
        foreach ($snapshot['cases'] as $old) {
            if (!$old['sample'] && !in_array($old['md5sum_input'], $draft['base'] ?? [], true)) {
                $remaining[$old['md5sum_input']] = $old;
            }
        }
        $matched = 0;
        foreach (self::extraRows($result['report']) as $i => $row) {
            $case = $result['additions'][$i] ?? $result['cases'][$i];
            $hash = md5($case['input']);
            $old = $remaining[$hash] ?? null;
            if (!$old || md5($case['output']) !== $old['md5sum_output']) {
                continue;
            }
            $id = $old['testcaseid'];
            $pair = $this->readPairs($snapshot['probid'], [$id => $old])[$id];
            if ($case['input'] === $pair['input'] && $case['output'] === $pair['output']) {
                $result['report']['rows'][$i]['previous'] = true;
                unset($result['additions'][$i], $remaining[$hash]);
                ++$matched;
            }
        }
        return $matched;
    }

    /** 正解已全通过，错解与慢解也须在原题正式点命中。 */
    private static function verifiedOriginal(array $report): bool
    {
        $needed = array_diff($report['expected'], ['AC']);
        foreach ($report['rows'] as $row) {
            if ($row['target']['source'] !== 'keep' && empty($row['previous'])) {
                continue;
            }
            foreach ($needed as $index => $expected) {
                if ($row['results'][$index]['verdict'] === $expected) {
                    unset($needed[$index]);
                }
            }
            if (!$needed) {
                return true;
            }
        }
        return false;
    }

    public static function extraRows(array $report): array
    {
        return array_filter($report['rows'], static fn(array $row) => !$row['sample'] && empty($row['previous'])
            && in_array($row['target']['source'], ['manual', 'seeds', 'generator'], true));
    }

    public static function additions(array $snapshot, array $draft, array $report): int
    {
        $rows = $report['rows'] ?? [];
        $expected = array_merge(['AC'], array_map('strtoupper', array_column($draft['trials'] ?? [], 'expected')));
        if (($report['passed'] ?? false) !== true || ($report['expected'] ?? null) !== $expected
            || !empty($report['prepareError']) || !empty($report['privateChecker'])
            || isset($draft['checker']) || ($report['reportOnly'] ?? false) !== ($snapshot['reportOnly'] || !empty($report['incremental']))
            || count($rows) > 100 || count($rows) <= count($snapshot['cases'])
            || ($snapshot['testBytes'] ?? 0) >= XmuProblemArchive::MAX_TOTAL_BYTES) {
            return 0;
        }
        $samples = $original = 0;
        $needed = array_diff($expected, ['AC']);
        foreach ($rows as $row) {
            $source = $row['target']['source'] ?? '';
            if (($row['sample'] ?? null) !== ($source === 'sample')
                || !in_array($source, ['sample', 'keep', 'manual', 'seeds', 'generator'], true)) {
                return 0;
            }
            foreach ($expected as $i => $want) {
                $verdict = $row['results'][$i]['verdict'] ?? null;
                if (!$verdict || ($want === 'AC' && $verdict !== 'AC')) {
                    return 0;
                }
                if (!$row['sample'] && $want === $verdict) {
                    unset($needed[$i]);
                }
            }
            $samples += (int)$row['sample'];
            if ($row['sample'] || $source === 'keep' || !empty($row['previous'])) {
                ++$original;
            } elseif (!isset($row['inputBytes'], $row['input'], $row['output'])
                || ($source !== 'manual' && !isset($row['inputHash']))) {
                return 0;
            }
        }
        return !$needed && $samples === $snapshot['samples'] && $original === count($snapshot['cases']) ? count($rows) - $original : 0;
    }

    /** 旧报告不含完整文件。只重建缺失的新增输入，并仅对缺答案的点复核程序。 */
    public function recoverAdditions(array $snapshot, array $draft, array $report, XmuBuildSandbox $sandbox,
                                     XmuProblemTrial $trial, callable $progress): array
    {
        if (empty($report['reportOnly']) || !self::additions($snapshot, $draft, $report)) {
            throw new DomainException('原验题报告不完整，请重新验题。');
        }
        $rows = self::extraRows($report);
        $generate = static function (string $line, array $args) use ($sandbox, $snapshot, $draft, $progress, &$generator): array {
            $progress('正在恢复新增正式点的输入');
            $generator ??= $sandbox->compile($draft['generator'], '生成器', ['source' => 'generator']);
            $p = $snapshot['problem'];
            return $generator($line . "\n", $args, (float)$p['timelimit'], (int)ceil($p['memlimit'] / 1024));
        };
        $cases = XmuProblemTrial::recover($draft, $rows, $generate);
        unset($generate, $generator);
        $missing = array_filter($cases, static fn(array $case) => $case['output'] === null);
        if ($missing) {
            $before = ['rows' => array_values(array_intersect_key($rows, $missing))] + $report;
            // 无旧答案摘要时要求两次完整输出一致，并核对每一项先前的判定。
            for ($pass = 0; $pass < 2; ++$pass) {
                $result = $this->trial($snapshot, $snapshot['probid'], $draft, false, $sandbox, $trial, $progress, $missing);
                if (!self::sameVerification($before, $result['report'])) {
                    throw new DomainException('新增正式点的判定已变化。');
                }
                foreach (array_keys($missing) as $j => $i) {
                    $answer = $result['additions'][$j]['output'];
                    if ($pass && $cases[$i]['output'] !== $answer) {
                        throw new DomainException('新增正式点的答案不稳定。');
                    }
                    $cases[$i]['output'] = $answer;
                }
                unset($result);
            }
        }
        return $cases;
    }

    public static function sameVerification(array $before, array $after): bool
    {
        if (empty($before['passed']) || empty($after['passed']) || $before['expected'] !== $after['expected']
            || count($before['rows']) !== count($after['rows'])) {
            return false;
        }
        foreach ($before['rows'] as $i => $old) {
            $new = $after['rows'][$i];
            foreach (['target', 'sample', 'input', 'output', 'inputBytes', 'inputHash'] as $field) {
                if (($old[$field] ?? null) !== ($new[$field] ?? null)) {
                    return false;
                }
            }
            if (array_column($old['results'], 'verdict') !== array_column($new['results'], 'verdict')) {
                return false;
            }
        }
        return true;
    }

    public function statement(int $pid, array $info): string
    {
        if (!in_array($info['problemstatement_type'], ['txt', 'html', 'pdf'], true)
            || !$info['size'] || $info['size'] > 8 * self::MIB) {
            throw new DomainException('请先保存不超过 8 MiB 的题面。');
        }
        $body = $this->db->fetchOne('SELECT content FROM problem_statement_content WHERE probid = ?', [$pid]);
        if (!$body || hash('sha256', $body) !== $info['body']) {
            throw new DomainException('题面已更改，请重新验题。');
        }
        return $body;
    }

    public function package(array $snapshot, string $statement, array $cases): string
    {
        if ($snapshot['reportOnly']) {
            throw new DomainException('本题仅生成验题报告，不能打包或替换数据。');
        }
        return self::archive($snapshot, $cases, function (callable $put, ZipArchive $zip) use ($snapshot, $statement, $cases): void {
            $p = $snapshot['problem'];
            $put('domjudge-problem.ini', sprintf("timelimit = %g\n", $p['timelimit']));
            $put('problem.yaml', Yaml::dump(['name' => (string)$p['name'], 'limits' => [
                'memory' => (int)ceil($p['memlimit'] / 1024), 'output' => (int)ceil($p['outputlimit'] / 1024),
            ]]));
            if ($p['problemstatement_type'] === 'html' && XmuProblemArchive::hasSampleSlot($statement)) {
                $samples = [];
                foreach ($cases as $case) {
                    if ($case['sample']) {
                        $case = isset($case['load']) ? $case['load']() : $case;
                        $samples[] = [$case['input'], $case['output']];
                    }
                }
                $statement = XmuProblemArchive::syncSamples($statement, $samples);
            }
            $put('problem_statement/problem.' . $p['problemstatement_type'], $statement);
            foreach ($snapshot['attachments'] as $a) {
                $name = $a['name'];
                if (!$name || preg_match('~[/\\\\\x00-\x1F]|\.\.~', $name) || $a['size'] > 8 * self::MIB
                    || $zip->locateName('attachments/' . $name) !== false) {
                    throw new DomainException('附件名称重复、无效或超过 8 MiB，请核对题目附件。');
                }
                $data = $this->db->fetchOne('SELECT content FROM problem_attachment_content WHERE attachmentid = ?', [$a['attachmentid']]);
                if (!is_string($data) || hash('sha256', $data) !== $a['digest']) {
                    throw new DomainException('题目附件已更改，请重新验题。');
                }
                if (empty($data) || mb_strlen(pathinfo($name, PATHINFO_EXTENSION)) > 4) {
                    throw new DomainException('附件为空或扩展名超过 4 个字符，DOMjudge 无法完整导入。');
                }
                $put('attachments/' . $name, $data);
                $zip->setExternalAttributesName('attachments/' . $name, ZipArchive::OPSYS_UNIX, 0100644 << 16);
            }
        });
    }

    /** 大题和特殊比较题只存增量，不生成可下载或替换题目的题包。 */
    public static function additionPackage(array $snapshot, array $cases, bool $incremental = false): string
    {
        if ((!$snapshot['reportOnly'] && !$incremental) || !$cases || in_array(true, array_column($cases, 'sample'), true)) {
            throw new DomainException('请核对新增正式点。');
        }
        foreach ($cases as $case) {
            if (!self::fitsSqlPacket($case['input'], $case['output'])) {
                throw new DomainException('单个正式点转义后超出数据库 128 MiB 包限制，请缩小该点的数据。', 413);
            }
        }
        return self::archive($snapshot, $cases);
    }

    /** PDO 模拟预处理和备份还原都要转义整行，128 MiB 包中给 SQL 和固定字段预留 64 KiB。 */
    public static function fitsSqlPacket(string ...$values): bool
    {
        $limit = 128 * self::MIB - 64 * 1024;
        $bytes = array_sum(array_map('strlen', $values));
        if ($bytes * 2 <= $limit) {
            return true;
        }
        foreach ($values as $value) {
            foreach (["\0", "\n", "\r", "\\", "'", '"', "\x1a"] as $char) {
                $bytes += substr_count($value, $char);
                if ($bytes > $limit) {
                    return false;
                }
            }
        }
        return true;
    }

    private static function checkArchiveSize(int $bytes, bool $incremental): void
    {
        $limit = $incremental ? intdiv(XmuProblemTrial::GENERATED_LIMIT, self::MIB) + 1 : 8;
        if ($bytes > $limit * self::MIB) {
            throw new DomainException("压缩包超过 $limit MiB，请减少本次新增数据。", 413);
        }
    }

    private static function countFile(string $name, int $size, int &$bytes, bool $incremental): void
    {
        $bytes += $size;
        if ($incremental) {
            if ($size < 0 || (!str_ends_with($name, '.ans') && $size > 8 * self::MIB)
                || $bytes > XmuProblemTrial::GENERATED_LIMIT) {
                throw new DomainException('新增输入单文件限 8 MiB，新增数据合计限 64 MiB。', 413);
            }
            return;
        }
        if ($size < 0 || $size > 8 * self::MIB || $bytes > 32 * self::MIB) {
            throw new DomainException('单文件限 8 MiB，单次打包合计限 32 MiB。', 413);
        }
    }

    private static function archive(array $snapshot, array $cases, ?callable $metadata = null): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xmu-build-');
        $zip = new ZipArchive();
        try {
            if (!$path || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new DomainException('无法生成题包。');
            }
            $bytes = 0;
            $put = static function (string $name, string $content) use ($zip, &$bytes, $metadata): void {
                self::countFile($name, strlen($content), $bytes, $metadata === null);
                if (!$zip->addFromString($name, $content)) {
                    throw new DomainException('无法写入题包。');
                }
            };
            if ($metadata) {
                $metadata($put, $zip);
            }
            foreach ($cases as $i => $case) {
                if (isset($case['load'])) {
                    $case = ['sample' => $case['sample']] + $case['load']();
                }
                if (strlen($case['output']) > $snapshot['problem']['outputlimit'] * 1024) {
                    throw new DomainException('第 ' . ($i + 1) . ' 个测试点的答案超出题目输出限制。');
                }
                $name = sprintf('data/%s/%04d', $case['sample'] ? 'sample' : 'secret', $i + 1);
                $put($name . '.in', $case['input']);
                $put($name . '.ans', $case['output']);
            }
            if (!$metadata && $snapshot['testBytes'] + $bytes > XmuProblemArchive::MAX_TOTAL_BYTES) {
                throw new DomainException('追加后测试数据不能超过 256 MiB。', 413);
            }
            if (!$zip->close()) {
                throw new DomainException('题包压缩失败。');
            }
            self::checkArchiveSize(filesize($path), $metadata === null);
            if (!($content = file_get_contents($path))) {
                throw new DomainException('无法读取题包。');
            }
            return $content;
        } finally {
            if ($zip->filename !== '') {
                $zip->close();
            }
            if ($path && is_file($path)) {
                unlink($path);
            }
        }
    }

    /** @return list<array{string, string}> */
    public function additionPairs(array $snapshot, array $draft, array $report, string $package): array
    {
        $count = self::additions($snapshot, $draft, $report);
        $digest = $report[!empty($report['reportOnly']) ? 'additionDigest' : 'digest'] ?? null;
        if (!$count || !$package || hash('sha256', $package) !== $digest) {
            throw new DomainException('新增正式点与验题记录不符，请重新验题。');
        }
        $rows = self::extraRows($report);
        $pairs = self::packagePairs($package, $rows, $report['reportOnly'])['secret'];
        if (count($pairs) !== $count) {
            throw new DomainException('新增正式点数量不符，请重新验题。');
        }
        $seen = [];
        foreach ($snapshot['cases'] as $case) {
            $id = $case['testcaseid'];
            $pair = $this->readPairs($snapshot['probid'], [$id => $case])[$id];
            $seen[XmuProblemTrial::inputKey($pair['input'])] = true;
            unset($pair);
        }
        foreach ($pairs as [$input, $answer]) {
            $key = XmuProblemTrial::inputKey($input);
            if (isset($seen[$key])) {
                throw new DomainException('新增正式点的输入重复，请重新验题。');
            }
            $seen[$key] = true;
        }
        return $pairs;
    }

    private static function packagePairs(string $content, array $rows, bool $incremental = false): array
    {
        self::checkArchiveSize(strlen($content), $incremental);
        $path = tempnam(sys_get_temp_dir(), 'xmu-apply-');
        $zip = new ZipArchive();
        try {
            if (!$path || file_put_contents($path, $content) !== strlen($content)
                || $zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true
                || ($incremental && $zip->numFiles !== 2 * count($rows))) {
                throw new DomainException('题包已损坏，请重新验题。');
            }
            $bytes = 0;
            $read = static function (string $name) use ($zip, &$bytes, $incremental): string {
                if (!($info = $zip->statName($name))) {
                    throw new DomainException('题包缺少测试数据，请重新验题。');
                }
                self::countFile($name, $info['size'], $bytes, $incremental);
                $data = $zip->getFromName($name, $info['size'] + 1);
                if (!is_string($data) || strlen($data) !== $info['size'] || crc32($data) !== $info['crc']) {
                    throw new DomainException('题包已损坏，请重新验题。');
                }
                return $data;
            };
            $groups = ['sample' => [], 'secret' => []];
            foreach ($rows as $i => $row) {
                $group = $row['sample'] ? 'sample' : 'secret';
                $name = sprintf('data/%s/%04d', $group, $i + 1);
                $groups[$group][] = [$read($name . '.in'), $read($name . '.ans')];
            }
            return $groups;
        } finally {
            if ($zip->filename !== '') {
                $zip->close();
            }
            if ($path && is_file($path)) {
                unlink($path);
            }
        }
    }

    public function apply(Problem $problem, string $content, array $rows, XmuProblemArchive $archive): void
    {
        $groups = self::packagePairs($content, $rows);
        $archive->replacePairs($problem, $groups['sample'], $groups['secret']);
    }
}
