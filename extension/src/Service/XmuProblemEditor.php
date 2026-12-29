<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\Problem;
use Doctrine\DBAL\Connection;
use DomainException;
use Symfony\Component\HttpFoundation\InputBag;

/** 在线建题、预览与回填共用同一份字段和公开样例。正式数据不参与表单回填。 */
final class XmuProblemEditor
{
    private const SECTIONS = [
        'description' => '题目描述', 'input_format' => '输入格式', 'output_format' => '输出格式',
        'example' => '样例说明', 'limit_and_hint' => '数据范围与提示',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly ConfigurationService $config,
        private readonly XmuProblemArchive $archive,
        private readonly XmuBuildJobs $jobs,
    ) {}

    /** 编辑和整包替换均须以本页打开时的题目和数据为准。 */
    public function revision(int $pid): string
    {
        $meta = $this->db->fetchAssociative(
            'SELECT p.probid, p.name, p.timelimit, p.memlimit, p.problemstatement_type, SHA2(s.content, 256) AS body
               FROM problem p LEFT JOIN problem_statement_content s USING (probid) WHERE p.probid = ?', [$pid]
        );
        $cases = $this->db->fetchAllNumeric(
            'SELECT testcaseid, ranknumber, sample, md5sum_input, md5sum_output
               FROM testcase WHERE probid = ? AND deleted = 0 ORDER BY ranknumber', [$pid]
        );
        return hash('sha256', serialize([$meta, $cases]));
    }

    public function memory(Problem $problem): int
    {
        return (int)ceil(($problem->getMemlimit() ?: $this->config->get('memory_limit')) / 1024);
    }

    public static function limits(array $fields): array
    {
        $time = filter_var($fields['time_limit'], FILTER_VALIDATE_INT);
        $memory = filter_var($fields['memory_limit'], FILTER_VALIDATE_INT);
        if ($time < 10 || $time > 60000 || $memory < 1 || $memory > 2048) {
            throw new DomainException('时间限制须为 10 至 60000 ms 的整数，内存限制须为 1 至 2048 MiB 的整数。');
        }
        return [$time / 1000, $memory];
    }

    private function samples(int $pid): array
    {
        return $this->db->fetchAllAssociativeIndexed(
            'SELECT t.ranknumber, c.input, c.output FROM testcase t LEFT JOIN testcase_content c USING (testcaseid)
              WHERE t.probid = ? AND t.deleted = 0 AND t.sample = 1 ORDER BY t.ranknumber', [$pid]
        );
    }

    public function fields(?Problem $problem = null, bool $mayChangeData = true): array
    {
        $fields = [
            'title' => $problem?->getName() ?? '',
            'time_limit' => $problem ? (int)round($problem->getTimelimit() * 1000) : 1000,
            'memory_limit' => $problem ? $this->memory($problem) : 256,
            'samples' => [], 'samplesEditable' => true, 'samplesNotice' => '',
            'savedSamples' => [], 'extractedSamples' => false, 'revision' => '',
        ];
        if (!$problem) {
            return $fields + array_fill_keys(array_keys(self::SECTIONS), '');
        }
        $pid = $problem->getProbid();
        $fields['revision'] = $this->revision($pid);
        $type = $problem->getProblemstatementType();
        $summary = $this->db->fetchAssociative(
            'SELECT COUNT(*) AS n, SUM(OCTET_LENGTH(c.input) + OCTET_LENGTH(c.output)) AS size
               FROM testcase t LEFT JOIN testcase_content c USING (testcaseid)
              WHERE t.probid = ? AND t.deleted = 0 AND t.sample = 1', [$pid]
        );
        if ($summary['n'] > 100 || $summary['size'] > 2 * 1024 * 1024) {
            $fields['samplesNotice'] = '样例超过 100 组或 2 MiB，请在「测试数据」中维护。';
        } else {
            $fields['samples'] = array_values($this->samples($pid));
            foreach ($fields['samples'] as $sample) {
                if (!isset($sample['input'], $sample['output']) || !mb_check_encoding($sample, 'UTF-8')
                    || str_contains($sample['input'], "\0") || str_contains($sample['output'], "\0")) {
                    $fields['samplesNotice'] = '样例文件缺失或含二进制内容，请在「测试数据」中维护。';
                    $fields['samples'] = [];
                    break;
                }
            }
        }
        if (!$mayChangeData && $fields['samplesNotice'] === '') {
            $fields['samplesNotice'] = '关联比赛已锁定，公开样例只读。';
        }
        $fields['samplesEditable'] = $fields['samplesNotice'] === '';
        $fields['savedSamples'] = $fields['samples'];
        $template = $type === 'html' ? XmuProblemArchive::sampleTemplate((string)$problem->getProblemstatement(),
            self::filePairs($fields['savedSamples'])) : null;
        $fields += XmuProblemArchive::extractYbtOjSections($problem, $template);
        if ($type === 'html') {
            self::prepareExamples($fields, $template === null && XmuProblemArchive::isOnlineHtml((string)$problem->getProblemstatement()));
        }
        return $fields;
    }

