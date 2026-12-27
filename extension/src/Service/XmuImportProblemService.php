<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\{Contest, Problem, SubmissionSource};
use App\Form\Extension\XmuProblemUploadExtension;
use Doctrine\DBAL\Connection;
use DomainException;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\Service\Attribute\Required;
use ZipArchive;

/** 只适配后台题包表单。API、命令行和其他导入继续走原生逻辑。 */
#[AsDecorator(decorates: ImportProblemService::class)]
final class XmuImportProblemService extends ImportProblemService
{
    #[Required] public RequestStack $requests;
    #[Required] public XmuContestDraft $drafts;
    #[Required] public XmuProblemAccess $access;

    /** 允许当前草稿已有的验题和其他空草稿，不从本场入口覆盖受保护的共享题。 */
    public static function allowsDraftUpdate(Connection $db, int $cid, int $pid): bool
    {
        return !$db->fetchOne(
            'SELECT 1 FROM contestproblem cp JOIN contest c ON c.cid = cp.cid
               LEFT JOIN xmu_contest_author a ON a.cid = c.cid
               LEFT JOIN xmu_rated_contest r ON r.cid = c.cid
              WHERE cp.probid = ? AND cp.cid <> ?
                AND (NOT (' . XmuContestCheck::EDITABLE_DRAFT . ') OR r.cid IS NOT NULL
                     OR EXISTS (SELECT 1 FROM submission sub WHERE sub.cid = cp.cid AND sub.probid = cp.probid))
              LIMIT 1', [$pid, $cid]
        );
    }

