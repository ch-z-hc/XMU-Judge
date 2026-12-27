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
        return $this->db->fetchAllAssociative(
            'SELECT c.input, c.output FROM testcase t LEFT JOIN testcase_content c USING (testcaseid)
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
            'linkExisting' => false, 'linkSamples' => false, 'revision' => '',
        ];
        if (!$problem) {
            return $fields + array_fill_keys(array_keys(self::SECTIONS), '');
        }
        $pid = $problem->getProbid();
        $fields['revision'] = $this->revision($pid);
        $fields += XmuProblemArchive::extractYbtOjSections($problem);
        $type = $problem->getProblemstatementType();
        $linked = XmuProblemArchive::linkedSamples($problem);
        if (!$mayChangeData) {
            $fields['samplesNotice'] = '题目已发布或已有提交，本页保留原有公开样例。';
        } elseif ($type === 'pdf' || ($type === 'html' && !XmuProblemArchive::isOnlineHtml((string)$problem->getProblemstatement()))) {
            $fields['samplesNotice'] = '原题面与样例文件分开保存。只修改标题或限制会保留原题面。';
        } else {
            $summary = $this->db->fetchAssociative(
                'SELECT COUNT(*) AS n, SUM(OCTET_LENGTH(c.input) + OCTET_LENGTH(c.output)) AS size
                   FROM testcase t LEFT JOIN testcase_content c USING (testcaseid)
                  WHERE t.probid = ? AND t.deleted = 0 AND t.sample = 1', [$pid]
            );
            if ($summary['n'] > 100 || $summary['size'] > 2 * 1024 * 1024) {
                $fields['samplesNotice'] = '样例超过 100 组或 2 MiB，请在「测试数据」中维护。';
            } else {
                $fields['samples'] = $this->samples($pid);
                foreach ($fields['samples'] as $sample) {
                    if (!isset($sample['input'], $sample['output']) || !mb_check_encoding($sample, 'UTF-8')
                        || str_contains($sample['input'], "\0") || str_contains($sample['output'], "\0")) {
                        $fields['samplesNotice'] = '样例文件缺失或含二进制内容，请在「测试数据」中维护。';
                        $fields['samples'] = [];
                        break;
                    }
                }
                $fields['linkExisting'] = !$linked && (bool)$fields['samples'];
            }
        }
        $fields['samplesEditable'] = $fields['samplesNotice'] === '';
        if ($fields['linkExisting']) {
            $fields['samplesNotice'] = '原有手写样例与说明会保留。关联后，请检查是否有重复内容。';
        }
        return $fields;
    }

    public static function submitted(InputBag $form, array $fields): array
    {
        $fields['title'] = trim($form->getString('title', $form->getString('name')));
        $fields['revision'] = $form->getString('revision');
        foreach (self::SECTIONS as $key => $label) {
            $fields[$key] = $form->getString($key);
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
        $fields['linkSamples'] = $form->getString('link_samples') === '1';
        if ($form->getString('samples_form') === '1') {
            if (!$fields['samplesEditable'] || ($fields['linkExisting'] && !$fields['linkSamples'])) {
                throw new DomainException('请先确认关联或刷新页面后再编辑公开样例。');
            }
            $input = $form->all('sample_input');
            $output = $form->all('sample_output');
            if (!array_is_list($input) || !array_is_list($output) || count($input) !== count($output)) {
                throw new DomainException('请填写成对的样例输入和输出。');
            }
            $fields['samples'] = [];
            foreach ($input as $i => $value) {
                if (!is_string($value) || !is_string($output[$i])) {
                    throw new DomainException('样例格式不正确。');
                }
                $fields['samples'][] = ['input' => $value, 'output' => $output[$i]];
            }
        }
        return $fields;
    }

    private static function normalize(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    public static function pairs(array $fields, array $original = []): array
    {
        if (count($fields['samples']) > 100) {
            throw new DomainException('公开样例最多 100 组，请移除多余的样例。');
        }
        // 浏览器会转换换行。按整对内容匹配，让删除或移动前一组后的旧文件仍保持原始字节。
        $saved = [];
        foreach ($original as $pair) {
            $key = hash('sha256', self::normalize($pair['input']) . "\0" . self::normalize($pair['output']));
            $saved[$key][] = [$pair['input'], $pair['output']];
        }
        $pairs = $seen = [];
        $bytes = 0;
        foreach ($fields['samples'] as $i => $pair) {
            $number = $i + 1;
            $input = self::normalize($pair['input']);
            $output = self::normalize($pair['output']);
            if (!mb_check_encoding($pair, 'UTF-8') || str_contains($input, "\0") || str_contains($output, "\0")) {
                throw new DomainException("样例 {$number} 须为不含空字符的 UTF-8 文本。");
            }
            $identity = hash('sha256', $input . "\0" . $output);
            $unchanged = !empty($saved[$identity]);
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
                [$input, $output] = array_shift($saved[$identity]);
            } else {
                $input .= str_ends_with($input, "\n") ? '' : "\n";
                $output .= str_ends_with($output, "\n") ? '' : "\n";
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
        $cases = $fields['samples'];
        if (!$fields['samplesEditable'] && XmuProblemArchive::linkedSamples($problem)) {
            $cases = $this->samples($problem->getProbid());
        }
        return array_map(static fn(array $case) => [$case['input'], $case['output']], $cases);
    }

    public function preview(InputBag $form, ?Problem $problem, bool $canApply): string
    {
        $original = $this->fields($problem, $canApply);
        $fields = self::submitted($form, $original);
        $pairs = null;
        if ($form->getString('samples_form') === '1') {
            $pairs = self::pairs($fields, $original['samples']);
        } elseif ($problem && XmuProblemArchive::linkedSamples($problem)) {
            $pairs = $this->savedPairs($problem, $original);
        }
        // 仅改标题或限制时，保存会保留 TXT 原件。预览也应按纯文本显示。
        if (!$pairs && $problem?->getProblemstatementType() === 'txt'
            && self::markdown($fields, false) === self::markdown($original, false)) {
            return '<pre class="xmu-statement-txt">'
                . htmlspecialchars((string)$problem->getProblemstatement(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';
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
        [$seconds, $memory] = self::limits($fields);
        $linked = XmuProblemArchive::linkedSamples($problem);
        $markdown = self::markdown($fields, false);
        $before = self::markdown($original, false);
        $oldPairs = $this->savedPairs($problem, $original);
        $pairs = $changeSamples ? self::pairs($fields, $original['samples']) : $oldPairs;
        $attach = !$linked && $changeSamples && (bool)$pairs;
        if (($attach || $oldPairs !== $pairs) && !$mayChangeData) {
            throw new DomainException('已发布或已有提交的题目不能修改公开样例。');
        }
        if ($markdown === '' && ($before !== '' || $attach)) {
            throw new DomainException('请填写题面内容。');
        }
        $problem->setName($name);
        if ($original['time_limit'] !== (int)$fields['time_limit']) {
            $problem->setTimelimit($seconds);
        }
        if ($original['memory_limit'] !== $memory) {
            $problem->setMemlimit($memory * 1024);
        }
        if ($markdown !== $before || $attach) {
            XmuProblemArchive::updateStatement($problem, self::markdown($fields), false, null, $linked || $attach ? $pairs : null);
        } elseif ($linked && $oldPairs !== $pairs) {
            $problem->getProblemStatementContent()->setContent(XmuProblemArchive::syncSamples($problem->getProblemstatement(), $pairs));
        }
        if ($changeSamples && $oldPairs !== $pairs) {
            $this->archive->replaceSamples($problem, $pairs);
        }
        if ($attach) {
            $this->jobs->linkSamples($problem->getProbid(), $uid, $oldPairs);
        }
    }
}
