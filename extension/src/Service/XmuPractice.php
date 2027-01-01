<?php declare(strict_types=1);

namespace App\Service;

use App\Controller\Team\SubmissionController;
use App\Entity\{Clarification, Contest, ContestProblem, JudgeTask, Language, ScoreboardType, Submission, SubmissionSource, Team, User};
use App\Utils\Scoreboard\{Scoreboard, TeamScore};
use App\Utils\Utils;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\{EntityManagerInterface, Query};
use DomainException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\{BadRequestHttpException, NotFoundHttpException};

final class XmuPractice
{
    // 选手提交框的顺序和名称。保留数据库中的真实语言 ID 和原有历史编译环境。
    public const SUBMIT_LANGUAGES = [
        'cpp23' => 'C++23', 'c' => 'C', 'java' => 'Java', 'py3' => 'Python 3', 'kt' => 'Kotlin',
    ];

    // 题目指定的语言优先，其次是比赛设置。选手提交还需取与 SUBMIT_LANGUAGES 的交集。
    public const LANGUAGE_ALLOWED = 'l.allow_submit = 1 AND l.allow_judge = 1 AND
        CASE WHEN EXISTS (SELECT 1 FROM problemlanguage pl WHERE pl.probid = cp.probid)
             THEN EXISTS (SELECT 1 FROM problemlanguage pl WHERE pl.probid = cp.probid AND pl.langid = l.langid)
             ELSE NOT EXISTS (SELECT 1 FROM contestlanguage cl WHERE cl.cid = cp.cid)
               OR EXISTS (SELECT 1 FROM contestlanguage cl WHERE cl.cid = cp.cid AND cl.langid = l.langid)
         END';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DOMJudgeService $dj,
        private readonly SubmissionService $submissions,
        private readonly ConfigurationService $config
    ) {}

    /** 站点当前是否存在正在进行的比赛（启用且已开赛、尚未结束）。 */
    public function hasLiveContest(?float $now = null): bool
    {
        $now ??= Utils::now();
        return (bool)$this->em->getConnection()->fetchOne(
            'SELECT 1 FROM contest
              WHERE enabled = 1 AND starttime_enabled = 1
                AND activatetime <= ? AND starttime <= ? AND endtime > ?
                AND (deactivatetime IS NULL OR deactivatetime > ?)
              LIMIT 1',
            [$now, $now, $now, $now]
        );
    }

    /** 已通过提交可见性检查后，本队的下载设置同样约束源码预览和复制。 */
    public function hideOwnSource(?int $viewerTeamId, ?int $submitTeamId, bool $staff): bool
    {
        return !$staff && $viewerTeamId !== null && $viewerTeamId === $submitTeamId
            && !$this->config->get('allow_team_submission_download');
    }

    /** @return array{teamid: int, cid: int}|null */
    public function submissionMeta(int $submitId): ?array
    {
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT teamid, cid FROM submission WHERE submitid = ? AND valid = 1',
            [$submitId]
        );
        return $row === false ? null : ['teamid' => (int)$row['teamid'], 'cid' => (int)$row['cid']];
    }

    /** 仅查询当前队伍的提交类型，供短链接选择原有的详情页。 */
    public function teamSubmissionContext(int $submitId, int $teamId): ?array
    {
        return $this->em->getConnection()->fetchAssociative(
            'SELECT s.cid, v.vpid, u.submitid AS upsolve
               FROM submission s
               LEFT JOIN xmu_virtual_submission v ON v.submitid = s.submitid AND v.cid = s.cid
               LEFT JOIN xmu_upsolve u ON u.submitid = s.submitid
              WHERE s.submitid = ? AND s.teamid = ? AND s.valid = 1',
            [$submitId, $teamId]
        ) ?: null;
    }

    /** @return array{teamid: int, cid: int}|null */
    public function submissionMetaByApiId(string $id): ?array
    {
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT teamid, cid FROM submission WHERE (externalid = ? OR CAST(submitid AS CHAR) = ?) AND valid = 1 LIMIT 1',
            [$id, $id]
        );
        return $row === false ? null : ['teamid' => (int)$row['teamid'], 'cid' => (int)$row['cid']];
    }

    /** 只为本页可见的提交者查找主页，保留原 teamid 供归属和权限判断。 */
    public function submitterProfiles(array $teamIds): array
    {
        $ids = array_values(array_unique(array_filter($teamIds)));
        if (!$ids) {
            return [];
        }
        return $this->em->getConnection()->fetchFirstColumn(
            'SELECT t.teamid FROM team t
               JOIN team_category c ON c.categoryid = t.categoryid AND c.visible = 1
              WHERE t.enabled = 1 AND t.teamid IN (?)
                AND EXISTS (SELECT 1 FROM user u WHERE u.teamid = t.teamid AND u.enabled = 1)',
            [$ids], [ArrayParameterType::INTEGER]
        );
    }

    public function submissionTeamId(int $submitId): ?int
    {
        return $this->submissionMeta($submitId)['teamid'] ?? null;
    }

    public function submissionTeamIdByApiId(string $id): ?int
    {
        return $this->submissionMetaByApiId($id)['teamid'] ?? null;
    }

    // 同一组别可能在不同查询中被重新加载，按站内唯一组别标识匹配。
    public function matchesCategory(Contest $contest, ?Team $team): bool
    {
        $category = $team?->getCategory()?->getExternalid();
        $groups = $contest->getTeamCategories();
        return in_array($category, ['xmu-solo', 'xmu-team'], true)
            && $groups->count() === 1 && $groups->first()->getExternalid() === $category;
    }

    // 已停用的历史赛仍可训练，未公开、已禁用或未解冻的比赛不开放。
    public function available(Contest $contest): bool
    {
        $freeze = $contest->getFreezeData();
        $groups = $contest->getTeamCategories();
        return $contest->getPublic() && $contest->getEnabled() && !$contest->isOpenToAllTeams()
            && $contest->getEndtime() > $contest->getStarttime()
            && $contest->getActivatetime() <= Utils::now() && $contest->getEndtime() <= Utils::now()
            && $freeze->started() && $freeze->stopped() && $freeze->showFinal()
            && $contest->getScoreboardType() === ScoreboardType::PASS_FAIL
            && $groups->count() === 1 && in_array($groups->first()->getExternalid(), ['xmu-team', 'xmu-solo'], true);
    }

    // 只在个人办赛的赛后展示期滚榜。原生榜已经解冻，此处只读同一份榜单的封榜快照。
    public function resolution(Contest $contest, Scoreboard $board): array
    {
        if (!$contest->getFreezeData()->showFinal() || !$contest->getFreezetime()
            || $contest->getDeactivatetime() <= Utils::now()
            || !$this->em->getConnection()->fetchOne(
                'SELECT 1 FROM xmu_contest_author WHERE cid = ? AND published_at IS NOT NULL', [$contest->getCid()]
            )) {
            return [];
        }
        $rows = [];
        $changes = false;
        $problems = array_keys($board->getProblems());
        $matrix = $board->getMatrix();
        foreach ($board->getScores() as $id => $final) {
            $pending = [];
            foreach ($problems as $column => $pid) {
                $cell = $matrix[$id][$pid];
                if ($cell->numSubmissionsInFreeze > $cell->numSubmissionsPending) {
                    $pending[] = $column;
                }
            }
            $changes = $changes || $pending;
            $frozen = new TeamScore($final->team, $final->rankCache, false);
            $rows[$id] = [
                'pending' => $pending, 'solved' => $frozen->numPoints, 'penalty' => $frozen->totalTime,
                'before' => $frozen->getSortKey(false), 'after' => $final->getSortKey(true),
            ];
        }
        return $changes ? $rows : [];
    }

    /** @return array<int, Contest> 以 cid 为键，与仍在展示期的比赛去重。 */
    public function archive(?string $category = null, ?int $onlyPid = null): array
    {
        $query = $this->em->createQueryBuilder()->select('c', 'g')->from(Contest::class, 'c', 'c.cid')
            ->join('c.team_categories', 'g')->where('c.public = true AND c.enabled = true AND c.endtime <= :now')
            ->setParameter('now', Utils::now())->orderBy('c.starttime', 'DESC')->addOrderBy('c.cid', 'DESC');
        if ($onlyPid !== null) {
            $query->join('c.problems', 'cp', 'WITH', 'IDENTITY(cp.problem) = :pid AND cp.allowSubmit = true')
                ->setParameter('pid', $onlyPid);
        }
        $lookup = $query->getQuery();
        if ($onlyPid !== null) {
            // 后台复验进程长时间持有实体管理器，逐题核对时须重新读取赛程、组别和封榜状态。
            $lookup->setHint(Query::HINT_REFRESH, true);
        }
        $contests = $lookup->getResult();
        return array_filter($contests, fn(Contest $contest) => $this->available($contest)
            && ($category === null || $contest->getTeamCategories()->first()->getExternalid() === $category));
    }

    public function allContestsFinished(int $pid): bool
    {
        // 同一题可能在多场比赛复用，所有启用的场次都结束并解冻后再开放数据。
        $contests = $this->em->createQueryBuilder()->select('c')->from(Contest::class, 'c')
            ->join('c.problems', 'cp')->where('c.enabled = true AND IDENTITY(cp.problem) = :pid')
            ->setParameter('pid', $pid)->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        foreach ($contests as $contest) {
            $phase = $contest->getFreezeData();
            if (!$phase->stopped() || !$phase->showFinal()) {
                return false;
            }
        }
        return true;
    }

    public function contest(int $cid): Contest
    {
        $contest = $this->em->find(Contest::class, $cid);
        if (!$contest || !$this->available($contest)) {
            throw new NotFoundHttpException('该场比赛尚未开放赛后训练。');
        }
        return $contest;
    }

    public function withLockedContest(Contest $contest, callable $operation): mixed
    {
        $db = $this->em->getConnection();
        return $db->transactional(static function () use ($db, $contest, $operation) {
            // 预约与补题都要在持锁后核对实际赛长和解冻状态，避免按过期赛程开始计时或提交。
            $times = $db->fetchAssociative(
                'SELECT starttime, endtime FROM contest WHERE cid = ? AND enabled AND public AND starttime_enabled
                   AND endtime <= UNIX_TIMESTAMP(NOW(6))
                   AND (freezetime IS NULL OR unfreezetime <= UNIX_TIMESTAMP(NOW(6))) FOR UPDATE',
                [$contest->getCid()]
            );
            if (!$times || (float)$times['starttime'] !== $contest->getStarttime()
                || (float)$times['endtime'] !== $contest->getEndtime()) {
                throw new DomainException('比赛时间已调整，请刷新后重试。');
            }
            return $operation();
        });
    }

    /**
     * @param array<int, Contest> $archive 已通过可见性检查的比赛
     * @return array<int, array<int, string>> cid => [probid => 题号]
     */
    public function archiveProblems(array $archive, ?int $onlyPid = null): array
    {
        if (!$archive) {
            return [];
        }
        $sql = 'SELECT cid, probid, shortname FROM contestproblem WHERE allow_submit = 1 AND cid IN (?)';
        $params = [array_keys($archive)];
        if ($onlyPid !== null) {
            $sql .= ' AND probid = ?';
            $params[] = $onlyPid;
        }
        $rows = $this->em->getConnection()->iterateAssociative($sql, $params, [ArrayParameterType::INTEGER]);
        $problems = [];
        foreach ($rows as $row) {
            $problems[(int)$row['cid']][(int)$row['probid']] = (string)$row['shortname'];
        }
        return $problems;
    }

    /**
     * 按原场统计本人进度。同题跨场互不影响，改期后也按提交标记区分补题和虚拟参赛。
     * @param array<int, Contest> $archive 当前组别已结束、已解冻的公开比赛
     * @param array<int, array<int, bool>> $history 本人历史赛的尝试和通过记录
     */
    public function progress(array $archive, int $teamId, array $history): array
    {
        if (!$archive) {
            return [];
        }
        $verified = $this->config->get('verification_required') ? ' AND j.verified = 1' : '';
        $ids = array_keys($archive);
        $rows = $this->em->getConnection()->iterateAssociative(
            "SELECT cp.cid, cp.probid, cp.shortname, p.name,
                    r.official, r.virtual_ac, r.practice, r.pending, r.attempts
               FROM contestproblem cp JOIN problem p ON p.probid = cp.probid
               LEFT JOIN (
                   SELECT s.cid, s.probid, COUNT(*) AS attempts,
                          MAX(j.result = 'correct' AND u.submitid IS NULL AND vs.submitid IS NULL) AS official,
                          MAX(j.result = 'correct' AND vs.submitid IS NOT NULL) AS virtual_ac,
                          MAX(j.result = 'correct' AND u.submitid IS NOT NULL AND vs.submitid IS NULL) AS practice,
                          MAX(j.result IS NULL OR j.result = '') AS pending
                     FROM submission s JOIN contest c ON c.cid = s.cid
                     LEFT JOIN judging j ON j.submitid = s.submitid AND j.valid = 1 $verified
                     LEFT JOIN xmu_upsolve u ON u.submitid = s.submitid
                     LEFT JOIN xmu_virtual_submission vs ON vs.submitid = s.submitid
                    WHERE s.valid = 1 AND s.teamid = ? AND s.cid IN (?)
                      AND (u.submitid IS NOT NULL OR (s.submittime >= c.starttime AND s.submittime < c.endtime))
                    GROUP BY s.cid, s.probid
               ) r ON r.cid = cp.cid AND r.probid = cp.probid
              WHERE cp.allow_submit = 1 AND cp.cid IN (?)",
            [$teamId, $ids, $ids], [1 => ArrayParameterType::INTEGER, 2 => ArrayParameterType::INTEGER]
        );
        $byContest = [];
        foreach ($rows as $row) {
            $cid = (int)$row['cid'];
            $pid = (int)$row['probid'];
            $past = $history[$cid][$pid] ?? null;
            $byContest[$cid][$pid] = [
                'label' => $row['shortname'], 'name' => $row['name'],
                'status' => match (true) {
                    $past === true || $row['official'] => 'official',
                    (bool)$row['virtual_ac'] => 'virtual',
                    (bool)$row['practice'] => 'practice',
                    (bool)$row['pending'] => 'pending',
                    $past !== null || $row['attempts'] => 'tried',
                    default => 'untried',
                },
            ];
        }
        $result = [];
        foreach ($archive as $cid => $contest) {
            $problems = $byContest[$cid] ?? [];
            if (!$problems) {
                continue;
            }
            uasort($problems, static fn(array $a, array $b) => strnatcmp($a['label'], $b['label']));
            $solved = count(array_filter($problems,
                static fn(array $p) => in_array($p['status'], ['official', 'virtual', 'practice'], true)));
            $result[$cid] = compact('contest', 'problems', 'solved');
        }
        return $result;
    }

    /**
     * 批量核对可提交的题目。归档可读和提交开放分别判断，开赛事务也重新查询当前设置。
     * @param list<int> $cids 已检查可见性的比赛
     * @return array<int, array<int, true>> cid => [probid => true]
     */
    public function submittableProblems(array $cids, ?int $onlyPid = null): array
    {
        if (!$cids) {
            return [];
        }
        $sql = 'SELECT cp.cid, cp.probid FROM contestproblem cp JOIN contest c ON c.cid = cp.cid
                 WHERE cp.cid IN (?) AND c.allow_submit = 1 AND cp.allow_submit = 1 AND cp.allow_judge = 1
                   AND EXISTS (SELECT 1 FROM language l WHERE l.langid IN (?) AND ' . self::LANGUAGE_ALLOWED . ')';
        $params = [$cids, array_keys(self::SUBMIT_LANGUAGES)];
        $types = [ArrayParameterType::INTEGER, ArrayParameterType::STRING];
        if ($onlyPid !== null) {
            $sql .= ' AND cp.probid = ?';
            $params[] = $onlyPid;
        }
        $problems = [];
        foreach ($this->em->getConnection()->iterateAssociative($sql, $params, $types) as $row) {
            $problems[(int)$row['cid']][(int)$row['probid']] = true;
        }
        return $problems;
    }

    public function problems(Contest $contest): array
    {
        $problems = [];
        foreach ($contest->getProblems() as $cp) {
            if ($cp->getAllowSubmit()) {
                $problems[$cp->getProbid()] = $cp;
            }
        }
        uasort($problems, static fn(ContestProblem $a, ContestProblem $b) => strnatcmp($a->getShortname(), $b->getShortname()));
        return $problems;
    }

    public static function legacyClient(?Request $request): bool
    {
        return str_starts_with((string)$request?->headers->get('User-Agent'), 'XMUOJ-Submit/1.');
    }

    // 旧版命令行工具的正式赛与 VP 只接受数字选项。按本场字母映射 A=1、B=2，不使用题目主键。
    public static function submitLabel(string $label, ?Request $request): string
    {
        if (preg_match('/^[A-Z]$/D', $label) && self::legacyClient($request)) {
            return (string)(ord($label) - ord('A') + 1);
        }
        return $label;
    }

    /** @param array<int, ContestProblem> $problems 当前场次允许访问的题目 */
    public static function byLabel(array $problems, string $label, ?Request $client = null): ContestProblem
    {
        foreach ($problems as $cp) {
            if (self::submitLabel($cp->getShortname(), $client) === $label) {
                return $cp;
            }
        }
        throw new NotFoundHttpException('本场比赛没有这道题。');
    }

    // 赛时的 getTwigDataForProblemsAction 固定读取当前比赛，归档页须使用指定场次。
    public function problemData(Contest $contest): array
    {
        $showLimits = (bool)$this->config->get('show_limits_on_team_page');
        $timeFactorDiffers = false;
        if ($showLimits) {
            foreach ($this->dj->getAllowedLanguagesForContest($contest) as $language) {
                if ($language->getTimeFactor() !== 1.0) {
                    $timeFactorDiffers = true;
                    break;
                }
            }
        }
        return [
            'samples' => $this->samples($contest),
            'showLimits' => $showLimits,
            'defaultMemoryLimit' => (int)$this->config->get('memory_limit'),
            'timeFactorDiffers' => $timeFactorDiffers,
        ];
    }

    public function samples(Contest $contest): array
    {
        // 原生下载器按题目读取所有标为 sample 的数据。若仍关联已删除的样例，整包不提供下载。
        $rows = $this->em->createQueryBuilder()->from(ContestProblem::class, 'cp')
            ->join('cp.problem', 'p')->join('p.testcases', 'tc')
            ->select('p.probid', 'COUNT(tc.testcaseid) AS total')
            ->where('cp.contest = :contest AND cp.allowSubmit = 1 AND tc.sample = 1')
            ->setParameter('contest', $contest)->groupBy('p.probid')->having('MAX(tc.deleted) = 0')
            ->getQuery()->getArrayResult();
        return array_column($rows, 'total', 'probid');
    }

    /**
     * @param iterable<Language> $languages
     * @return array<string, Language>
     */
    public static function contestLanguages(iterable $languages): array
    {
        $available = [];
        foreach ($languages as $language) {
            if ($language->getAllowSubmit() && $language->getAllowJudge()) {
                $available[$language->getLangid()] = $language;
            }
        }
        $result = [];
        foreach (array_keys(self::SUBMIT_LANGUAGES) as $id) {
            if (isset($available[$id])) {
                $result[$id] = $available[$id];
            }
        }
        return $result;
    }

    // submit 1.x 自动识别 .cpp 时发送 cpp，并用相同的字符串在 Home 确认本次提交。
    public static function receiptLanguage(string $id, ?Request $request): string
    {
        return $id === 'cpp23' && self::legacyClient($request) && $request->hasSession()
            && $request->getSession()->get('xmu_submit_cpp_alias') ? 'cpp' : $id;
    }

    public function languages(ContestProblem $problem): array
    {
        return self::contestLanguages($problem->getProblem()->getLanguages()->toArray()
            ?: $this->dj->getAllowedLanguagesForContest($problem->getContest()));
    }

    /** @param ContestProblem[] $problems */
    public function submissionLanguages(array $problems): array
    {
        $languages = [];
        foreach ($problems as $cp) {
            if ($cp->getAllowJudge()) {
                $languages += $this->languages($cp);
            }
        }
        return self::contestLanguages($languages);
    }

    public function sourceLimit(): int
    {
        return (int)$this->config->get('sourcesize_limit');
    }

    public function upsolve(ContestProblem $problem, User $user, string $langId, ?UploadedFile $file,
                            string $code, string $entry, ?Team $overrideTeam = null): int
    {
        $language = $this->languages($problem)[$langId] ?? null;
        if (!$language || !$problem->getAllowJudge() || !$problem->getContest()->getAllowSubmit()) {
            throw new DomainException('当前题目或语言未开放提交。');
        }
        if (($file !== null) === (trim($code) !== '')) {
            throw new DomainException('请上传一个源文件或粘贴代码，二选一。');
        }
        if ($language->getRequireEntryPoint() && $entry === '') {
            throw new DomainException('该语言需要填写程序入口。');
        }
        $tmp = null;
        try {
            if (!$file) {
                $tmp = tempnam($this->dj->getDomjudgeTmpDir(), 'xmu-');
                if (!$tmp || file_put_contents($tmp, $code) !== strlen($code)) {
                    throw new DomainException('暂时无法保存代码，请稍后重试。');
                }
                $base = $langId === 'java' && preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $entry) ? $entry : 'Main';
                $file = new UploadedFile($tmp, $base . '.' . ($language->getExtensions()[0] ?? $langId), test: true);
            }
            if (!$file->isValid() || !$file->getSize()) {
                throw new DomainException('上传失败，请检查文件是否为空或超出大小限制。');
            }
            return $this->queueUpsolve($problem, $user, $language, [$file], $entry, $overrideTeam)->getSubmitid();
        } catch (BadRequestHttpException $error) {
            throw new DomainException($error->getMessage(), previous: $error);
        } finally {
            if ($tmp && is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    /** @param list<UploadedFile> $files */
    public function queueUpsolve(ContestProblem $problem, User $user, Language $language, array $files,
                                 string $entry, ?Team $overrideTeam = null): Submission
    {
        $db = $this->em->getConnection();
        if (!$db->isTransactionActive()) {
            throw new \LogicException('补题必须在比赛事务中提交。');
        }
        $team = $overrideTeam ?? $user->getTeam();
        if (!$team) {
            throw new DomainException('当前账号未关联参赛队伍，无法提交。');
        }
        $submission = $this->submissions->submitSolution($team, $user->getUserid(), $problem,
            $problem->getContest(), $language, $files, SubmissionSource::TEAM_PAGE, entryPoint: $entry ?: null, message: $message);
        if (!$submission) {
            throw new DomainException($message ?: '提交失败，请检查语言和文件。');
        }
        $sid = $submission->getSubmitid();
        if (!$db->fetchOne('SELECT 1 FROM judgetask WHERE submitid = ? AND valid = 1', [$sid])) {
            throw new DomainException('题目尚未启用自动评测，请联系管理员。');
        }
        $db->insert('xmu_upsolve', ['submitid' => $sid]);
        $db->executeStatement('UPDATE judgetask SET priority = ? WHERE submitid = ?', [JudgeTask::PRIORITY_LOW, $sid]);
        $db->executeStatement('UPDATE queuetask q JOIN judging j USING(judgingid) SET q.priority = ? WHERE j.submitid = ?',
            [JudgeTask::PRIORITY_LOW, $sid]);
        return $submission;
    }

    /** @param ContestProblem[] $problems 同一场比赛的公开题目 */
    public function acceptedByProblem(array $problems, int $teamId): array
    {
        $eligible = array_filter($problems, static fn(ContestProblem $cp) => $cp->getAllowSubmit() && $cp->getAllowJudge()
            && !$cp->getProblem()->isInteractiveProblem() && !$cp->getProblem()->isMultipassProblem());
        if (!$eligible || !$this->config->get('show_teams_submissions')) {
            return [];
        }
        $ids = array_map(static fn(ContestProblem $cp) => $cp->getProbid(), $eligible);
        $verified = $this->config->get('verification_required') ? ' AND j.verified = 1' : '';
        $rows = $this->em->getConnection()->iterateAssociative(
            "SELECT s.probid, s.submitid, s.teamid, s.submittime, COALESCE(t.display_name, t.name) AS name, l.name AS language
               FROM submission s JOIN contest c ON c.cid = s.cid JOIN team t ON t.teamid = s.teamid
               JOIN contestteamcategory cc ON cc.cid = c.cid AND cc.categoryid = t.categoryid
               JOIN team_category g ON g.categoryid = t.categoryid
               JOIN language l ON l.langid = s.langid JOIN judging j ON j.submitid = s.submitid
               LEFT JOIN xmu_upsolve u ON u.submitid = s.submitid
              WHERE s.cid = ? AND s.probid IN (?) AND s.teamid <> ? AND t.enabled = 1 AND g.visible = 1
                AND s.valid = 1 AND s.import_error IS NULL AND l.allow_judge = 1 AND j.valid = 1 AND j.errorid IS NULL
                AND j.result = 'correct' AND j.endtime IS NOT NULL $verified
                AND s.submittime >= c.starttime AND s.submittime < c.endtime AND u.submitid IS NULL
                AND EXISTS (SELECT 1 FROM submission_file f WHERE f.submitid = s.submitid)
              ORDER BY s.submittime, s.submitid", [reset($eligible)->getCid(), array_values($ids), $teamId],
            [1 => ArrayParameterType::INTEGER]
        );
        $accepted = [];
        foreach ($rows as $row) {
            $accepted[$row['probid']][$row['submitid']] = $row;
        }
        return $accepted;
    }

    /** @return array<int, Clarification> 仅回放该时刻前评委发给所有队伍的公告。 */
    public function publicClarifications(Contest $contest, float $elapsed): array
    {
        return $this->em->createQueryBuilder()
            ->select('c', 'p')->from(Clarification::class, 'c', 'c.clarid')->leftJoin('c.problem', 'p')
            ->where('c.contest = :contest AND c.sender IS NULL AND c.recipient IS NULL')
            ->andWhere('c.submittime <= :cutoff AND (c.problem IS NULL OR p.probid IN (:ids))')
            ->setParameter('contest', $contest)->setParameter('ids', array_keys($this->problems($contest)))
            ->setParameter('cutoff', min($contest->getEndtime(), $contest->getStarttime() + $elapsed))
            ->orderBy('c.submittime', 'DESC')->addOrderBy('c.clarid', 'DESC')
            ->getQuery()->getResult();
    }

    // 赛后 Home 合并本人正式提交和补题。虚拟赛仅取本次参赛的提交，沿用判定与下载权限。
    public function submissionData(
        Contest $contest, int $teamId, ?int $submitId = null, bool $sourceOnly = false, ?int $vpid = null,
        bool $markSeen = true, bool $includeUpsolves = false
    ): array {
        $db = $this->em->getConnection();
        $query = $this->em->createQueryBuilder()
            ->select('s', 'j', 'cp', 'p', 'l')->from(Submission::class, 's')
            ->join('s.contest_problem', 'cp')->join('cp.problem', 'p')->join('s.language', 'l')
            ->leftJoin('s.judgings', 'j', 'WITH', 'j.valid = 1')
            ->where('s.contest = :contest AND s.team = :team AND s.valid = 1')
            ->setParameter('contest', $contest)->setParameter('team', $teamId)
            ->orderBy('s.submittime', 'DESC')->addOrderBy('s.submitid', 'DESC');
        $relativeTimes = [];
        if ($vpid !== null) {
            $relativeTimes = $db->fetchAllKeyValue(
                'SELECT submitid, rel_time FROM xmu_virtual_submission WHERE vpid = ? AND cid = ? AND teamid = ?',
                [$vpid, $contest->getCid(), $teamId]
            );
            $query->andWhere('s.submitid IN (:ids)')->setParameter('ids', array_keys($relativeTimes));
        } else {
            // Home 只合并本队明确标记的补题。虚拟参赛使用独立记录，普通迟交不计入。
            $attempts = $db->fetchAllKeyValue(
                'SELECT u.submitid, vs.vpid FROM xmu_upsolve u JOIN submission s USING (submitid)
                  LEFT JOIN xmu_virtual_submission vs ON vs.submitid = u.submitid
                  WHERE s.cid = ? AND s.teamid = ?', [$contest->getCid(), $teamId]
            );
            $official = 's.submittime >= :start AND s.submittime < :end';
            $query->setParameter('start', $contest->getStarttime())->setParameter('end', $contest->getEndtime());
            if ($attempts) {
                $official .= ' AND s.submitid NOT IN (:attempts)';
                $query->setParameter('attempts', array_keys($attempts));
            }
            $upsolves = $includeUpsolves ? array_keys($attempts, null, true) : [];
            if ($upsolves) {
                $query->andWhere("($official) OR s.submitid IN (:upsolves)")->setParameter('upsolves', $upsolves);
            } else {
                $query->andWhere($official);
            }
        }
        if ($submitId !== null) {
            $query->andWhere('s.submitid = :sid')->setParameter('sid', $submitId);
        }
        $rows = $query->getQuery()->getResult();
        $verify = (bool)$this->config->get('verification_required');
        $data = [
            'current_team_contest' => $contest, 'contest' => $contest,
            'verificationRequired' => $verify, 'showTooLateResult' => true,
            'allowDownload' => (bool)$this->config->get('allow_team_submission_download'),
        ];
        if ($submitId === null) {
            return $data + ['submissions' => $rows, 'relativeTimes' => $relativeTimes];
        }
        if ($sourceOnly) {
            if (!$data['allowDownload'] || !$rows) {
                throw new NotFoundHttpException();
            }
            return $data + ['xmuSourceOnly' => $rows[0]];
        }

        $judging = ($rows[0] ?? null)?->getValidJudging();
        if (!$judging?->getResult() || ($verify && !$judging->getVerified())) {
            if (($vpid !== null || $includeUpsolves) && $rows) {
                // 命令行客户端也会在评测和审核期间轮询本人详情。
                return $data + ['judging' => null, 'showCompile' => false, 'showSampleOutput' => false];
            }
            throw new NotFoundHttpException();
        }
        if ($markSeen && !$judging->getSeen()) {
            $judging->setSeen(true);
            $this->em->flush();
        }
        $compile = (int)$this->config->get('show_compile');
        $show = $compile === SubmissionController::ALWAYS_SHOW_COMPILE_OUTPUT
            || ($compile === SubmissionController::ONLY_SHOW_COMPILE_OUTPUT_ON_ERROR && $judging->getResult() === 'compiler-error');
        return $data + [
            'judging' => $judging, 'showCompile' => $show, 'showSampleOutput' => false,
            'size' => $show ? 'xl' : 'lg',
        ];
    }
}