    public function importZippedProblem(
        ZipArchive $zip, string $clientName, ?Problem $problem = null, ?Contest $contest = null, ?array &$messages = []
    ): ?Problem {
        $request = $this->requests->getCurrentRequest();
        if (!$request?->attributes->has(XmuProblemUploadExtension::TARGET)) {
            return parent::importZippedProblem($zip, $clientName, $problem, $contest, $messages);
        }

        // 使用表单验证过的场次，避免上游编辑控制器将另一场「当前比赛」代入本场验题。
        $contest = $request->attributes->get(XmuProblemUploadExtension::TARGET);
        $verify = $problem && $request->query->getInt('contest');
        $db = $this->em->getConnection();
        try {
            $contests = $verify ? $this->access->contests($problem->getProbid()) : [];
            $result = $db->transactional(function () use ($db, $contest, $problem, $zip, $clientName, $verify, $contests, $request, &$messages) {
                $cid = $contest?->getCid();
                if ($verify) {
                    $pid = $problem->getProbid();
                    $this->access->lockForApply($pid, $contests, $request->request->getString('impact'));
                    $this->drafts->requireEditable($cid, true);
                    if (!$this->drafts->includes($cid, $pid)) {
                        throw new DomainException('题目已移出本场，请返回比赛设置核对。');
                    }
                    if (!self::allowsDraftUpdate($db, $cid, $pid)) {
                        throw new DomainException('本题已用于其他受保护的比赛，不能从本场验题替换。');
                    }
                    $team = $this->dj->getUser()->getTeam();
                    if (!$team) {
                        throw new DomainException('请先为当前管理员关联验题队伍。');
                    }
                    $this->verifyContents($zip);
                    $this->verifyTeam($zip, $team->getName());
                } elseif ($cid) {
                    $state = $db->fetchAssociative('SELECT is_locked, finalizetime FROM contest WHERE cid = ? FOR UPDATE', [$cid]);
                    if (!$state || $state['is_locked'] || $state['finalizetime'] !== null) {
                        throw new DomainException('比赛已锁定、成绩已确认或场次已移除，未导入题包。请重新选择比赛。');
                    }
                }

                $high = (int)$db->fetchOne('SELECT MAX(submitid) FROM submission');
                $saved = $this->importArchive($zip, $clientName, $problem, $contest, $messages);
                if (!$saved) {
                    if ($problem && str_starts_with($messages['danger'][0] ?? '', 'Error: External ID of problem to import into')) {
                        $messages['danger'] = [];
                        throw new DomainException('题包与原题的外部 ID 不一致。使用题库试判包时请保留原文件名。');
                    }
                    throw new DomainException('题包未导入。');
                }
                $pid = $saved->getProbid();
                // DOMjudge 更新已有题时把空参数写为 ''，与手动保存、新建时的 NULL 统一。
                $db->executeStatement('UPDATE problem SET special_compare_args = NULL
                    WHERE probid = ? AND OCTET_LENGTH(special_compare_args) = 0', [$pid]);
                $added = $cid ? (int)$db->fetchOne(
                    'SELECT COUNT(*) FROM submission WHERE cid = ? AND probid = ? AND submitid > ? AND source = ? AND valid = 1',
                    [$cid, $pid, $high, SubmissionSource::PROBLEM_IMPORT->value]
                ) : 0;
                $this->feedback($messages, $added, $pid);
                if ($verify && $db->fetchOne(
                    'SELECT 1 FROM submission WHERE cid = ? AND probid = ? AND submitid > ? AND source = ?
                       AND (teamid IS NULL OR teamid <> ?) LIMIT 1',
                    [$cid, $pid, $high, SubmissionSource::PROBLEM_IMPORT->value, $team->getTeamid()]
                )) {
                    throw new DomainException('验题队伍已变化，请重新核对。原题未更改。');
                }
                if ($verify && (!$added || $messages['danger'])) {
                    throw new DomainException('题包未完整导入，本场验题入队 0 份，未替换原题。');
                }
                return $saved;
            });
            if ($verify) {
                $request->attributes->set(XmuProblemUploadExtension::RETURN_TO_DRAFT, [
                    'id' => $contest->getCid(), '_fragment' => 'problem-' . $result->getProbid(),
                ]);
            }
            return $result;
        } catch (DomainException $e) {
            $messages['info'] = [];
            $messages['danger'][] = $e->getMessage();
            return null;
        }
    }

    /** 原生导入会按队名覆盖登录账号的队伍。专用入口只允许本队，保留语言等其他元数据。 */
    private function verifyTeam(ZipArchive $zip, string $teamName): void
    {
        $metadata = $zip->getFromName('submissions.json');
        if ($metadata === false) {
            return;
        }
        $entries = json_decode($metadata, true);
        if (!is_array($entries)) {
            throw new DomainException('submissions.json 格式无效。');
        }
        $named = false;
        foreach ($entries as $entry) {
            if (isset($entry['team'])) {
                if ($entry['team'] !== $teamName) {
                    throw new DomainException('本场验题只能使用当前账号关联的队伍，请移除 submissions.json 中的 team 字段。');
                }
                $named = true;
            }
        }
        if ($named && (int)$this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM team WHERE name = ?', [$teamName]) !== 1) {
            throw new DomainException('队名不唯一，请移除 submissions.json 中的 team 字段。');
        }
    }

    /** 从比赛进入时，避免把只含程序或只含数据的 ZIP 当成完整的验题包并覆盖原题。 */
    private function verifyContents(ZipArchive $zip): void
    {
        $hasCode = $hasCase = $hasStatement = false;
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $file = $zip->getNameIndex($i);
            if (preg_match('~^(?:problem_statement/)?problem[.](?:pdf|html|txt)$~D', $file) && $zip->statIndex($i)['size']) {
                $hasStatement = true;
            }
            if (preg_match('~^submissions/[^/]+/(?:[^/]+/)?[^/]+$~D', $file)) {
                $hasCode = true;
            }
            if (preg_match('~^data/secret/.+[.]in$~D', $file)
                && $zip->locateName(substr($file, 0, -3) . '.ans') !== false) {
                $hasCase = true;
            }
        }
        if (!$hasCode) {
            throw new DomainException('验题入队 0 份。请在题包的 submissions 目录中加入已获授权的标程或错解，原题未更改。');
        }
        if (!$hasCase || !$hasStatement) {
            throw new DomainException('验题需要包含题面、正式输入和答案的完整题包，原题未更改。');
        }
    }

