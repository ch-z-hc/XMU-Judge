<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\Problem;
use Doctrine\DBAL\Connection;
use DomainException;
use Symfony\Component\Yaml\Yaml;
use ZipArchive;

/** 试判基于同一版题面、限制和测试点。下载与写回均使用实际通过试判的字节。 */
final class XmuBuildFiles
{
    private const MIB = 1024 * 1024;

    public function __construct(
        private readonly Connection $db,
        private readonly ConfigurationService $config,
    ) {}

    public function snapshot(int $pid, ?string $expected = null): array
    {
        $problem = $this->db->fetchAssociative(
            'SELECT p.name, p.timelimit, p.memlimit, p.outputlimit, p.types, p.special_run, p.special_compare,
                    p.special_compare_args, p.problemstatement_type, OCTET_LENGTH(s.content) AS size, SHA2(s.content, 256) AS body
               FROM problem p LEFT JOIN problem_statement_content s USING (probid) WHERE p.probid = ?', [$pid]
        );
        if (!$problem) {
            throw new DomainException('找不到这道题。');
        }
        if ((int)$problem['types'] !== 1 || $problem['special_run'] || $problem['special_compare'] || $problem['special_compare_args']) {
            throw new DomainException('试判支持使用默认文本比较器的普通通过制题目。');
        }
        $problem['memlimit'] = $problem['memlimit'] ?: $this->config->get('memory_limit');
        $problem['outputlimit'] = $problem['outputlimit'] ?: $this->config->get('output_limit');
        $cases = $this->db->fetchAllAssociative(
            'SELECT testcaseid, ranknumber, sample, md5sum_input, md5sum_output
               FROM testcase WHERE probid = ? AND deleted = 0 ORDER BY ranknumber', [$pid]
        );
        $attachments = $this->db->fetchAllAssociative(
            'SELECT a.attachmentid, a.name, OCTET_LENGTH(c.content) AS size, SHA2(c.content, 256) AS digest
               FROM problem_attachment a LEFT JOIN problem_attachment_content c USING (attachmentid)
              WHERE a.probid = ? ORDER BY a.attachmentid', [$pid]
        );
        $fingerprint = hash('sha256', serialize([$problem, $cases, $attachments]));
        if ($expected !== null && $fingerprint !== $expected) {
            throw new DomainException('题面、限制或数据已更改，请刷新并重新试判。');
        }
        $samples = array_sum(array_column($cases, 'sample'));
        return compact('problem', 'cases', 'attachments', 'fingerprint', 'samples');
    }

    public function existing(int $pid, string $keep, array $base, bool $linked = false): array
    {
        if ($linked && $keep === 'none') {
            $keep = 'samples';
        }
        if ($keep === 'none') {
            return [];
        }
        $sql = ' FROM testcase t LEFT JOIN testcase_content c USING (testcaseid)
                  WHERE t.probid = ? AND t.deleted = 0' . ($keep === 'samples' ? ' AND t.sample = 1' : '');
        $params = [$pid];
        if ($keep === 'previous') {
            $sql .= ' AND (' . ($linked ? 't.sample = 1 OR ' : '')
                . 't.md5sum_input IN (' . implode(',', array_fill(0, count($base), '?')) . '))';
            $params = array_merge($params, $base);
        }
        $size = $this->db->fetchAssociative('SELECT COUNT(*) AS n, SUM(OCTET_LENGTH(c.input) + OCTET_LENGTH(c.output)) AS size' . $sql, $params);
        if ((int)$size['n'] > 100 || (int)$size['size'] > 32 * self::MIB) {
            throw new DomainException('原有数据超过 100 个测试点或 32 MiB，请调整保留范围。');
        }
        $cases = [];
        $remaining = array_fill_keys($base, true);
        foreach ($this->db->iterateAssociative('SELECT t.sample, c.input, c.output, t.md5sum_input, t.md5sum_output'
            . $sql . ' ORDER BY t.ranknumber', $params) as $row) {
            if (!isset($row['input'], $row['output']) || md5($row['input']) !== $row['md5sum_input']
                || md5($row['output']) !== $row['md5sum_output']) {
                throw new DomainException('原测试数据不完整，请先修复或选择不保留。');
            }
            $cases[] = ['input' => $row['input'], 'output' => $row['output'], 'sample' => (bool)$row['sample']];
            unset($remaining[$row['md5sum_input']]);
        }
        if ($keep === 'previous' && $remaining) {
            throw new DomainException('上次沿用的数据已更改，请重新选择沿用范围。');
        }
        return $cases;
    }

