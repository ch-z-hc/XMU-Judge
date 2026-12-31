<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\{Contest, Problem, ProblemStatementContent, Testcase, TestcaseContent};
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use ZipArchive;

/** 个人账号只可导入/创建普通 pass-fail 评测题。原生导入器还支持程序、附件和评委提交，不能直接转交用户上传的 ZIP。 */
final class XmuProblemArchive
{
    public const HTML_START = "<!doctype html><html lang=\"zh-CN\"><head><meta charset=\"utf-8\"></head><body><main>\n";
    public const SAMPLE_START = '<!--xmu-public-samples-->';
    public const SAMPLE_END = '<!--/xmu-public-samples-->';
    private const MAX_DATA_FILES = 512;
    private const MAX_FILE_BYTES = 8 * 1024 * 1024;
    private const MAX_DATA_BYTES = 32 * 1024 * 1024;
    public const MAX_TOTAL_BYTES = 256 * 1024 * 1024;

    public function __construct(
        private readonly ImportProblemService $importer,
        private readonly Connection $db,
        private readonly EntityManagerInterface $em,
        private readonly EventLogService $events,
    ) {}

    private function testcaseCount(Problem $problem): int
    {
        return (int)$this->db->fetchOne('SELECT COUNT(*) FROM testcase WHERE probid = ? AND deleted = 0', [$problem->getProbid()]);
    }

    /** 只改标题时保留原文件。表单提交会把 LF 转为 CRLF。 */
    public static function updateStatement(Problem $problem, string $text, bool $plainText, ?string $original,
                                           ?array $samples = null): void
    {
        $normalize = static fn(string $value) => str_replace(["\r\n", "\r"], "\n", $value);
        if ($original !== null && $normalize($text) === $normalize($original)) {
            return;
        }
        if (trim($text) === '' || !mb_check_encoding($text, 'UTF-8') || strlen($text) > 2 * 1024 * 1024) {
            throw new DomainException('题面内容不能为空，须为有效的 UTF-8 文本且不超过 2 MB。');
        }
        // 原生关联启用了 orphanRemoval。对已有正文重新设置关联会删除原记录。
        $content = $problem->getProblemStatementContent();
        if ($content === null) {
            $content = new ProblemStatementContent();
            $problem->setProblemStatementContent($content);
        }
        $content->setContent($plainText ? $text : self::renderMarkdownHtml($text, $samples ?? [], $samples !== null));
        $problem->setProblemstatementType($plainText ? 'txt' : 'html');
    }

    public function nextLabel(Contest $contest): string
    {
        $used = [];
        foreach ($contest->getProblems() as $problem) {
            $used[] = strtoupper($problem->getShortname());
        }
        foreach (range('A', 'Z') as $ch) {
            if (!in_array($ch, $used, true)) {
                return $ch;
            }
        }
        for ($i = 1; $i <= 99; ++$i) {
            $label = 'P' . $i;
            if (!in_array($label, $used, true)) {
                return $label;
            }
        }
        return 'P' . (count($used) + 1);
    }