    private static function prepareExamples(array &$fields, bool $mayExtract = true): void
    {
        if ($fields['savedSamples'] || ($fields['samplesEditable'] && $mayExtract)) {
            self::extractSamples($fields);
        }
        // 不把说明、残缺的代码块或与文件不同的输入输出当成测试数据。保留在现有编辑栏中。
        $notes = trim($fields['example']);
        $fields['example'] = '';
        if ($notes !== '') {
            if (!str_starts_with($notes, '### 样例说明')) {
                $notes = "### 样例说明\n\n" . $notes;
            }
            $hints = trim(self::normalize($fields['limit_and_hint']));
            if ($hints !== $notes && !str_ends_with($hints, "\n\n" . $notes)) {
                $fields['limit_and_hint'] = trim($hints . "\n\n" . $notes);
            }
        }
    }

    /** 旧题表格和手写样例经 extractYbtOjSections 转成相同的标题、围栏形式。只接受连续、同号的输入输出。 */
    private static function extractSamples(array &$fields): void
    {
        // 文件末尾通常多一个换行。其他空白、大小写和额外的空行都有可能是样例的一部分。
        $identity = static fn(string $in, string $out): string =>
            hash('sha256', self::withFinalNewline(self::normalize($in)) . "\0" . self::withFinalNewline(self::normalize($out)));
        $existing = $found = $sections = [];
        foreach (array_merge($fields['savedSamples'], $fields['samples']) as $sample) {
            if (!$fields['savedSamples'] && trim($sample['input']) === '' && trim($sample['output']) === '') {
                continue;
            }
            $existing[$identity($sample['input'], $sample['output'])] = true;
        }
        $fence = "\n```\n";
        foreach (array_keys(self::SECTIONS) as $key) {
            $parts = explode($fence, "\n" . self::normalize($fields[$key]) . "\n");
            $count = count($parts);
            if ($count < 5 || $count % 2 === 0) {
                continue;
            }
            $remaining = [];
            $start = 0;
            // 偶数段为正文，奇数段为代码。输入、输出之间只允许对应标题，防止吞掉说明或把程序当成样例。
            for ($i = 0; $i + 4 < $count; $i += 2) {
                if (!preg_match('/(?:^|\n)(?:#{2,4}\h+)?样例\h*输入\h*[#＃]?\h*(\d*)\h*[:：]?\s*$/u', $parts[$i], $in)
                    || !preg_match('/^\s*(?:#{2,4}\h+)?样例\h*输出\h*[#＃]?\h*(\d*)\h*[:：]?\s*$/u', $parts[$i + 2], $out)
                    || $in[1] !== $out[1]) {
                    continue;
                }
                $input = $parts[$i + 1];
                $output = $parts[$i + 3];
                $id = $identity($input, $output);
                if ($existing ? !isset($existing[$id]) : (trim($input) === '' || trim($output) === '')) {
                    continue;
                }
                $found[$id] = compact('input', 'output');
                $parts[$i] = substr($parts[$i], 0, -strlen($in[0]));
                $remaining[] = implode($fence, array_slice($parts, $start, $i + 1 - $start));
                $start = $i + 4;
                $i += 2;
            }
            if ($remaining) {
                $remaining[] = implode($fence, array_slice($parts, $start));
                $sections[$key] = trim(implode("\n", $remaining));
            }
        }
        if (!$found) {
            return;
        }
        if (!$existing) {
            // 有冲突或超出表单限制时保持原文，不能只删掉部分样例。
            try {
                self::pairs(['samples' => array_values($found)]);
            } catch (DomainException) {
                return;
            }
            $fields['samples'] = array_values($found);
        }
        $fields['extractedSamples'] = true;
        $fields = $sections + $fields;
    }