    public function statement(int $pid, array $info): string
    {
        if (!in_array($info['problemstatement_type'], ['txt', 'html', 'pdf'], true)
            || !$info['size'] || $info['size'] > 8 * self::MIB) {
            throw new DomainException('请先保存不超过 8 MiB 的题面。');
        }
        $body = $this->db->fetchOne('SELECT content FROM problem_statement_content WHERE probid = ?', [$pid]);
        if (!$body || hash('sha256', $body) !== $info['body']) {
            throw new DomainException('题面已更改，请重新试判。');
        }
        return $body;
    }

    public function package(array $snapshot, string $statement, array $cases): string
    {
        $p = $snapshot['problem'];
        $path = tempnam(sys_get_temp_dir(), 'xmu-build-');
        $zip = new ZipArchive();
        try {
            if (!$path || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new DomainException('无法生成题包。');
            }
            $bytes = 0;
            $put = static function (string $name, string $content) use ($zip, &$bytes): void {
                $bytes += strlen($content);
                if (strlen($content) > 8 * self::MIB || $bytes > 32 * self::MIB || !$zip->addFromString($name, $content)) {
                    throw new DomainException('无法写入题包。单文件限 8 MiB，解压后合计限 32 MiB。');
                }
            };
            $put('domjudge-problem.ini', sprintf("timelimit = %g\n", $p['timelimit']));
            $put('problem.yaml', Yaml::dump(['name' => (string)$p['name'], 'limits' => [
                'memory' => (int)ceil($p['memlimit'] / 1024), 'output' => (int)ceil($p['outputlimit'] / 1024),
            ]]));
            if ($p['problemstatement_type'] === 'html' && XmuProblemArchive::hasSampleSlot($statement)) {
                $samples = [];
                foreach ($cases as $case) {
                    if ($case['sample']) {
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
                    throw new DomainException('题目附件已更改，请重新试判。');
                }
                if (empty($data) || mb_strlen(pathinfo($name, PATHINFO_EXTENSION)) > 4) {
                    throw new DomainException('附件为空或扩展名超过 4 个字符，DOMjudge 无法完整导入。');
                }
                $put('attachments/' . $name, $data);
                $zip->setExternalAttributesName('attachments/' . $name, ZipArchive::OPSYS_UNIX, 0100644 << 16);
            }
            foreach ($cases as $i => $case) {
                if (strlen($case['output']) > $p['outputlimit'] * 1024) {
                    throw new DomainException('第 ' . ($i + 1) . ' 个测试点的答案超出题目输出限制。');
                }
                $name = sprintf('data/%s/%04d', $case['sample'] ? 'sample' : 'secret', $i + 1);
                $put($name . '.in', $case['input']);
                $put($name . '.ans', $case['output']);
            }
            if (!$zip->close() || filesize($path) > 8 * self::MIB || !($content = file_get_contents($path))) {
                throw new DomainException('题包压缩失败或超过 8 MiB，请减少测试数据。');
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

    public function apply(Problem $problem, string $content, array $rows, XmuProblemArchive $archive): void
    {
        $path = tempnam(sys_get_temp_dir(), 'xmu-apply-');
        $zip = new ZipArchive();
        try {
            if (!$path || file_put_contents($path, $content) !== strlen($content)
                || $zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
                throw new DomainException('题包已损坏，请重新试判。');
            }
            $groups = ['sample' => [], 'secret' => []];
            foreach ($rows as $i => $row) {
                $group = $row['sample'] ? 'sample' : 'secret';
                $name = sprintf('data/%s/%04d', $group, $i + 1);
                $input = $zip->getFromName($name . '.in');
                $answer = $zip->getFromName($name . '.ans');
                if (!is_string($input) || !is_string($answer)) {
                    throw new DomainException('题包缺少测试数据，请重新试判。');
                }
                $groups[$group][] = [$input, $answer];
            }
            $archive->replacePairs($problem, $groups['sample'], $groups['secret']);
        } finally {
            if ($zip->filename !== '') {
                $zip->close();
            }
            if ($path && is_file($path)) {
                unlink($path);
            }
        }
    }
}