    private function importArchive(ZipArchive $zip, string $name, ?Problem $problem, ?Contest $contest, array &$messages): ?Problem
    {
        $ini = $zip->getFromName('domjudge-problem.ini');
        if ($ini === false && $zip->locateName('problem.yaml') === false) {
            throw new DomainException('题包缺少 domjudge-problem.ini 或 problem.yaml，请检查 ZIP 根目录。');
        }
        $meta = $ini === false ? [] : @parse_ini_string($ini);
        if (!is_array($meta) || is_array($meta['externalid'] ?? null) || is_array($meta['short-name'] ?? null)) {
            throw new DomainException('domjudge-problem.ini 无法解析，请修正后导入。');
        }
        if ($problem) {
            // 本站试判导出的 ZIP 不携带外部 ID。只接受指向所选原题、题名也相符的下载包。
            $id = $problem->getExternalid();
            if (!array_key_exists('externalid', $meta) && $name === 'problem-' . $problem->getProbid() . '.zip'
                && $id !== null && preg_match('/^[a-zA-Z0-9_-]+$/D', $id)) {
                $yaml = $zip->getFromName('problem.yaml');
                try {
                    $parsed = $yaml === false ? null : Yaml::parse($yaml);
                } catch (ParseException) {
                    $parsed = null;
                }
                if (!is_array($parsed) || ($parsed['name'] ?? null) !== $problem->getName()) {
                    throw new DomainException('下载包题名与当前题目不一致，请核对题号和题名。');
                }
                // 仅补上游按文件名推导的标识，显式 externalid 仍须完全匹配。
                $name = $id . '.zip';
            }
            if (array_key_exists('externalid', $meta) && $meta['externalid'] !== $id) {
                throw new DomainException('题包的外部 ID 与当前题目不一致，原题未更改。');
            }
        }
        if ($problem || !$contest || trim((string)($meta['short-name'] ?? '')) !== '') {
            return parent::importZippedProblem($zip, $name, $problem, $contest, $messages);
        }

        // 新建时分离赛内题号和文件名。上游依然按文件名生成外部 ID，原包不变。
        $used = $this->drafts->labels($contest);
        [$label] = XmuContestDraft::defaults(count($used), $used ? end($used) : '');
        if (!preg_match('/\A[A-Za-z0-9_-]{1,16}\z/', $label)) {
            throw new DomainException('无法自动分配题号，请在题包中指定 short-name。');
        }
        $temp = tempnam($this->dj->getDomjudgeTmpDir(), 'xmu-import-');
        if (!$temp) {
            throw new DomainException('无法准备临时题包。');
        }
        try {
            if (!copy($zip->filename, $temp)) {
                throw new DomainException('无法复制题包。');
            }
            $local = $this->dj->openZipFile($temp);
            if (!$local->addFromString('domjudge-problem.ini', $ini . "\nshort-name = \"$label\"\n") || !$local->close()) {
                throw new DomainException('无法写入赛内题号，请在题包中指定 short-name。');
            }
            $local = $this->dj->openZipFile($temp);
            return parent::importZippedProblem($local, $name, null, $contest, $messages);
        } finally {
            if (isset($local) && $local->filename !== '') {
                $local->close();
            }
            unlink($temp);
        }
    }

    private function feedback(array &$messages, int $added, int $pid): void
    {
        [$samples, $tests] = $this->em->getConnection()->fetchNumeric(
            'SELECT COUNT(IF(sample, 1, NULL)), COUNT(IF(sample, NULL, 1)) FROM testcase WHERE probid = ? AND deleted = 0',
            [$pid]
        );
        $messages['info'] = array_filter($messages['info'], static fn(string $item) =>
            !preg_match('~^(Saved problem |Added/updated (?:problem statement|\d+ (?:sample|secret) testcase)|Added \d+ jury solution)~', $item));
        array_unshift($messages['info'], "题目 #$pid 已保存。样例 $samples 组，正式点 $tests 个，验题入队 $added 份。");
        foreach ($messages['warning'] as &$warning) {
            $warning = match (true) {
                str_starts_with($warning, 'No jury solutions added: problem is not linked') => '未关联比赛，仅导入题库。请关联目标比赛后再验题。',
                str_starts_with($warning, 'No jury solutions added: must associate') => '当前账号未关联验题队伍。请在登录账号中关联队伍后重新导入。',
                str_starts_with($warning, 'No jury solutions added: problem not submittable') => '本场未开放该题提交，请核对比赛设置。',
                str_starts_with($warning, 'Could not add jury solution(s) due to unknown language') => '部分验题程序的语言无法识别，请检查扩展名和本场允许的语言。',
                str_starts_with($warning, 'Could not add jury solution(s) because they are too large') => '部分验题程序超过源码大小限制。',
                default => $warning,
            };
        }
        if (!$added && !$messages['warning'] && !$messages['danger']) {
            $messages['warning'][] = '未找到可导入的验题程序。请检查 submissions/accepted 和 submissions/wrong_answer。';
        }
    }
}