    public static function submitted(InputBag $form, array $fields): array
    {
        $fields['title'] = trim($form->getString('title', $form->getString('name')));
        $fields['revision'] = $form->getString('revision');
        foreach (self::SECTIONS as $key => $label) {
            $fields[$key] = $form->getString($key, $fields[$key]);
        }
        if ($fields['description'] === '' && $form->has('statement')) {
            $fields['description'] = $form->getString('statement');
        }
        if ($form->has('time_limit')) {
            $fields['time_limit'] = $form->getString('time_limit');
        } elseif ($form->has('timelimit')) {
            $fields['time_limit'] = (float)$form->getString('timelimit') * 1000;
        }
        $fields['memory_limit'] = $form->getString('memory_limit', $form->getString('memlimit', (string)$fields['memory_limit']));
        if ($form->getString('samples_form') === '1') {
            if (!$fields['samplesEditable']) {
                throw new DomainException('当前不能修改公开样例，请刷新页面后重试。');
            }
            $input = $form->all('sample_input');
            $output = $form->all('sample_output');
            $origins = $form->all('sample_origin');
            if (!array_is_list($input) || !array_is_list($output) || count($input) !== count($output)
                || ($origins && (!array_is_list($origins) || count($origins) !== count($input)))) {
                throw new DomainException('请填写成对的样例输入和输出。');
            }
            $fields['samples'] = [];
            foreach ($input as $i => $value) {
                $origin = $origins ? $origins[$i] : '';
                if (!is_string($value) || !is_string($output[$i]) || !is_string($origin)
                    || ($origin !== '' && !ctype_digit($origin))) {
                    throw new DomainException('样例格式不正确。');
                }
                $sample = ['input' => $value, 'output' => $output[$i]];
                if ($origins) {
                    $sample['origin'] = $origin;
                }
                $fields['samples'][] = $sample;
            }
            // 旧页面没有原组序号。校验失败回填前先找回原组，不能把删除后的行号当成文件序号。
            $fields['samples'] = self::withOrigins($fields['samples'], $fields['savedSamples']);
        }
        if ($form->has('example')) {
            // 旧标签页仍会发送手写栏。写入或校验失败回显前，先转入新版能继续修改的控件。
            if ($form->getString('samples_form') !== '1') {
                $fields['samples'] = $fields['savedSamples'];
            }
            $fields['example'] = self::normalize($fields['example']);
            self::prepareExamples($fields);
        }
        return $fields;
    }