    public function import(
        UploadedFile $upload,
        ?Contest $contest = null,
        ?string $labelOverride = null,
        ?int $authorUid = null,
        bool $renderText = false,
    ): Problem
    {
        $zip = new ZipArchive();
        if ($upload->getSize() > 8 * 1024 * 1024 || $zip->open($upload->getPathname(), ZipArchive::RDONLY) !== true) {
            throw new DomainException('请选择不超过 8 MB 的 ZIP 题包。');
        }
        $path = tempnam(sys_get_temp_dir(), 'xmu-zip-');
        $clean = new ZipArchive();
        try {
            if (!$path || $clean->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new DomainException('无法创建临时题包。');
            }
            // 仅当前账号保存的原封题包可以带回本站已存的附件和题面。
            // 外部 ZIP（包括改动过的验题包）仍过滤附件，并隔离 HTML。
            $ownBuild = false;
            if (!$renderText && $authorUid !== null) {
                $digest = hash_file('sha256', $upload->getPathname());
                $ownBuild = $digest && $this->db->fetchOne("SELECT 1 FROM xmu_problem_build
                    WHERE userid = ? AND state IN ('ready','applied') AND JSON_VALUE(report, '$.digest') = ?
                      AND SHA2(package, 256) = ? LIMIT 1", [$authorUid, $digest, $digest]);
            }
            $files = $this->read($zip, $ownBuild);
            $this->metadata($files, $contest, $clean, $labelOverride);
            if ($renderText) {
                // 仅内部生成的 UTF-8 纯文本走在线建题渲染器，网页和上传的 HTML 仍按原流程隔离。
                $source = $files['problem_statement/problem.txt'] ?? '';
                if (trim($source) === '' || !mb_check_encoding($source, 'UTF-8')) {
                    throw new DomainException('缺少有效的自动生成题面。');
                }
                $samples = [];
                foreach ($files as $name => $content) {
                    if (str_starts_with($name, 'data/sample/') && str_ends_with($name, '.in')) {
                        $samples[] = [$content, $files[substr($name, 0, -3) . '.ans'] ?? ''];
                    }
                }
                $clean->addFromString('problem_statement/problem.html', self::renderQojHtml($source, $samples));
            } else {
                $this->statement($files, $clean, $ownBuild);
                if ($ownBuild) {
                    foreach ($files as $name => $content) {
                        if (str_starts_with($name, 'attachments/')) {
                            $clean->addFromString($name, $content);
                            $clean->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100644 << 16);
                        }
                    }
                }
            }
            $this->cases($files, $clean);
            if (!$clean->close() || $clean->open($path, ZipArchive::RDONLY) !== true) {
                throw new DomainException('无法读取整理后的题包。');
            }

            // 即使题包来自已有比赛，也只新建题目，不得按包中的 externalid 更新全站题库。
            $prefix = $contest ? 'xmu-' . $contest->getCid() : 'xmu-u' . ($authorUid ?? 0);
            $file = sprintf('%s-%s.zip', $prefix, bin2hex(random_bytes(10)));
            $messages = [];
            $problem = $this->importer->importZippedProblem($clean, $file, null, $contest, $messages);
            if (!$problem || $messages['danger'] || $this->testcaseCount($problem) === 0) {
                throw new DomainException('DOMjudge 未能完整导入题目，请检查题目配置和测试数据。');
            }
            return $problem;
        } finally {
            $zip->close();
            if ($clean->filename !== '') {
                $clean->close();
            }
            if ($path && is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * 在线创建题目（LOJ 风格）：支持独立建题（$contest = null）或直接挂入比赛。
     *
     * @param array{
     *     shortname?: string,
     *     name: string,
     *     timelimit: float|string,
     *     memlimit: int|string,
     *     color?: string,
     *     statement: string,
     *     cases?: list<array{input: string, output: string, sample: bool}>,
     *     linkSamples?: bool
     * } $spec
     */
    public function createOnline(?Contest $contest, array $spec, ?UploadedFile $testdataZip = null, ?int $authorUid = null): Problem
    {
        $label = trim((string)($spec['shortname'] ?? ''));
        if ($contest !== null) {
            $used = [];
            foreach ($contest->getProblems() as $p) {
                $used[] = strtoupper($p->getShortname());
            }
            if ($label === '') {
                $label = $this->nextLabel($contest);
            }
            if (!preg_match('/\A[A-Za-z0-9_-]{1,16}\z/', $label) || in_array(strtoupper($label), $used, true)) {
                throw new DomainException('题号格式无效或与本场已有题号重复（1-16 位字母/数字）。');
            }
        } else {
            $label = 'A';
        }

        $name = trim((string)($spec['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120 || !mb_check_encoding($name, 'UTF-8') || preg_match('/[\x00-\x1f<>]/', $name)) {
            throw new DomainException('请填写有效的题目标题（最多 120 个字符，不能包含尖括号或换行）。');
        }

        $seconds = $spec['timelimit'] ?? 1;
        $memory = $spec['memlimit'] ?? 256;
        $color = trim((string)($spec['color'] ?? '')) ?: XmuContestDraft::DEFAULT_COLOR;
        if (!is_numeric($seconds) || $seconds < 0.01 || $seconds > 60
            || !is_numeric($memory) || $memory < 1 || $memory > 2048
            || !preg_match('/^#[a-f0-9]{6}$/iD', $color)) {
            throw new DomainException('请检查时间限制（0.01-60 s）、内存限制（1-2048 MiB）。');
        }

        $statementRaw = trim((string)($spec['statement'] ?? ''));
        if ($statementRaw === '' || !mb_check_encoding($statementRaw, 'UTF-8') || strlen($statementRaw) > 2 * 1024 * 1024) {
            throw new DomainException('请填写有效的 UTF-8 题面内容。');
        }

        // 私有题允许先写题面，再验题生成数据。赛内直接创建仍须提供测试点。
        $emptyDraft = $contest === null && $authorUid !== null && empty($spec['cases']) && $testdataZip === null;
        [$samples, $secrets] = $emptyDraft ? [[], []] : $this->collectCases($spec['cases'] ?? [], $testdataZip);
        $html = self::renderMarkdownHtml($statementRaw, $samples, $spec['linkSamples'] ?? false);

        $path = tempnam(sys_get_temp_dir(), 'xmu-online-');
        $clean = new ZipArchive();
        try {
            if (!$path || $clean->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new DomainException('无法创建临时题包。');
            }
            $clean->addFromString('domjudge-problem.ini', sprintf("short-name = \"%s\"\ntimelimit = %g\ncolor = \"%s\"\n", $label, (float)$seconds, $color));
            $clean->addFromString('problem.yaml', Yaml::dump([
                'name' => $name,
                'limits' => ['memory' => (int)$memory, 'output' => 8],
            ]));
            $clean->addFromString('problem_statement/problem.html', $html);
            $this->writeCasesToZip($clean, $samples, $secrets);

            if (!$clean->close() || $clean->open($path, ZipArchive::RDONLY) !== true) {
                throw new DomainException('无法读取生成的题包。');
            }
            $prefix = $contest ? 'xmu-' . $contest->getCid() : 'xmu-u' . ($authorUid ?? 0);
            $file = sprintf('%s-%s.zip', $prefix, bin2hex(random_bytes(10)));
            $messages = [];
            $problem = $this->importer->importZippedProblem($clean, $file, null, $contest, $messages);
            if (!$problem || $messages['danger'] || (!$emptyDraft && $this->testcaseCount($problem) === 0)) {
                throw new DomainException('DOMjudge 未能完整创建题目，请检查题面和测试数据。');
            }
            return $problem;
        } finally {
            if ($clean->filename !== '') {
                $clean->close();
            }
            if ($path && is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * 替换已有私有题的测试数据，仅同步题面中已关联的公开样例。
     *
     * @param list<array{input: string, output: string, sample: bool}> $inlineCases
     */
    public function replaceTestdata(Problem $problem, array $inlineCases, ?UploadedFile $testdataZip = null): Problem
    {
        [$samples, $secrets] = $this->collectCases($inlineCases, $testdataZip);
        return $this->replacePairs($problem, $samples, $secrets);
    }

    public function readTestdata(UploadedFile $upload): array
    {
        return $this->collectCases([], $upload);
    }

    public static function uploadLimit(): int
    {
        return min(self::MAX_DATA_FILES, (int)ini_get('max_file_uploads'));
    }

    /**
     * 只按原文件名配对。是否公开由上传时选择，不根据文件名推断。
     *
     * @param list<UploadedFile> $files
     * @return list<array{0:string,1:string}>
     */
    public function readTestdataFiles(array $files): array
    {
        if (!$files || !array_is_list($files)) {
            throw new DomainException('请同时选择同名的 .in 和 .out 或 .ans 文件。');
        }
        $limit = self::uploadLimit();
        if (count($files) > $limit) {
            throw new DomainException("一次最多上传 {$limit} 个文件，请分批选择。");
        }
        $entries = [];
        $total = 0;
        foreach ($files as $file) {
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                throw new DomainException('测试文件上传失败，请重新选择。');
            }
            $name = $file->getClientOriginalName();
            if (!mb_check_encoding($name, 'UTF-8') || !preg_match('/^([^\x00-\x1f\x7f]+)\.(in|out|ans)$/iD', $name, $match)
                || trim($match[1]) === '') {
                throw new DomainException('请选择 .in 和 .out 或 .ans 文件，ZIP 数据包须单独上传。');
            }
            $size = $file->getSize();
            if ($size === false || $size > self::MAX_FILE_BYTES || $total + $size > self::MAX_DATA_BYTES) {
                throw new DomainException('测试文件每个不超过 8 MiB，合计不超过 32 MiB。');
            }
            $bytes = @file_get_contents($file->getPathname(), false, null, 0, $size + 1);
            if ($bytes === false || strlen($bytes) !== $size) {
                throw new DomainException("无法完整读取 {$name}，请重新上传。");
            }
            $total += $size;
            self::addTestdataFile($entries, $match[1], $match[2], $bytes);
        }
        return array_values(self::orderedPairs($entries));
    }

    private static function addTestdataFile(array &$entries, string $base, string $extension, string $bytes): void
    {
        $part = strtolower($extension) === 'in' ? 'input' : 'answer';
        if (isset($entries[$base][$part])) {
            throw new DomainException("测试点 {$base} 存在重复的输入或答案，每组只能有一份输入和一份答案。");
        }
        $entries[$base][$part] = $bytes;
    }

    private static function orderedPairs(array $entries): array
    {
        ksort($entries, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($entries as $base => $pair) {
            if (!isset($pair['input'], $pair['answer'])) {
                throw new DomainException("测试点 {$base} 需要一份 .in 和一份 .ans 或 .out 文件。");
            }
            $entries[$base] = [$pair['input'], $pair['answer']];
        }
        return $entries;
    }

    /** 已完成格式与大小校验的测试点，输入和答案原样保存。 */
    public function replacePairs(Problem $problem, array $samples, array $secrets): Problem
    {
        if (!$samples && !$secrets) {
            throw new DomainException('没有可写入的测试数据。');
        }
        // 全题导入会清除附件和评测配置。仅更新测试点，保留已有评测引用的旧数据。
        $this->db->transactional(function () use ($problem, $samples, $secrets) {
            if (self::linkedSamples($problem)) {
                $problem->getProblemStatementContent()->setContent(self::syncSamples($problem->getProblemstatement(), $samples));
            }
            $existing = $problem->getTestcases();
            // 导出包按样例、正式点分别编号。两组数量不变时，按原来的交错顺序逐点替换。
            $order = array_map(static fn(Testcase $tc) => $tc->getSample(), $existing->toArray());
            if (count($order) !== count($samples) + count($secrets) || count(array_filter($order)) !== count($samples)) {
                $order = array_merge(array_fill(0, count($samples), true), array_fill(0, count($secrets), false));
            }
            $cases = [];
            $sampleIndex = $secretIndex = 0;
            foreach ($order as $sample) {
                [$input, $output] = $sample ? $samples[$sampleIndex++] : $secrets[$secretIndex++];
                $cases[] = [$input, $output, $sample];
            }
            // 旧记录的校验值可能还在，但数据缺失或已损坏时必须重新写入。
            $intact = array_fill_keys($this->db->fetchFirstColumn(
                'SELECT t.testcaseid FROM testcase t JOIN testcase_content c USING (testcaseid)
                  WHERE t.probid = ? AND t.deleted = 0
                    AND t.md5sum_input = MD5(c.input) AND t.md5sum_output = MD5(c.output)',
                [$problem->getProbid()]
            ), true);
            $changed = false;
            foreach ($existing->toArray() as $case) {
                $offset = $case->getRank() - 1;
                if (isset($cases[$offset], $intact[$case->getTestcaseid()])
                    && $case->getMd5sumInput() === md5($cases[$offset][0])
                    && $case->getMd5sumOutput() === md5($cases[$offset][1])) {
                    if ($case->getSample() !== $cases[$offset][2]) {
                        $case->setSample($cases[$offset][2]);
                        $changed = true;
                    }
                    unset($cases[$offset]);
                    continue;
                }
                $changed = true;
                $case->setDeleted(true)->setProblem(null);
                $existing->removeElement($case);
            }
            if (!$changed && !$cases) {
                $this->em->flush();
                return;
            }
            // 先释放旧序号，避免同一题的序号冲突。
            $this->em->flush();
            foreach ($cases as $offset => [$in, $out, $sample]) {
                $this->addCase($problem, $offset + 1, $sample, $in, $out);
            }
            $this->em->flush();
            if ($this->testcaseCount($problem) !== count($samples) + count($secrets)) {
                throw new DomainException('更新测试数据失败，请检查数据格式。');
            }
            $this->events->log('problem', $problem->getProbid(), EventLogService::ACTION_UPDATE);
        });
        return $problem;
    }

    private function addCase(Problem $problem, int $rank, bool $sample, string $input, string $output): void
    {
        $case = (new Testcase())
            ->setProblem($problem)
            ->setRank($rank)
            ->setOrigInputFilename(sprintf('%04d', $rank))
            ->setSample($sample)
            ->setMd5sumInput(md5($input))
            ->setMd5sumOutput(md5($output))
            ->setContent((new TestcaseContent())->setInput($input)->setOutput($output));
        $problem->addTestcase($case);
        $this->em->persist($case);
    }

    /** @return array{int, int} 现有样例组数和字节数 */
    private function checkCaseLimits(Problem $problem, int $groups, int $size, bool $replaceSamples = false): array
    {
        [$count, $bytes, $samples, $sampleBytes] = $this->db->fetchNumeric(
            'SELECT COUNT(*), SUM(bytes), SUM(sample), SUM(sample * bytes)
               FROM (SELECT t.sample, COALESCE(OCTET_LENGTH(c.input), 0) + COALESCE(OCTET_LENGTH(c.output), 0) AS bytes
                       FROM testcase t LEFT JOIN testcase_content c USING (testcaseid)
                      WHERE t.probid = ? AND t.deleted = 0) AS sizes', [$problem->getProbid()]
        );
        if ($replaceSamples) {
            $groups -= $samples;
            $size -= $sampleBytes;
        }
        // 已超限的存量数据仍可删减，但不能继续扩大超限项。
        if (($groups > 0 && ($count + $groups) * 2 > self::MAX_DATA_FILES)
            || ($size > 0 && $bytes + $size > self::MAX_TOTAL_BYTES)) {
            throw new DomainException($replaceSamples ? '替换样例后测试数据不能超过 256 组或 256 MiB。'
                : '追加后测试数据不能超过 256 组或 256 MiB。');
        }
        return [(int)$samples, (int)$sampleBytes];
    }

    /** 核对和写入时分别检查本批文件与整题累计大小。 */
    public function checkAppendCases(Problem $problem, array $pairs, bool $sample, bool $verified = false): void
    {
        if (!$pairs) {
            throw new DomainException('请选择要追加的测试数据。');
        }
        $generated = $verified && !$sample;
        $size = 0;
        foreach ($pairs as [$input, $output]) {
            if (strlen($input) > self::MAX_FILE_BYTES || (!$generated && strlen($output) > self::MAX_FILE_BYTES)) {
                throw new DomainException('每个测试文件不能超过 8 MiB。');
            }
            $size += strlen($input) + strlen($output);
        }
        if ($size > ($generated ? XmuProblemTrial::GENERATED_LIMIT : self::MAX_DATA_BYTES)) {
            throw new DomainException($generated ? '单次追加的验题数据不能超过 64 MiB。' : '单次追加的测试数据不能超过 32 MiB。');
        }
        [$samples, $sampleBytes] = $this->checkCaseLimits($problem, count($pairs), $size);
        if (!$sample) {
            return;
        }
        if ($samples + count($pairs) > 100 || $sampleBytes + $size > 2 * 1024 * 1024) {
            throw new DomainException('追加后公开样例不能超过 100 组或 2 MiB。');
        }
        $seen = [];
        foreach ($this->db->fetchFirstColumn(
            'SELECT c.input FROM testcase t JOIN testcase_content c USING (testcaseid)
              WHERE t.probid = ? AND t.deleted = 0 AND t.sample = 1', [$problem->getProbid()]
        ) as $input) {
            if ($input !== null) {
                $seen[XmuProblemTrial::inputKey($input)] = true;
            }
        }
        foreach ($pairs as $index => [$input, $output]) {
            $number = $index + 1;
            if (!mb_check_encoding([$input, $output], 'UTF-8') || str_contains($input, "\0") || str_contains($output, "\0")) {
                throw new DomainException("新增样例 {$number} 须为不含空字符的 UTF-8 文本。");
            }
            $key = XmuProblemTrial::inputKey($input);
            if (isset($seen[$key])) {
                throw new DomainException("新增样例 {$number} 与其他样例的输入重复。");
            }
            $seen[$key] = true;
        }
    }

    /** 追加、删除均由调用方锁定题目并同步题面，不能重建其余测试点。 */
    public function appendCases(Problem $problem, array $pairs, bool $sample, bool $verified = false): void
    {
        $this->checkAppendCases($problem, $pairs, $sample, $verified);
        [$count, $rank] = $this->db->fetchNumeric(
            'SELECT COUNT(*), COALESCE(MAX(ranknumber), 0) FROM testcase WHERE probid = ? AND deleted = 0',
            [$problem->getProbid()]
        );
        foreach ($pairs as [$input, $output]) {
            $this->addCase($problem, ++$rank, $sample, $input, $output);
        }
        $this->finishCaseChanges($problem, $count + count($pairs));
    }

    /** @param list<int> $ranks */
    public function removeCases(Problem $problem, array $ranks): void
    {
        $changes = [];
        foreach ($ranks as $rank) {
            if (!is_int($rank) || $rank <= 0 || array_key_exists($rank, $changes)) {
                throw new DomainException('所选测试点的编号无效或重复。');
            }
            $changes[$rank] = null;
        }
        $existing = array_map(static fn(Testcase $case) => $case->getRank(), $problem->getTestcases()->toArray());
        if (!$changes || array_diff($ranks, $existing)) {
            throw new DomainException('请重新选择要删除的测试点。');
        }
        $this->editCases($problem, $changes, []);
    }

    /** 题面编辑只写公开样例，正式点不读入表单，也不重新创建。调用者已锁定题目。 */
    public function replaceSamples(Problem $problem, array $samples): void
    {
        $cases = $problem->getTestcases()->filter(static fn(Testcase $case) => $case->getSample())->getValues();
        $old = array_map(static fn(Testcase $case) => $case->getMd5sumInput() . $case->getMd5sumOutput(), $cases);
        $new = array_map(static fn(array $pair) => md5($pair[0]) . md5($pair[1]), $samples);
        if ($old === $new) {
            return;
        }
        $size = array_sum(array_map(static fn(array $pair) => strlen($pair[0]) + strlen($pair[1]), $samples));
        $this->checkCaseLimits($problem, count($samples), $size, true);
        $changes = [];
        $index = 0;
        foreach ($cases as $offset => $case) {
            // 前一组被移除时，保留下一组的测试点编号、原文件名和说明。
            if (!isset($new[$index]) || ($old[$offset] !== $new[$index]
                && in_array($new[$index], array_slice($old, $offset + 1), true))) {
                $changes[$case->getRank()] = null;
                continue;
            }
            if ($old[$offset] !== $new[$index]) {
                $changes[$case->getRank()] = $samples[$index];
            }
            ++$index;
        }
        $this->editCases($problem, $changes, array_slice($samples, $index));
    }

    /** 按旧序号删除（null）或替换样例，旧评测仍引用原记录。 */
    private function editCases(Problem $problem, array $changes, array $newSamples): void
    {
        $existing = $problem->getTestcases();
        $rank = 0;
        $add = $move = [];
        $last = (int)$this->db->fetchOne('SELECT MAX(ranknumber) FROM testcase WHERE probid = ?', [$problem->getProbid()]);
        foreach ($existing->toArray() as $case) {
            if (array_key_exists($case->getRank(), $changes)) {
                $pair = $changes[$case->getRank()];
                $case->setDeleted(true)->setProblem(null);
                $existing->removeElement($case);
                if ($pair !== null) {
                    $add[++$rank] = $pair;
                }
                continue;
            }
            // 删除中间的测试点后压紧序号，先暂存到空位，避免唯一索引冲突。
            if ($case->getRank() !== ++$rank) {
                $move[$rank] = $case->setRank(++$last);
            }
        }
        foreach ($newSamples as $pair) {
            $add[++$rank] = $pair;
        }
        $this->em->flush();
        foreach ($move as $number => $case) {
            $case->setRank($number);
        }
        foreach ($add as $number => [$input, $output]) {
            $this->addCase($problem, $number, true, $input, $output);
        }
        $this->finishCaseChanges($problem, $rank);
    }

    private function finishCaseChanges(Problem $problem, int $expected): void
    {
        $this->em->flush();
        if ($this->testcaseCount($problem) !== $expected) {
            throw new DomainException('保存测试数据失败，请重新检查。');
        }
        $this->events->log('problem', $problem->getProbid(), EventLogService::ACTION_UPDATE);
    }

    /**
     * @param list<array{input: string, output: string, sample: bool}> $inlineCases
     * @return array{0: list<array{0:string,1:string}>, 1: list<array{0:string,1:string}>}
     */
    private function collectCases(array $inlineCases, ?UploadedFile $testdataZip): array
    {
        $samples = [];
        $secrets = [];
        $totalBytes = 0;
        foreach ($inlineCases as $case) {
            $in = str_replace("\r\n", "\n", (string)($case['input'] ?? ''));
            $out = str_replace("\r\n", "\n", (string)($case['output'] ?? ''));
            if (trim($in) === '' && trim($out) === '') {
                continue;
            }
            if ($in !== '' && !str_ends_with($in, "\n")) {
                $in .= "\n";
            }
            if ($out !== '' && !str_ends_with($out, "\n")) {
                $out .= "\n";
            }
            $totalBytes += strlen($in) + strlen($out);
            if ($totalBytes > 16 * 1024 * 1024) {
                throw new DomainException('测试数据总大小超出限制。');
            }
            if (!empty($case['sample'])) {
                $samples[] = [$in, $out];
            } else {
                $secrets[] = [$in, $out];
            }
        }
        if ($testdataZip !== null) {
            [$zipSamples, $zipSecrets] = $this->readTestdataZip($testdataZip, $totalBytes);
            $samples = array_merge($samples, $zipSamples);
            $secrets = array_merge($secrets, $zipSecrets);
        }
        if (!$samples && !$secrets) {
            throw new DomainException('请至少填写一组测试数据，或上传包含 .in / .out(.ans) 配对的数据包 ZIP。');
        }
        return [$samples, $secrets];
    }

    /**
     * @param list<array{0:string,1:string}> $samples
     * @param list<array{0:string,1:string}> $secrets
     */
    private function writeCasesToZip(ZipArchive $clean, array $samples, array $secrets): void
    {
        $idx = 0;
        foreach ($samples as [$in, $out]) {
            $prefix = sprintf('data/sample/%04d', ++$idx);
            $clean->addFromString("$prefix.in", $in);
            $clean->addFromString("$prefix.ans", $out);
        }
        foreach ($secrets as [$in, $out]) {
            $prefix = sprintf('data/secret/%04d', ++$idx);
            $clean->addFromString("$prefix.in", $in);
            $clean->addFromString("$prefix.ans", $out);
        }
    }

    public static function composeYbtOjMarkdown(
        string $description,
        string $inputFormat,
        string $outputFormat,
        string $example,
        string $limitAndHint,
    ): string {
        $sections = [];
        if (trim($description) !== '') {
            $sections[] = trim($description);
        }
        if (trim($inputFormat) !== '') {
            $sections[] = "## 输入格式\n\n" . trim($inputFormat);
        }
        if (trim($outputFormat) !== '') {
            $sections[] = "## 输出格式\n\n" . trim($outputFormat);
        }
        if (trim($example) !== '') {
            $sections[] = "## 样例\n\n" . trim($example);
        }
        if (trim($limitAndHint) !== '') {
            $sections[] = "## 数据范围与提示\n\n" . trim($limitAndHint);
        }
        return implode("\n\n", $sections);
    }

    /**
     * 将题目现有 HTML/TXT 题面拆回 YbtOJ 5 段 Markdown，供编辑页 Monaco 编辑器回填。
     *
     * @return array{description: string, input_format: string, output_format: string, example: string, limit_and_hint: string}
     */
    public static function extractYbtOjSections(Problem $problem, ?string $template = null): array
    {
        $res = [
            'description' => '',
            'input_format' => '',
            'output_format' => '',
            'example' => '',
            'limit_and_hint' => '',
        ];
        $type = strtolower((string)$problem->getProblemstatementType());
        $raw = $template ?? (string)$problem->getProblemstatement();
        if ($raw === '' || $type === 'pdf') {
            return $res;
        }
        if ($type === 'txt') {
            $res['description'] = trim($raw);
            return $res;
        }
        if ($type !== 'html' || preg_match('/<\s*(?:script|iframe|object|embed)\b/i', $raw)) {
            return $res;
        }
        if (self::hasSampleSlot($raw)) {
            $raw = str_replace(self::SAMPLE_START . self::SAMPLE_END, '', self::syncSamples($raw, []));
        }

        // 将 MathML 中的 TeX 注解还原为 $...$ / $$...$$，便于在编辑器中直接修改公式。
        $normalized = preg_replace_callback(
            '/<math\b([^>]*)>.*?<annotation\b[^>]*encoding=["\']application\/x-tex["\'][^>]*>(.*?)<\/annotation>.*?<\/math>/is',
            static function (array $m): string {
                $tex = html_entity_decode(trim($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $block = (bool)preg_match('/\bdisplay=["\']block["\']/i', $m[1]);
                return $block ? "\n$$\n" . $tex . "\n$$\n" : '$' . $tex . '$';
            },
            $raw
        ) ?? $raw;

        $body = $normalized;
        if (preg_match('/<main\b[^>]*>(.*?)<\/main>/is', $normalized, $m)) {
            $body = $m[1];
        } elseif (preg_match('/<body\b[^>]*>(.*?)<\/body>/is', $normalized, $m)) {
            $body = $m[1];
        }

        $dom = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?><div id="xmu-root">' . $body . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $root = $dom->getElementById('xmu-root');
        if (!$root) {
            return $res;
        }

        $inlineToMd = null;
        $inlineToMd = static function (\DOMNode $node) use (&$inlineToMd): string {
            if ($node->nodeType === XML_TEXT_NODE) {
                return $node->nodeValue ?? '';
            }
            if ($node->nodeType !== XML_ELEMENT_NODE) {
                return '';
            }
            $tag = strtolower($node->nodeName);
            if ($tag === 'br') {
                return "\n";
            }
            $inner = '';
            foreach ($node->childNodes as $child) {
                $inner .= $inlineToMd($child);
            }
            return match ($tag) {
                'code' => '`' . $inner . '`',
                'strong', 'b' => '**' . $inner . '**',
                'em', 'i' => '*' . $inner . '*',
                default => $inner,
            };
        };

        $blockToMd = static function (\DOMNode $node) use ($inlineToMd): string {
            if ($node->nodeType === XML_TEXT_NODE) {
                return trim($node->nodeValue ?? '');
            }
            if ($node->nodeType !== XML_ELEMENT_NODE) {
                return '';
            }
            $tag = strtolower($node->nodeName);
            if ($tag === 'h1') {
                return '';
            }
            if ($tag === 'h3') {
                return '### ' . trim($inlineToMd($node));
            }
            if ($tag === 'h4') {
                return '#### ' . trim($inlineToMd($node));
            }
            if ($tag === 'p') {
                return trim($inlineToMd($node));
            }
            if ($tag === 'pre') {
                $code = $node->textContent ?? '';
                return "```\n" . $code . "\n```";
            }
            if ($tag === 'ul' || $tag === 'ol') {
                $items = [];
                foreach ($node->childNodes as $li) {
                    if ($li->nodeType === XML_ELEMENT_NODE && strtolower($li->nodeName) === 'li') {
                        $items[] = '- ' . trim($inlineToMd($li));
                    }
                }
                return implode("\n", $items);
            }
            if ($tag === 'table') {
                $ths = [];
                $tds = [];
                if ($node instanceof \DOMElement) {
                    foreach ($node->getElementsByTagName('th') as $th) {
                        $ths[] = trim($th->textContent ?? '');
                    }
                    foreach ($node->getElementsByTagName('td') as $td) {
                        $tds[] = $td->textContent ?? '';
                    }
                }
                if ($ths && count($ths) === count($tds)) {
                    $chunks = [];
                    foreach ($ths as $idx => $title) {
                        $chunks[] = "#### {$title}\n\n```\n{$tds[$idx]}\n```";
                    }
                    return implode("\n\n", $chunks);
                }
                return trim($node->textContent ?? '');
            }
            return trim($inlineToMd($node));
        };

        $bucket = 'description';
        $buckets = [
            'description' => [],
            'input_format' => [],
            'output_format' => [],
            'example' => [],
            'limit_and_hint' => [],
        ];

        foreach ($root->childNodes as $child) {
            if ($child->nodeType === XML_ELEMENT_NODE && strtolower($child->nodeName) === 'h2') {
                $title = trim($child->textContent ?? '');
                if (preg_match('/^(题目描述|描述)$/u', $title)) {
                    $bucket = 'description';
                } elseif (preg_match('/^(输入格式|输入)$/u', $title)) {
                    $bucket = 'input_format';
                } elseif (preg_match('/^(输出格式|输出)$/u', $title)) {
                    $bucket = 'output_format';
                } elseif ($title === '样例') {
                    $bucket = 'example';
                } elseif (preg_match('/^样例\h*(输入|输出)\h*[#＃]?\h*\d*\h*[:：]?$/u', $title)) {
                    $bucket = 'example';
                    $buckets[$bucket][] = '### ' . $title;
                } elseif (preg_match('/^(数据范围与提示|数据范围|样例说明|样例解释|提示|说明)$/u', $title)) {
                    $bucket = 'limit_and_hint';
                } else {
                    $buckets[$bucket][] = '### ' . $title;
                }
                continue;
            }
            $md = $blockToMd($child);
            if ($md !== '') {
                $buckets[$bucket][] = $md;
            }
        }

        foreach ($buckets as $key => $parts) {
            $res[$key] = implode("\n\n", $parts);
        }
        return $res;
    }

    public static function linkedSamples(Problem $problem): bool
    {
        return $problem->getProblemstatementType() === 'html' && self::hasSampleSlot((string)$problem->getProblemstatement());
    }

    public static function isOnlineHtml(string $html): bool
    {
        return str_starts_with($html, self::HTML_START) && !preg_match('/<\s*(?:script|iframe|object|embed)\b/i', $html);
    }

    public static function hasSampleSlot(string $html): bool
    {
        return !preg_match('/<\s*(?:script|iframe|object|embed)\b/i', $html)
            && substr_count($html, self::SAMPLE_START) === 1 && substr_count($html, self::SAMPLE_END) === 1
            && strpos($html, self::SAMPLE_START) < strpos($html, self::SAMPLE_END);
    }

    /** 旧题包没有标记。只在样例表与公开文件逐对匹配时原位更新，保留表格后的解释。 */
    public static function sampleTemplate(string $html, array $pairs): ?string
    {
        if (self::hasSampleSlot($html)) {
            return $html;
        }
        if (!$pairs || str_contains($html, self::SAMPLE_START) || str_contains($html, self::SAMPLE_END)
            || preg_match('/<\s*(?:script|iframe|object|embed)\b/i', $html)
            || preg_match_all('~<h2>\s*样例\s*</h2>~u', $html, $heading, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        [$title, $start] = $heading[0][0];
        $end = $start + strlen($title);
        $table = '~\G\s*<table>\s*<thead>\s*<tr>\s*<th\b[^>]*>\s*样例输入\s*(\d*)\s*</th>\s*'
            . '<th\b[^>]*>\s*样例输出\s*\1\s*</th>\s*</tr>\s*</thead>\s*<tbody>\s*<tr>\s*'
            . '<td><pre>([^<]*)</pre></td>\s*<td><pre>([^<]*)</pre></td>\s*</tr>\s*</tbody>\s*</table>~iu';
        $normalize = static fn(string $s) => preg_replace('/\n\z/', '', str_replace(["\r\n", "\r"], "\n", $s));
        foreach ($pairs as [$input, $output]) {
            if (!isset($input, $output) || !preg_match($table, $html, $match, offset: $end)) {
                return null;
            }
            $shownInput = $normalize(html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $shownOutput = $normalize(html_entity_decode($match[3], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            // 部分旧题包生成表格时省略了答案的行末空格。编辑器和下载仍取原文件的完整内容。
            $output = $normalize($output);
            if ($shownInput !== $normalize($input)
                || ($shownOutput !== $output && $shownOutput !== preg_replace('/[ \t]+$/m', '', $output))) {
                return null;
            }
            $end += strlen($match[0]);
        }
        if (!preg_match('~\G\s*(?:(<h[34]\b|<p\b)|<h2\b|</main>|</body>|\z)~i', $html, $after, offset: $end)) {
            return null;
        }
        // 同节仍有解释时，保留它的二级标题，避免解释落入前面的输出格式。
        $prefix = substr($html, 0, $start) . (isset($after[1]) ? "<h2>样例</h2>\n" : '');
        return $prefix . self::SAMPLE_START . self::SAMPLE_END . substr($html, $end);
    }

    /** 只替换已核对的标记区域，逐字节保留原有公式、正文和样例说明。 */
    public static function syncSamples(string $html, array $samples): string
    {
        if (!self::hasSampleSlot($html)) {
            return $html;
        }
        $prefix = substr($html, 0, strpos($html, self::SAMPLE_START));
        $suffix = substr($html, strpos($html, self::SAMPLE_END));
        $tables = self::sampleTables($samples, !str_ends_with($prefix, "<h2>样例</h2>\n"));
        $result = $prefix . self::SAMPLE_START . $tables . $suffix;
        if (strlen($result) > 8 * 1024 * 1024) {
            throw new DomainException('含公开样例的题面不能超过 8 MiB，请缩短样例。');
        }
        return $result;
    }

    /** 对齐在线编辑器的分栏。只处理已渲染的标题，保留代码块和样例中的原文。 */
    public static function renderQojHtml(string $source, array $samples): string
    {
        $body = self::renderMarkdownBody($source);
        $body = preg_replace('~\A<h2>(?:题目描述|描述)</h2>\n~u', '', $body);
        $body = strtr($body, [
            '<h2>输入</h2>' => '<h2>输入格式</h2>',
            '<h2>输出</h2>' => '<h2>输出格式</h2>',
            '<h2>样例说明</h2>' => '<h2>样例</h2>',
            '<h2>样例解释</h2>' => '<h2>样例</h2>',
            '<h2>数据范围</h2>' => '<h2>数据范围与提示</h2>',
        ]);
        return self::document(self::withSamples($body, $samples), true);
    }

    public static function renderMarkdownFragment(string $source, ?array $samples = null): string
    {
        $body = self::renderMarkdownBody($source);
        return $samples === null ? $body : self::withSamples($body, $samples);
    }

    private static function withSamples(string $body, array $samples): string
    {
        $heading = '<h2>样例</h2>';
        $position = strpos($body, $heading);
        if ($position !== false) {
            $position += strlen($heading);
        } else {
            $position = strpos($body, '<h2>数据范围与提示</h2>');
            $position = $position === false ? strlen($body) : $position;
        }
        $prefix = rtrim(substr($body, 0, $position)) . "\n";
        $suffix = "\n" . ltrim(substr($body, $position));
        return $prefix . self::SAMPLE_START . self::sampleTables($samples, !str_ends_with($prefix, $heading . "\n"))
            . self::SAMPLE_END . $suffix;
    }

    /**
     * 将轻量 Markdown / 纯文本题面安全渲染为 XMU Judge 内联 HTML，并自动附加样例表（若有）。
     *
     * @param list<array{0:string,1:string}> $samples
     */
    public static function renderMarkdownHtml(string $source, array $samples = [], bool $linkSamples = false): string
    {
        $body = self::renderMarkdownFragment($source, $linkSamples ? $samples : null);
        if (!$linkSamples && $samples) {
            $body .= "\n" . self::sampleTables($samples, true);
        }
        return self::document($body, $linkSamples);
    }

    private static function document(string $body, bool $linkSamples): string
    {
        $html = self::HTML_START . $body . "\n</main></body></html>\n";
        if ($linkSamples && strlen($html) > 8 * 1024 * 1024) {
            throw new DomainException('含公开样例的题面不能超过 8 MiB，请缩短样例。');
        }
        return $html;
    }

    private static function renderMarkdownBody(string $source): string
    {
        $source = str_replace(["\r\n", "\r"], "\n", trim($source));
        if ($source === '') {
            return '';
        }
        $lines = $source === '' ? [] : explode("\n", $source);
        $out = [];
        $para = [];
        $inCode = false;
        $codeLines = [];
        $inMath = false;
        $mathLines = [];
        $inList = false;

        $escapeInline = static function (string $text): string {
            $parts = preg_split('/(`[^`]+`|\$\$[^$]+\$\$|\$(?!\s)(?:[^$\\\\]|\\\\.)+(?<!\s)\$)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
            $res = '';
            foreach ($parts as $i => $part) {
                if ($i % 2 === 1) {
                    if (str_starts_with($part, '`')) {
                        $res .= '<code>' . htmlspecialchars(substr($part, 1, -1), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code>';
                    } else {
                        $res .= htmlspecialchars($part, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    }
                } else {
                    $esc = htmlspecialchars($part, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $esc = preg_replace('/\*\*([^*]+)\*\*/u', '<strong>$1</strong>', $esc) ?? $esc;
                    $res .= $esc;
                }
            }
            return $res;
        };

        $flushPara = static function () use (&$para, &$out, $escapeInline): void {
            if (!$para) {
                return;
            }
            $escapedLines = array_map(static fn(string $l) => $escapeInline(trim($l)), $para);
            $out[] = '<p>' . implode('<br>', $escapedLines) . '</p>';
            $para = [];
        };

        $flushList = static function () use (&$inList, &$out): void {
            if ($inList) {
                $out[] = '</ul>';
                $inList = false;
            }
        };

        foreach ($lines as $line) {
            if (!$inMath && preg_match('/^\s*```/', $line)) {
                $flushPara();
                $flushList();
                if ($inCode) {
                    $out[] = '<pre><code>' . htmlspecialchars(implode("\n", $codeLines), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code></pre>';
                    $codeLines = [];
                    $inCode = false;
                } else {
                    $inCode = true;
                }
                continue;
            }
            if ($inCode) {
                $codeLines[] = $line;
                continue;
            }
            if (preg_match('/^\s*\$\$\s*$/', $line)) {
                $flushPara();
                $flushList();
                if ($inMath) {
                    $out[] = '<p>$$' . "\n" . htmlspecialchars(implode("\n", $mathLines), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n" . '$$</p>';
                    $mathLines = [];
                    $inMath = false;
                } else {
                    $inMath = true;
                }
                continue;
            }
            if ($inMath) {
                $mathLines[] = $line;
                continue;
            }
            if (trim($line) === '') {
                $flushPara();
                $flushList();
                continue;
            }
            if (preg_match('/^\s*(#{1,4})\s+(.+)$/', $line, $m)) {
                $flushPara();
                $flushList();
                $level = min(4, max(2, strlen($m[1])));
                $out[] = sprintf('<h%d>%s</h%d>', $level, $escapeInline(trim($m[2])), $level);
                continue;
            }
            if (preg_match('/^\s*[-*]\s+(.+)$/', $line, $m)) {
                $flushPara();
                if (!$inList) {
                    $out[] = '<ul>';
                    $inList = true;
                }
                $out[] = '<li>' . $escapeInline(trim($m[1])) . '</li>';
                continue;
            }
            $flushList();
            $para[] = $line;
        }
        if ($inCode && $codeLines) {
            $out[] = '<pre><code>' . htmlspecialchars(implode("\n", $codeLines), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code></pre>';
        }
        if ($inMath && $mathLines) {
            $out[] = '<p>$$' . "\n" . htmlspecialchars(implode("\n", $mathLines), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n" . '$$</p>';
        }
        $flushPara();
        $flushList();

        return implode("\n", $out);
    }

    private static function sampleTables(array $samples, bool $heading): string
    {
        $out = $heading && $samples ? ['<h2>样例</h2>'] : [];
        $bytes = 0;
        foreach ($samples as $idx => [$in, $ans]) {
            if (!isset($in, $ans) || !mb_check_encoding([$in, $ans], 'UTF-8') || str_contains($in, "\0") || str_contains($ans, "\0")) {
                throw new DomainException('题面中的公开样例须为不含空字符的 UTF-8 文本。');
            }
            $num = count($samples) > 1 ? ' ' . ($idx + 1) : '';
            $table = '<table><thead><tr><th>样例输入' . $num . '</th><th>样例输出' . $num . '</th></tr></thead>'
                . '<tbody><tr><td><pre>' . htmlspecialchars($in, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre></td>'
                . '<td><pre>' . htmlspecialchars($ans, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre></td></tr></tbody></table>';
            $bytes += strlen($table);
            if ($bytes > 8 * 1024 * 1024) {
                throw new DomainException('公开样例超过题面大小限制，请缩短样例。');
            }
            $out[] = $table;
        }
        return implode("\n", $out);
    }

    /**
     * @return array{0: list<array{0:string,1:string}>, 1: list<array{0:string,1:string}>}
     */
    private function readTestdataZip(UploadedFile $upload, int &$totalBytes): array
    {
        $zip = new ZipArchive();
        if ($upload->getSize() > self::MAX_FILE_BYTES || $zip->open($upload->getPathname(), ZipArchive::RDONLY) !== true) {
            throw new DomainException('测试数据包 ZIP 须不超过 8 MB 且可正常解压。');
        }
        try {
            if ($zip->numFiles > self::MAX_DATA_FILES) {
                throw new DomainException('测试数据包文件数量过多（最多 512 个文件）。');
            }
            $entries = [];
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $name = $zip->getNameIndex($i);
                if (!is_string($name)) {
                    continue;
                }
                $name = (string)preg_replace('~^(?:\./)+~', '', str_replace('\\', '/', $name));
                if (str_ends_with($name, '/') || str_contains($name, '..') || str_starts_with($name, '__MACOSX/')) {
                    continue;
                }
                if (!preg_match('/^(.+)\.(in|out|ans)$/iD', $name, $match)) {
                    continue;
                }
                $size = $zip->statIndex($i)['size'];
                if ($size < 0 || $size > self::MAX_FILE_BYTES || ($totalBytes + $size) > self::MAX_DATA_BYTES) {
                    throw new DomainException('测试数据单文件限 8 MB，解压后总计限 32 MB。');
                }
                $bytes = @$zip->getFromIndex($i, $size + 1);
                if ($bytes === false || strlen($bytes) !== $size) {
                    throw new DomainException('测试数据包损坏或已加密。');
                }
                $totalBytes += $size;
                self::addTestdataFile($entries, $match[1], $match[2], $bytes);
            }
            $samples = [];
            $secrets = [];
            foreach (self::orderedPairs($entries) as $key => $pair) {
                $base = (string)$key;
                // 正式数据目录优先，兼容站内导出的根目录 sample1.in 等文件。
                $secret = preg_match('~(?:^|/)secret/~i', $base);
                if (!$secret && (preg_match('~(?:^|/)samples?/~i', $base) || preg_match('/^sample(?:[-_]?\d+)?$/iD', $base))) {
                    $samples[] = $pair;
                } else {
                    $secrets[] = $pair;
                }
            }
            if (!$samples && !$secrets) {
                throw new DomainException('测试数据包中未找到成对的 .in 和 .out / .ans 文件。');
            }
            return [$samples, $secrets];
        } finally {
            $zip->close();
        }
    }

    private function read(ZipArchive $zip, bool $ownBuild): array
    {
        if ($zip->numFiles > 1024) {
            throw new DomainException('题包文件过多。');
        }
        $files = [];
        $remaining = 32 * 1024 * 1024;
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = $zip->getNameIndex($i);
            if (!is_string($name) || str_contains($name, '..') || str_starts_with($name, '/')
                || str_contains($name, '\\') || isset($files[$name])) {
                throw new DomainException('题包内有重复文件或无效路径。');
            }
            if (preg_match('~^(output_validators|run|compare)/~', $name)) {
                throw new DomainException('自定义评测程序请交由管理员导入。');
            }
            if (!($ownBuild && preg_match('~^attachments/[^/]+$~D', $name))
                && !preg_match('~^(?:domjudge-problem\.ini|problem\.yaml|\.timelimit|(?:problem_statement/)?problem\.(?:pdf|html|txt)|data/(?:sample|secret)/.+\.(?:in|ans))$~D', $name)) {
                continue;
            }
            $size = $zip->statIndex($i)['size'];
            $config = in_array($name, ['problem.yaml', 'domjudge-problem.ini', '.timelimit'], true);
            if ($size < 0 || $size > min($remaining, $config ? 32768 : 8 * 1024 * 1024)) {
                throw new DomainException('单个文件限 8 MB，解压后的题包限 32 MB，配置文件限 32 KB。');
            }
            $bytes = @$zip->getFromIndex($i, $size + 1);
            if ($bytes === false || strlen($bytes) !== $size) {
                throw new DomainException('题包损坏或已加密。');
            }
            $files[$name] = $bytes;
            $remaining -= $size;
        }
        return $files;
    }

    private function metadata(array $files, ?Contest $contest, ZipArchive $clean, ?string $labelOverride = null): void
    {
        $ini = @parse_ini_string($files['domjudge-problem.ini'] ?? '', false, INI_SCANNER_RAW);
        try {
            $yaml = Yaml::parse($files['problem.yaml'] ?? '') ?? [];
        } catch (ParseException) {
            throw new DomainException('无法解析 problem.yaml。');
        }
        if (!is_array($ini) || !is_array($yaml)) {
            throw new DomainException('请检查 domjudge-problem.ini 和 problem.yaml。');
        }
        if (!empty($ini['special_run']) || !empty($ini['special_compare']) || !empty($yaml['validator_flags'])
            || ($yaml['validation'] ?? 'default') !== 'default' || ($yaml['type'] ?? 'pass-fail') !== 'pass-fail') {
            throw new DomainException('个人账号仅支持使用默认比较器的 pass-fail 题。');
        }
        $name = $yaml['name'] ?? $ini['name'] ?? null;
        if (is_array($name)) {
            $name = $name['en'] ?? reset($name);
        }
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 120 ||
            !mb_check_encoding($name, 'UTF-8') || preg_match('/[\x00-\x1f<>]/', $name)) {
            throw new DomainException('请在题包根目录的 domjudge-problem.ini 或 problem.yaml 中填写有效的 name。');
        }
        $override = trim((string)($labelOverride ?? ''));
        if ($contest !== null) {
            $used = [];
            foreach ($contest->getProblems() as $problem) {
                $used[] = strtoupper($problem->getShortname());
            }
            $label = $override !== '' ? $override : ($ini['short-name'] ?? $this->nextLabel($contest));
            if (!is_string($label) || !preg_match('/\A[A-Za-z0-9_-]{1,16}\z/', $label) || in_array(strtoupper($label), $used, true)) {
                throw new DomainException('请检查题号 short-name，不能留空或与本场已有题号重复。');
            }
        } else {
            $label = $override !== '' ? $override : ($ini['short-name'] ?? 'A');
            if (!is_string($label) || !preg_match('/\A[A-Za-z0-9_-]{1,16}\z/', $label)) {
                $label = 'A';
            }
        }
        $seconds = $ini['timelimit'] ?? trim($files['.timelimit'] ?? '10');
        $memory = $yaml['limits']['memory'] ?? 256;
        $output = $yaml['limits']['output'] ?? 8;
        $color = $ini['color'] ?? XmuContestDraft::DEFAULT_COLOR;
        if (!is_numeric($seconds) || $seconds < 0.01 || $seconds > 60 || !is_numeric($memory) || $memory < 1 || $memory > 2048
            || !is_numeric($output) || $output < 1 || $output > 64 || !is_string($color) || !preg_match('/^#[a-f0-9]{6}$/iD', $color)) {
            throw new DomainException('请检查时间、内存、输出限制和气球颜色。');
        }
        $clean->addFromString('domjudge-problem.ini', sprintf("short-name = \"%s\"\ntimelimit = %g\ncolor = \"%s\"\n", $label, $seconds, $color));
        $clean->addFromString('problem.yaml', Yaml::dump(['name' => trim($name), 'limits' => [
            'memory' => (int)$memory, 'output' => (int)$output,
        ]]));
    }

    private function statement(array $files, ZipArchive $clean, bool $ownBuild): void
    {
        foreach (['pdf', 'html', 'txt'] as $type) {
            $key = "problem.$type";
            $text = $files["problem_statement/$key"] ?? $files[$key] ?? null;
            if ($text === null || trim($text) === '') {
                continue;
            }
            if ($type === 'pdf' ? !str_starts_with($text, '%PDF-') : !mb_check_encoding($text, 'UTF-8')) {
                throw new DomainException('请使用有效的 PDF 或 UTF-8 题面。');
            }
            if ($type === 'html' && !$ownBuild) {
                $text = XmuStatementHtml::wrap($text);
            }
            $clean->addFromString("problem_statement/$key", $text);
            return;
        }
        throw new DomainException('题包缺少 problem.pdf、problem.html 或 problem.txt 题面。');
    }

    private function cases(array $files, ZipArchive $clean): void
    {
        $count = 0;
        ksort($files, SORT_STRING);
        foreach ($files as $name => $data) {
            if (!str_starts_with($name, 'data/')) {
                continue;
            }
            [, $type] = explode('/', $name, 3);
            $input = str_ends_with($name, '.in');
            $base = substr($name, 0, $input ? -3 : -4);
            if (!isset($files[$base . ($input ? '.ans' : '.in')])) {
                throw new DomainException('data/sample 和 data/secret 中的 .in 和 .ans 必须成对。');
            }
            if ($input) {
                $prefix = sprintf('data/%s/%04d', $type, ++$count);
                $clean->addFromString("$prefix.in", $data);
                $clean->addFromString("$prefix.ans", $files[$base . '.ans']);
            }
        }
        if (!$count) {
            throw new DomainException('题包至少需要一组 .in 和 .ans 测试数据。');
        }
    }
}