    private static function normalize(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    private static function withFinalNewline(string $text): string
    {
        return str_ends_with($text, "\n") ? $text : $text . "\n";
    }

    private static function withOrigins(array $samples, array $original): array
    {
        if (!$original || !$samples || isset($samples[0]['origin'])) {
            return $samples;
        }
        $normalize = static fn(array $pair): array => [self::normalize($pair['input']), self::normalize($pair['output'])];
        $saved = array_map($normalize, $original);
        $pending = array_map($normalize, $samples);
        // 先按原顺序分配完整匹配的组，避免修改过的行占用后面未改的文件。
        foreach ($pending as $i => $pair) {
            $index = array_search($pair, $saved, true);
            if ($index !== false) {
                $samples[$i]['origin'] = (string)$index;
                unset($saved[$index], $pending[$i]);
            }
        }
        // 只改一侧时，仅当新旧两边都能唯一对应才跨行匹配。重复答案等歧义仍按原位置处理。
        $matches = $uses = [];
        foreach ($pending as $i => [$input, $output]) {
            foreach ($saved as $index => [$oldInput, $oldOutput]) {
                if ($input === $oldInput || $output === $oldOutput) {
                    $matches[$i][$index] = $uses[$index][$i] = true;
                }
            }
        }
        foreach ($pending as $i => $pair) {
            $index = array_key_first($matches[$i] ?? []);
            if ($index === null || count($matches[$i]) !== 1 || count($uses[$index]) !== 1) {
                $index = isset($matches[$i][$i]) ? $i : '';
            }
            $samples[$i]['origin'] = (string)$index;
        }
        return $samples;
    }

    public static function pairs(array $fields, array $original = []): array
    {
        if (count($fields['samples']) > 100) {
            throw new DomainException('公开样例最多 100 组，请移除多余的样例。');
        }
        $pairs = $seen = [];
        $bytes = 0;
        foreach (self::withOrigins($fields['samples'], $original) as $i => $pair) {
            $number = $i + 1;
            $input = self::normalize($pair['input']);
            $output = self::normalize($pair['output']);
            if (!mb_check_encoding($pair, 'UTF-8') || str_contains($input, "\0") || str_contains($output, "\0")) {
                throw new DomainException("样例 {$number} 须为不含空字符的 UTF-8 文本。");
            }
            // 浏览器会转换换行。原组编号区分文本相同、换行不同的样例。
            $index = $pair['origin'] ?? '';
            $old = $original[$index] ?? null;
            $unchanged = $old && $input === self::normalize($old['input']) && $output === self::normalize($old['output']);
            if (!$unchanged && trim($input) === '' && trim($output) === '') {
                continue;
            }
            if (!$unchanged && (trim($input) === '' || trim($output) === '')) {
                throw new DomainException("请补全样例 {$number} 的输入和输出，或清空这一组。");
            }
            $key = XmuProblemTrial::inputKey($input);
            if (isset($seen[$key]) && (!$unchanged || !$seen[$key]['unchanged'])) {
                throw new DomainException("样例 {$number} 与样例 {$seen[$key]['number']} 的输入重复。");
            }
            $seen[$key] = compact('number', 'unchanged');
            if ($unchanged) {
                [$input, $output] = [$old['input'], $old['output']];
                unset($original[$index]);
            } else {
                // 删除前一组会改变表单位置。只改一侧时，按原组保留另一侧的 CRLF 和文件末尾。
                $input = $old && $input === self::normalize($old['input'])
                    ? $old['input'] : self::withFinalNewline($input);
                $output = $old && $output === self::normalize($old['output'])
                    ? $old['output'] : self::withFinalNewline($output);
            }
            $bytes += strlen($input) + strlen($output);
            if ($bytes > 2 * 1024 * 1024) {
                throw new DomainException('公开样例合计不能超过 2 MiB。');
            }
            $pairs[] = [$input, $output];
        }
        return $pairs;
    }

    private function savedPairs(Problem $problem, array $fields): array
    {
        $cases = $fields['savedSamples'];
        if (!$cases && !$fields['samplesEditable'] && XmuProblemArchive::linkedSamples($problem)) {
            $cases = array_values($this->samples($problem->getProbid()));
        }
        return self::filePairs($cases);
    }

    private static function filePairs(array $cases): array
    {
        return array_map(static fn(array $case) => [$case['input'], $case['output']], $cases);
    }

    public function hasSampleTemplate(Problem $problem): bool
    {
        if ($problem->getProblemstatementType() !== 'html') {
            return false;
        }
        $html = (string)$problem->getProblemstatement();
        return XmuProblemArchive::isOnlineHtml($html) || XmuProblemArchive::hasSampleSlot($html)
            || XmuProblemArchive::sampleTemplate($html, self::filePairs($this->samples($problem->getProbid()))) !== null;
    }

    /** 数据页核对和写入时使用同一份样例变更。正式点从不参与题面生成。 */
    public function dataStatement(Problem $problem, string $mode, array $samples, array $remove = []): ?string
    {
        if ($problem->getProblemstatementType() !== 'html' || ($mode === 'append' && !$samples)) {
            return null;
        }
        $current = self::filePairs($this->samples($problem->getProbid()));
        $next = match ($mode) {
            'delete' => array_values(array_diff_key($current, array_flip($remove))),
            'append' => array_merge($current, $samples),
            'replace' => $samples,
        };
        if ($next === array_values($current)) {
            return null;
        }
        $html = (string)$problem->getProblemstatement();
        $template = XmuProblemArchive::sampleTemplate($html, $current);
        if ($template !== null) {
            return XmuProblemArchive::syncSamples($template, $next);
        }
        if (XmuProblemArchive::isOnlineHtml($html)) {
            // 只合并与变更前后文件相同的手写样例。其他内容留作说明，删空后也不再提取为文件。
            $fields = XmuProblemArchive::extractYbtOjSections($problem);
            $fields += ['samples' => [], 'savedSamples' => [], 'samplesEditable' => false];
            foreach (array_merge($current, $samples) as [$input, $output]) {
                if (isset($input, $output)) {
                    $fields['savedSamples'][] = compact('input', 'output');
                }
            }
            self::prepareExamples($fields, false);
            return XmuProblemArchive::renderMarkdownHtml(self::markdown($fields), $next, true);
        }
        return null;
    }

    public function preview(InputBag $form, ?Problem $problem, bool $mayChangeData): string
    {
        $original = $this->fields($problem, $mayChangeData);
        $fields = self::submitted($form, $original);
        $pairs = null;
        if ($form->getString('samples_form') === '1') {
            $pairs = self::pairs($fields, $original['savedSamples']);
        } elseif ($problem && ($original['savedSamples'] || XmuProblemArchive::linkedSamples($problem))) {
            $pairs = $this->savedPairs($problem, $original);
        }
        // 仅改标题或限制时，保存会保留 TXT 原件。预览也应按纯文本显示。
        if ($problem?->getProblemstatementType() === 'txt' && self::markdown($fields, false) === self::markdown($original, false)) {
            return '<pre class="xmu-statement-txt">'
                . htmlspecialchars((string)$problem->getProblemstatement(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>'
                . ($pairs ? XmuProblemArchive::renderMarkdownFragment('', $pairs) : '');
        }
        return XmuProblemArchive::renderMarkdownFragment(self::markdown($fields), $pairs);
    }

    public static function markdown(array $fields, bool $validate = true): string
    {
        $parts = [];
        foreach (self::SECTIONS as $key => $label) {
            $parts[] = $text = self::normalize($fields[$key]);
            if (!$validate) {
                continue;
            }
            // 分栏的围栏不能延伸到下一栏。与 Markdown 渲染器使用相同的两种块定界符。
            $block = null;
            foreach (explode("\n", $text) as $line) {
                if ($block !== '公式' && preg_match('/^\s*```/', $line)) {
                    $block = $block ? null : '代码';
                } elseif ($block !== '代码' && preg_match('/^\s*\$\$\s*$/', $line)) {
                    $block = $block ? null : '公式';
                }
            }
            if ($block) {
                throw new DomainException("「{$label}」中有未闭合的{$block}块，请补上结束标记。");
            }
        }
        $markdown = XmuProblemArchive::composeYbtOjMarkdown(...$parts);
        if ($validate && (!mb_check_encoding($markdown, 'UTF-8') || str_contains($markdown, "\0") || strlen($markdown) > 2 * 1024 * 1024)) {
            throw new DomainException('请填写不超过 2 MiB 的 UTF-8 题面。');
        }
        return $markdown;
    }

    /** 在题目行锁内再次核对版本和权限后写入。 */
    public function save(Problem $problem, int $uid, array $original, array $fields, bool $changeSamples, bool $mayChangeData): void
    {
        if (!hash_equals($this->revision($problem->getProbid()), $fields['revision'])) {
            throw new DomainException('题目或数据已在其他页面更新。请保留当前修改，刷新后核对。');
        }
        $name = $fields['title'];
        if ($name === '' || mb_strlen($name) > 120 || !mb_check_encoding($name, 'UTF-8') || preg_match('/[\x00-\x1f<>]/', $name)) {
            throw new DomainException('请填写有效的题目标题（最多 120 个字符）。');
        }
        if (!$mayChangeData && ((string)$original['time_limit'] !== (string)$fields['time_limit']
            || (string)$original['memory_limit'] !== (string)$fields['memory_limit'])) {
            throw new DomainException('关联比赛已锁定，不能修改时间和内存限制。');
        }
        $linked = XmuProblemArchive::linkedSamples($problem);
        $markdown = self::markdown($fields, false);
        $before = self::markdown($original, false);
        $oldPairs = $this->savedPairs($problem, $original);
        $pairs = $changeSamples ? self::pairs($fields, $original['savedSamples']) : $oldPairs;
        if (!$changeSamples && $original['samplesEditable'] && $original['extractedSamples'] && $markdown !== $before) {
            throw new DomainException('请刷新页面，核对公开样例后重新保存。');
        }
        $html = $problem->getProblemstatementType() === 'html' ? (string)$problem->getProblemstatement() : '';
        $online = XmuProblemArchive::isOnlineHtml($html);
        // 导入题只改样例时不能把原 HTML、PDF 或沙箱内容重建成 Markdown。
        $template = $pairs !== $oldPairs && $html !== '' ? XmuProblemArchive::sampleTemplate($html, $oldPairs) : null;
        $clean = $changeSamples && $original['extractedSamples'] && $online;
        $attach = !$linked && $changeSamples && ($pairs || $oldPairs || $clean)
            && ($online || $markdown !== $before);
        if (($attach || $oldPairs !== $pairs) && !$mayChangeData) {
            throw new DomainException('关联比赛已锁定，不能修改公开样例。');
        }
        if ($markdown === '' && ($before !== '' || $attach)) {
            throw new DomainException('请填写题面内容。');
        }
        if ($mayChangeData) {
            [$seconds, $memory] = self::limits($fields);
            if ($original['time_limit'] !== (int)$fields['time_limit']) {
                $problem->setTimelimit($seconds);
            }
            if ($original['memory_limit'] !== $memory) {
                $problem->setMemlimit($memory * 1024);
            }
        }
        $problem->setName($name);
        if ($markdown !== $before || $attach || $clean) {
            $includeSamples = $linked || $attach || (!$original['samplesEditable'] && $oldPairs);
            XmuProblemArchive::updateStatement($problem, self::markdown($fields), false, null, $includeSamples ? $pairs : null);
        } elseif ($template !== null) {
            $problem->getProblemStatementContent()->setContent(XmuProblemArchive::syncSamples($template, $pairs));
        }
        if ($changeSamples && $oldPairs !== $pairs) {
            $this->archive->replaceSamples($problem, $pairs);
        }
        if ($attach || (!$linked && $template !== null)) {
            $this->jobs->linkSamples($problem->getProbid(), $uid, $oldPairs);
        }
    }
}
