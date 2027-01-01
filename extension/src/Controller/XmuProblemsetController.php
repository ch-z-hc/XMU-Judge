<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\{Contest, Problem, ProblemAttachment, Team, User};
use App\EventListener\XmuSubmissionAccessListener;
use App\Form\Type\ProblemUploadType;
use App\Service\{ConfigurationService, DOMJudgeService, XmuBuildFiles, XmuBuildJobs, XmuContestDraft, XmuContestRegistration, XmuHistory, XmuPractice, XmuProblemAccess, XmuProblemArchive, XmuProblemEditor, XmuStatementHtml, XmuStatementLint};
use App\Service\{XmuAssistConfig, XmuAssistJobs, XmuPrivateSubmissions, XmuTrialException, XmuVirtualService};
use App\Utils\Utils;
use Doctrine\DBAL\{ArrayParameterType, Connection};
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\{InputBag, Request, Response, StreamedResponse};
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use ZipArchive;

final class XmuProblemsetController extends AbstractController
{
    public const PROBLEMSET_PAGE_SIZE = 15;
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Connection $db,
        private readonly XmuPractice $practice,
        private readonly XmuProblemAccess $access,
        private readonly XmuHistory $history,
        private readonly XmuContestRegistration $registration,
        private readonly DOMJudgeService $dj,
        private readonly ConfigurationService $config,
        private readonly XmuProblemEditor $editor,
        private readonly XmuContestDraft $drafts,
    ) {}

    private function isAdmin(): bool
    {
        return $this->isGranted('ROLE_ADMIN') || $this->isGranted('ROLE_JURY');
    }

    // 审核前仍显示这条提交，但筛选、统计、详情和轮询都只能看到待判状态。
    private function judgingJoin(): string
    {
        $verified = !$this->isAdmin() && $this->config->get('verification_required');
        return 'LEFT JOIN judging j ON j.submitid = s.submitid AND j.valid = 1'
            . ($verified ? ' AND j.verified = 1' : '');
    }

    /**
     * 题库统计、评测列表和详情共用本站提交的可见范围，避免复用题目时混入其他场次的成绩。
     * @return array{string, array, bool, list<int>} SQL 条件、参数、是否受赛时限制、已报名的进行中比赛
     */
    private function submissionScope(?int $teamId): array
    {
        $where = 's.valid = 1';
        if ($this->isAdmin()) {
            return [$where, [], false, []];
        }
        $now = Utils::now();
        if ($this->practice->hasLiveContest($now)) {
            $cids = $teamId === null ? [] : $this->registration->registeredLiveContestIds($teamId, $now);
            $where .= ' AND s.teamid = ?';
            if ($cids) {
                $where .= ' AND s.cid IN (' . implode(',', $cids) . ')';
            }
            return [$where, [$teamId], true, $cids];
        }
        $public = 'c.enabled = 1 AND c.public = 1 AND c.endtime <= ? AND (c.freezetime IS NULL OR c.unfreezetime <= ?)';
        return ["$where AND (s.teamid = ? OR ($public))", [$teamId, $now, $now], false, []];
    }

    private function soloUid(Request $request): ?int
    {
        if ($this->isAdmin()) {
            $user = $this->getUser();
            return $user instanceof User ? $user->getUserid() : null;
        }
        $state = $request->attributes->get('xmu');
        if (($state['category'] ?? null) === 'xmu-solo' && !empty($state['userId'])) {
            return (int)$state['userId'];
        }
        return null;
    }

    private function adminSubmitTeam(User $user): ?Team
    {
        return $user->getTeam() ?? $this->em->getRepository(Team::class)->findOneBy(['externalid' => 'domjudge']);
    }

    private function requireSoloUid(Request $request): int
    {
        return $this->soloUid($request) ?? throw $this->createAccessDeniedException('请使用个人账号管理题库题目。');
    }

    private function problemAccess(Request $request, ?int $onlyPid = null, bool $records = false): array
    {
        if (!$records && $onlyPid !== null && $this->access->isDeleted($onlyPid)) {
            throw $this->createNotFoundException();
        }
        $uid = $this->soloUid($request);
        $jury = $this->isGranted('ROLE_JURY');
        $team = $request->attributes->get('xmu') ? $this->dj->getUser()?->getTeam() : null;

        $teamCategory = $team?->getCategory()?->getExternalid();
        $archive = $this->practice->archive(onlyPid: $onlyPid);
        $entries = $this->practice->archiveProblems($archive, $onlyPid);
        $publicMeta = [];
        foreach ($archive as $cid => $contest) {
            $cats = $contest->getTeamCategories();
            $div = $cats->count() === 1 ? $cats->first()->getExternalid() : null;
            foreach ($entries[$cid] ?? [] as $pid => $shortname) {
                $matchesUser = $teamCategory !== null && $div === $teamCategory;
                if (!isset($publicMeta[$pid]) || ($matchesUser && !$publicMeta[$pid]['matched'])) {
                    $publicMeta[$pid] = [
                        'contest' => $contest,
                        'shortname' => $shortname,
                        'division' => $div,
                        'matched' => $matchesUser,
                    ];
                }
            }
        }

        $authored = [];
        if ($uid !== null) {
            $sql = XmuProblemAccess::AUTHORED;
            $params = [$uid, $uid];
            if ($onlyPid !== null) {
                $sql = "SELECT probid FROM ($sql) owned WHERE probid = ?";
                $params[] = $onlyPid;
            }
            foreach ($this->db->fetchFirstColumn($sql, $params) as $p) {
                $authored[(int)$p] = true;
            }
        }

        $pids = array_keys($publicMeta + $authored);
        if ($onlyPid !== null) {
            $pids = $jury || isset($publicMeta[$onlyPid]) || isset($authored[$onlyPid]) ? [$onlyPid] : [];
        } elseif ($jury) {
            foreach ($this->db->fetchFirstColumn('SELECT probid FROM problem ORDER BY probid ASC') as $p) {
                $pids[] = (int)$p;
            }
            $pids = array_values(array_unique($pids));
        }
        return [$pids, $publicMeta, $authored, $archive, $entries];
    }

    /** @param array<int, Contest> $archive 已解冻、包含该题的公开比赛，按开赛时间倒序 */
    private function submissionSource(int $pid, array $archive, ?Team $team): ?Contest
    {
        // 题目展示仍保留原始来源，提交则优先选择最近一场同组且实际可判的比赛。
        if (!$this->isAdmin()) {
            $archive = array_filter($archive, fn(Contest $c) => $this->practice->matchesCategory($c, $team));
        }
        $open = $this->practice->submittableProblems(array_keys($archive), $pid);
        foreach ($archive as $cid => $contest) {
            if (isset($open[$cid][$pid])) {
                return $contest;
            }
        }
        return null;
    }

    /** 当前页和题目详情使用相同的审核、历史赛和个人状态规则。 */
    private function submissionStats(array $pids, array $archive, ?int $teamId): array
    {
        if (!$pids) {
            return [];
        }
        [$scope, $params, $liveRestricted] = $this->submissionScope($teamId);
        $ids = implode(',', array_map('intval', $pids));
        $records = "SELECT s.probid, s.teamid, j.result FROM submission s
                      JOIN contest c ON c.cid = s.cid
                      " . $this->judgingJoin() . "
                     WHERE s.probid IN ($ids) AND $scope";
        $history = $liveRestricted ? null : $this->history->recordsSql($archive);
        if ($history !== null) {
            $records .= " UNION ALL SELECT probid, teamid, result FROM ($history) h WHERE h.probid IN ($ids)";
        }
        $stats = array_fill_keys($pids, ['acCount' => 0, 'subCount' => 0, 'userStatus' => '']);
        foreach ($this->db->fetchAllAssociative(
            "SELECT probid, COUNT(*) AS sub_cnt, SUM(result = 'correct') AS ac_cnt,
                    MAX(teamid = ?) AS mine, MAX(teamid = ? AND result = 'correct') AS solved,
                    MAX(teamid = ? AND (result IS NULL OR result = '')) AS pending
               FROM ($records) r GROUP BY probid",
            [$teamId, $teamId, $teamId, ...$params]
        ) as $s) {
            $stats[(int)$s['probid']] = [
                'acCount' => (int)$s['ac_cnt'],
                'subCount' => (int)$s['sub_cnt'],
                'userStatus' => !$s['mine'] ? '' : ($s['solved'] ? 'ac' : ($s['pending'] ? 'pending' : 'tried')),
            ];
        }
        return $stats;
    }

    /**
     * 计算所有公开题库题（来自已结束并解冻的公开比赛）与当前作者的私有题。
     *
     * @return array<int, array{
     *     probid: int,
     *     name: string,
     *     timelimit: float,
     *     statementType: ?string,
     *     public: bool,
     *     mine: bool,
     *     sourceContest: ?Contest,
     *     submitContest: ?Contest,
     *     sourceShortname: ?string,
     *     sourceDivision: ?string,
     *     sampleCount: int,
     *     testCount: int,
     *     acCount: int,
     *     subCount: int,
     *     userStatus: string
     * }>
     */
    private function visibleProblems(Request $request, ?int $onlyPid = null): array
    {
        [$pids, $publicMeta, $authored, $archive] = $this->problemAccess($request, $onlyPid);
        $team = $request->attributes->get('xmu') ? $this->dj->getUser()?->getTeam() : null;
        $teamId = $team?->getTeamid();
        if (!$pids) {
            return [];
        }
        sort($pids);

        $ph = implode(',', array_fill(0, count($pids), '?'));
        $rows = $this->db->fetchAllAssociative(
            "SELECT p.probid, p.name, p.timelimit, p.problemstatement_type,
                    (SELECT COUNT(*) FROM testcase t WHERE t.probid = p.probid AND t.deleted = 0) AS test_cnt,
                    (SELECT COUNT(*) FROM testcase t WHERE t.probid = p.probid AND t.deleted = 0 AND t.sample = 1) AS sample_cnt
               FROM problem p
              WHERE p.probid IN ($ph)
              ORDER BY p.probid ASC",
            $pids
        );

        $stats = $this->submissionStats($pids, $archive, $teamId);
        $result = [];
        foreach ($rows as $r) {
            $pid = (int)$r['probid'];
            $pub = $publicMeta[$pid] ?? null;
            $result[$pid] = [
                'probid' => $pid,
                'name' => (string)$r['name'],
                'timelimit' => (float)$r['timelimit'],
                'statementType' => $r['problemstatement_type'] ?: null,
                'public' => $pub !== null,
                'mine' => isset($authored[$pid]),
                'sourceContest' => $pub['contest'] ?? null,
                'submitContest' => $onlyPid !== null && $pub ? $this->submissionSource($pid, $archive, $team) : null,
                'sourceShortname' => $pub['shortname'] ?? null,
                'sourceDivision' => $pub['division'] ?? null,
                'sampleCount' => (int)$r['sample_cnt'],
                'testCount' => (int)$r['test_cnt'],
            ] + $stats[$pid];
        }
        return $result;
    }

    /** @return array{Problem, bool, bool, bool, ?string, bool} [problem, canEdit, canDelete, canApplyTrial, lockReason, removeOnly] */
    private function checkOwnedEditable(Request $request, int $pid, bool $requireEditable = false): array
    {
        // 替换数据前先拿行锁，再读取权限和原测试点，避免并发上传复用旧的事务快照。
        if ($requireEditable && $this->db->isTransactionActive()) {
            $this->db->fetchOne('SELECT probid FROM problem WHERE probid = ? FOR UPDATE', [$pid]);
        }
        $uid = $this->soloUid($request);
        $problem = $this->em->find(Problem::class, $pid);
        if (!$problem) {
            throw $this->createNotFoundException();
        }
        $allowRemoval = $this->isGranted('ROLE_ADMIN') && $this->isGranted('IS_AUTHENTICATED_FULLY')
            && !$this->isGranted('IS_IMPERSONATOR');
        [$canEdit, $canDelete, $canApply, $lockReason, $removeOnly] =
            $this->access->permissions($pid, $uid, $this->isAdmin(), $allowRemoval);
        if (!$canEdit && $this->access->isDeleted($pid)) {
            throw $this->createNotFoundException();
        }
        if ($requireEditable && !$canEdit) {
            throw new ConflictHttpException('该题目已绑定到已发布比赛或无编辑权限。');
        }
        return [$problem, $canEdit, $canDelete, $canApply, $lockReason, $removeOnly];
    }

    /** @return list<int|null> 页码列表，null 表示省略号 */
    public static function paginationItems(int $page, int $pageCount): array
    {
        if ($pageCount <= 1) {
            return [];
        }
        $page = max(1, min($pageCount, $page));
        if ($pageCount <= 7) {
            return range(1, $pageCount);
        }
        if ($page <= 4) {
            return [1, 2, 3, 4, 5, null, $pageCount];
        }
        if ($page >= $pageCount - 3) {
            return [1, null, $pageCount - 4, $pageCount - 3, $pageCount - 2, $pageCount - 1, $pageCount];
        }
        return [1, null, $page - 1, $page, $page + 1, null, $pageCount];
    }

    #[Route('/public/p', name: 'xmu_problemset', methods: ['GET'])]
    public function index(Request $request, XmuVirtualService $virtual): Response
    {
        $identity = $request->attributes->get('xmu');
        $manager = $this->isAdmin();
        $team = $identity && !$manager ? $this->dj->getUser()?->getTeam() : null;
        $archive = $this->practice->archive();
        // 列表只取各场公开题数。打开比赛后再按该场的题号读取题目。
        $counts = $archive ? $this->db->fetchAllKeyValue(
            'SELECT cid, COUNT(*) FROM contestproblem WHERE allow_submit = 1 AND cid IN (?) GROUP BY cid',
            [array_keys($archive)], [ArrayParameterType::INTEGER]
        ) : [];
        $contests = array_intersect_key($archive, $counts);
        $frozen = [];
        if ($team) {
            // 赛后仍在封榜展示期时，仅为已报名的同组队伍保留原榜入口。
            $teamId = $team->getTeamid();
            $pending = array_filter($this->dj->getCurrentContests($teamId), fn(Contest $c) =>
                $c->getFreezetime() !== null && $c->getFreezeData()->stopped()
                && !$c->getFreezeData()->showFinal() && $this->practice->matchesCategory($c, $team));
            $frozen = array_intersect_key($pending, $this->registration->registeredContestIds($teamId, array_keys($pending)));
        }
        $response = $this->render('xmu/problemset/archive.html.twig', [
            'teamView' => (bool)$identity,
            'contests' => $frozen + $contests, 'counts' => $counts, 'frozen' => $frozen,
            'actions' => $team ? $virtual->archiveActions($contests, $team) : [],
            'needsProfile' => !empty($identity['needsProfile']),
            'canManage' => $this->soloUid($request) !== null, 'manager' => $manager,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[Route('/public/p/contest/{cid<\d+>}', name: 'xmu_problemset_contest', methods: ['GET'])]
    public function contest(Request $request, int $cid): Response
    {
        $contest = $this->practice->contest($cid);
        $problems = $this->practice->problems($contest);
        if (!$problems) {
            throw $this->createNotFoundException();
        }
        $state = $request->attributes->get('xmu');
        $virtual = $state && $this->registration->isCurrent($state['teamId'], 'vp', $cid, Utils::now());
        return $this->render('xmu/problemset/contest.html.twig', [
            'teamView' => (bool)$state, 'contest' => $contest, 'problems' => $problems, 'virtual' => $virtual,
        ]);
    }

    #[Route('/public/p/manage', name: 'xmu_problemset_library', methods: ['GET'])]
    public function library(Request $request): Response
    {
        $uid = $this->soloUid($request);
        if ($uid === null) {
            return $this->redirectToRoute('xmu_problemset');
        }
        $manager = $this->isAdmin();
        // 选用别人的题目不会改变出题人。评委仍可在全站题目中查找、验题和组题。
        $from = ' FROM problem p
                  LEFT JOIN xmu_problem_author owned ON owned.probid = p.probid AND owned.userid = ?
                  WHERE NOT EXISTS (SELECT 1 FROM xmu_problem_deleted d WHERE d.probid = p.probid)'
                . ($manager ? '' : ' AND owned.probid IS NOT NULL');
        $params = [$uid];
        $counts = $this->db->fetchAssociative(
            'SELECT COUNT(*) AS total, COUNT(owned.probid) AS mine' . $from, $params
        );
        $totalCount = (int)$counts['total'];
        $mineCount = (int)$counts['mine'];

        $queryParams = $request->query->all();
        $rawQuery = $queryParams['q'] ?? '';
        $searchQuery = is_scalar($rawQuery) ? trim((string)$rawQuery) : '';
        $rawMine = $queryParams['mine'] ?? '';
        $mineOnly = $mineCount > 0 && $mineCount < $totalCount
            && is_scalar($rawMine) && in_array(strtolower((string)$rawMine), ['1', 'true', 'yes', 'on'], true);
        $rawPage = $queryParams['page'] ?? 1;
        $requestedPage = is_scalar($rawPage) ? (int)$rawPage : 1;

        if ($mineOnly) {
            $from .= ' AND owned.probid IS NOT NULL';
        }
        $filteredCount = $mineOnly ? $mineCount : $totalCount;
        if ($searchQuery !== '') {
            if (preg_match('/^#\s*0*(\d+)$/D', $searchQuery, $match)) {
                $from .= ' AND p.probid = ?';
                $params[] = $match[1];
            } else {
                // 题号和题名按字面子串匹配，保留 %、_ 和重音符号的差别。
                $from .= " AND LOCATE(BINARY LOWER(?), BINARY CONCAT('#', p.probid, ' ', LOWER(p.name))) > 0";
                $params[] = $searchQuery;
            }
            $filteredCount = (int)$this->db->fetchOne('SELECT COUNT(*)' . $from, $params);
        }

        $pageSize = self::PROBLEMSET_PAGE_SIZE;
        $pageCount = max(1, (int)ceil($filteredCount / $pageSize));
        $page = max(1, min($pageCount, $requestedPage));
        $offset = ($page - 1) * $pageSize;
        $problems = $filteredCount ? $this->db->fetchAllAssociative(
            'SELECT p.probid, p.name, owned.probid IS NOT NULL AS mine'
                . $from . " ORDER BY p.probid LIMIT $pageSize OFFSET $offset",
            $params
        ) : [];
        $pids = array_column($problems, 'probid');
        $archive = $pids ? $this->practice->archive() : [];
        $public = array_flip($this->access->publicProblemIds($pids, $archive));
        $stats = $manager ? $this->submissionStats($pids, $archive, null) : [];
        foreach ($problems as $i => $problem) {
            $problems[$i]['is_public'] = isset($public[$problem['probid']]);
            $problems[$i] += $stats[$problem['probid']] ?? [];
        }

        $template = $request->isXmlHttpRequest() ? 'xmu/problemset/results.html.twig' : 'xmu/problemset/index.html.twig';
        $response = $this->render($template, [
            'problems' => $problems,
            'totalCount' => $totalCount,
            'teamView' => !$manager,
            'canAdd' => true,
            'mineCount' => $mineCount,
            'manager' => $manager,
            'page' => $page,
            'pageCount' => $pageCount,
            'pageSize' => $pageSize,
            'pageItems' => self::paginationItems($page, $pageCount),
            'filteredCount' => $filteredCount,
            'searchQuery' => $searchQuery,
            'mineOnly' => $mineOnly,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[Route('/public/p/{pid<\d+>}', name: 'xmu_problemset_show', methods: ['GET'])]
    public function show(Request $request, int $pid, ?XmuPrivateSubmissions $private = null): Response
    {
        $meta = $this->visibleProblems($request, $pid)[$pid] ?? throw $this->createNotFoundException();
        [$problem, $canEdit, $canDelete, , $lockReason, $removeOnly] = $this->checkOwnedEditable($request, $pid);

        if ($request->query->getBoolean('raw')) {
            if (!$problem->getProblemstatementType()) {
                throw $this->createNotFoundException();
            }
            $response = $problem->getProblemStatementStreamedResponse();
            $response->headers->set('Cache-Control', 'private, no-store');
            return $response;
        }

        $state = $request->attributes->get('xmu');
        $user = $this->getUser();
        $isAdmin = $this->isAdmin();
        $team = $state && $user instanceof User ? $user->getTeam() : null;
        $liveContestLocked = !$isAdmin && $team !== null && $this->registration->hasRegisteredLiveContest($team->getTeamid());
        $submitTeam = $isAdmin && $user instanceof User ? $this->adminSubmitTeam($user) : $team;
        $sourceContest = $meta['submitContest'];
        $canSubmit = false;
        $languages = [];
        $defaultLang = '';
        if (!$liveContestLocked && $sourceContest && $submitTeam && $user instanceof User && $user->getEnabled() && $submitTeam->getEnabled()
            && $sourceContest->getAllowSubmit()
            && ($isAdmin || !empty($state['canSubmit']))) {
            $cp = $this->practice->problems($sourceContest)[$pid] ?? null;
            if ($cp && $cp->getAllowJudge()) {
                $languages = array_values($this->practice->languages($cp));
                $canSubmit = $languages !== [];
            }
        }

        // 旧版 submit 按全站题号读取表单。浏览器从原场补题，两种入口沿用相同的提交权限。
        $practiceUrl = null;
        if ($canSubmit && !$isAdmin && !str_starts_with((string)$request->headers->get('User-Agent'), 'XMUOJ-Submit/')) {
            $practiceUrl = $this->generateUrl($meta['statementType'] ? 'xmu_after_statement' : 'xmu_after_form',
                ['cid' => $sourceContest->getCid(), 'pid' => $pid]);
            $canSubmit = false;
            $languages = [];
        }
        $privateSubmit = !$meta['public'] && $private && $user instanceof User && $user->getEnabled()
            && $this->isGranted('IS_AUTHENTICATED_FULLY') && !$this->isGranted('IS_IMPERSONATOR')
            && $private->allowed($pid, $user->getUserid());
        $privateFingerprint = $privateReason = '';
        if ($privateSubmit) {
            [$privateFingerprint, $languages, $privateReason] = $private->form($pid);
            $canSubmit = $languages !== [];
            $lastLang = $this->db->fetchOne('SELECT langid FROM xmu_private_submission
                WHERE probid = ? AND userid = ? ORDER BY submitid DESC LIMIT 1', [$pid, $user->getUserid()]);
            $defaultLang = in_array($lastLang, array_column($languages, 'langid'), true) ? $lastLang : ($languages[0]['langid'] ?? '');
        } elseif ($languages !== []) {
            $langIds = array_map(static fn($l) => $l->getLangid(), $languages);
            $lastLang = $this->db->fetchOne(
                'SELECT langid FROM submission WHERE probid = ? AND teamid = ? AND valid = 1
                  ORDER BY submittime DESC, submitid DESC LIMIT 1',
                [$pid, $submitTeam->getTeamid()]
            );
            if ($lastLang && in_array($lastLang, $langIds, true)) {
                $defaultLang = (string)$lastLang;
            } elseif (in_array('cpp', $langIds, true)) {
                $defaultLang = 'cpp';
            } else {
                $defaultLang = $langIds[0];
            }
        }

        $samplesUrl = null;
        if (!$problem->isInteractiveProblem() && $meta['sampleCount'] > 0) {
            $samplesUrl = $this->generateUrl('xmu_problemset_samples', ['pid' => $pid]);
        }

        $response = $this->render('xmu/problemset/show.html.twig', [
            'teamView' => $team !== null,
            'problem' => $problem,
            'memMb' => $this->editor->memory($problem),
            'contestId' => $this->contestId($request, $pid),
            'meta' => $meta,
            'statement' => XmuProblemViewController::prepareStatement($problem),
            'rawUrl' => $this->generateUrl('xmu_problemset_show', ['pid' => $pid, 'raw' => 1]),
            'canSubmit' => $canSubmit,
            'practiceUrl' => $practiceUrl,
            'privateSubmit' => $privateSubmit,
            'privateLimit' => $privateSubmit ? $private->limit() : 0,
            'privateReason' => $privateReason,
            'privateFingerprint' => $privateFingerprint,
            'liveContestLocked' => $liveContestLocked,
            'languages' => $languages,
            'defaultLang' => $defaultLang,
            'submissionScope' => $canSubmit && $user instanceof User && $request->hasSession()
                ? $this->access->submissionFormScope($pid, $user->getUserid(), $request->getSession()->getId()) : '',
            'samplesUrl' => $samplesUrl,
            'publicData' => $isAdmin && $this->access->dataReleased($pid, $meta['public']),
            'canEdit' => $canEdit,
            'canDelete' => $canDelete,
            'removeOnly' => $removeOnly,
            'lockReason' => !$canEdit && $meta['mine'] && $user instanceof User && !$this->isGranted('IS_IMPERSONATOR')
                && $this->access->isProblemAuthor($pid, $user->getUserid()) ? $lockReason : null,
            'needsProfile' => !$isAdmin && $team !== null && !empty($state['needsProfile']),
            'loggedIn' => $user instanceof User,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[Route('/public/submissions', name: 'xmu_submissions', methods: ['GET'])]
    public function submissions(Request $request): Response
    {
        [$visiblePids, , , $archive, $entries] = $this->problemAccess($request, records: true);
        $state = $request->attributes->get('xmu');
        $user = $this->getUser();
        $isAdmin = $this->isAdmin();
        $team = $state && $user instanceof User ? $user->getTeam() : null;
        [$scope, $params, $liveRestricted, $liveCids] = $this->submissionScope($team?->getTeamid());
        $inRegisteredLiveContest = $liveCids !== [];

        $filterProblem = trim((string)$request->query->get('problem', ''));
        // 兼容原题目页和书签的精确查询，页面只回显有权查看的题名。
        $filterPid = trim((string)$request->query->get('problem_id', ''));
        $invalidPid = $filterPid !== '' && !preg_match('/^#?[0-9]+$/D', $filterPid);
        $practiceId = $inRegisteredLiveContest ? 0 : max(0, $request->query->getInt('practice'));
        $mine = $request->query->getBoolean('mine') || $practiceId > 0;
        $effectiveMine = $mine || $liveRestricted;
        $page = $pageCount = 1;
        $pageSize = max(1, min(10, $request->query->getInt('rows', 10)));
        $filterSubmitter = $liveRestricted ? '' : trim((string)$request->query->get('submitter', ''));
        $filterLang = trim((string)$request->query->get('language', ''));
        $filterStatus = trim((string)$request->query->get('status', ''));

        $history = $liveRestricted || $practiceId ? null : $this->history->recordsSql($archive);
        $languageSql = 'SELECT langid, name FROM language WHERE allow_submit = 1 AND allow_judge = 1';
        if ($history !== null) {
            // 历史语言（如 Python 2）只加入评测筛选，不开放新提交。
            $languageSql .= " UNION ALL SELECT h.langid, MIN(h.lang_name) FROM ($history) h
                              WHERE NOT EXISTS (SELECT 1 FROM language l WHERE l.langid = h.langid
                                                 AND l.allow_submit = 1 AND l.allow_judge = 1)
                              GROUP BY h.langid";
        }
        $languages = $this->db->fetchAllAssociative($languageSql . ' ORDER BY name ASC');

        $items = [];
        if (($visiblePids || $inRegisteredLiveContest) && !$invalidPid && (!$effectiveMine || $team)) {
            $where = [$scope];
            if (!$inRegisteredLiveContest) {
                $where[] = 's.probid IN (' . implode(',', array_map('intval', $visiblePids)) . ')';
            }
            if ($practiceId > 0) {
                $where[] = 's.cid = ? AND EXISTS (SELECT 1 FROM xmu_upsolve u WHERE u.submitid = s.submitid)
                            AND NOT EXISTS (SELECT 1 FROM xmu_virtual_submission vs WHERE vs.submitid = s.submitid)';
                $params[] = $practiceId;
            }
            $records = 'SELECT s.submitid, s.probid, s.langid, l.name AS lang_name,
                               s.submittime, s.teamid, COALESCE(t.display_name, t.name) AS team_name,
                               j.result, NULL AS history_cid, t.name AS login_name, s.cid
                          FROM submission s
                          JOIN contest c ON c.cid = s.cid
                          JOIN language l ON l.langid = s.langid
                          JOIN team t ON t.teamid = s.teamid
                          ' . $this->judgingJoin() . '
                         WHERE ' . implode(' AND ', $where);
            if ($history !== null) {
                $records .= " UNION ALL $history";
            }

            // 两种来源先按各自权限取数，再统一筛选、排序和分页。
            $filters = [];
            if ($effectiveMine) {
                $filters[] = 'r.teamid = ?';
                $params[] = $team->getTeamid();
            } elseif ($filterSubmitter !== '') {
                $filters[] = '(LOCATE(?, r.team_name) > 0 OR LOCATE(?, r.login_name) > 0)';
                $params[] = $filterSubmitter;
                $params[] = $filterSubmitter;
            }
            if ($filterPid !== '') {
                $filters[] = 'r.probid = ?';
                $params[] = (int)ltrim($filterPid, '#');
            }
            if ($filterProblem !== '') {
                $filters[] = 'LOCATE(BINARY LOWER(?), BINARY LOWER(p.name)) > 0';
                $params[] = $filterProblem;
            }
            if ($filterLang !== '') {
                $filters[] = 'r.langid = ?';
                $params[] = $filterLang;
            }
            if ($filterStatus === 'pending') {
                $filters[] = "(r.result IS NULL OR r.result = '')";
            } elseif ($filterStatus === 'wrong-answer') {
                $filters[] = "r.result IN ('wrong-answer', 'no-output')";
            } elseif ($filterStatus !== '') {
                $filters[] = 'r.result = ?';
                $params[] = $filterStatus;
            }
            // 总页数和列表共用同一份可见记录与筛选条件。
            $from = " FROM ($records) r JOIN problem p ON p.probid = r.probid"
                  . ($filters ? ' WHERE ' . implode(' AND ', $filters) : '');
            $count = (int)$this->db->fetchOne('SELECT COUNT(*)' . $from, $params);
            if ($count > 0) {
                $pageCount = (int)ceil($count / $pageSize);
                $page = max(1, min($pageCount, $request->query->getInt('page', 1)));
                $sql = 'SELECT r.*, p.name AS prob_name, p.problemstatement_type,
                        EXISTS (SELECT 1 FROM xmu_problem_deleted d WHERE d.probid = p.probid) AS problem_deleted' . $from
                     . ' ORDER BY r.submittime DESC, r.submitid DESC, r.history_cid DESC'
                     . ' LIMIT ' . $pageSize . ' OFFSET ' . (($page - 1) * $pageSize);
                $items = $this->db->fetchAllAssociative($sql, $params);
                $historical = array_filter($items, static fn(array $item) => $item['history_cid'] !== null);
                $plainCids = $this->history->uniqueSubmissionCids(array_column($historical, 'submitid'));
                foreach ($items as &$item) {
                    $plainCid = $plainCids[$item['probid']][$item['submitid']] ?? null;
                    $item['detail_cid'] = $plainCid === (int)$item['history_cid'] ? null : $item['history_cid'];
                    $item['shortname'] = $entries[$item['cid']][$item['probid']] ?? null;
                    $item['archived'] = $item['problemstatement_type'] && $item['shortname'] !== null;
                }
                unset($item);
            }
        }

        $response = $this->render('xmu/problemset/submissions.html.twig', [
            'teamView' => $team !== null,
            'isAdmin' => $isAdmin,
            'liveRestricted' => $liveRestricted,
            'inRegisteredLiveContest' => $inRegisteredLiveContest,
            'myTeamId' => $team?->getTeamid(),
            'page' => $page,
            'pageCount' => $pageCount,
            'pageSize' => $pageSize,
            'invalidPid' => $invalidPid,
            'items' => $items,
            'profileIds' => $this->practice->submitterProfiles(array_column($items, 'teamid')),
            'languages' => $languages,
            'form' => [
                'mine' => (!$liveRestricted && $mine) ? 1 : null,
                'practice' => $practiceId ?: null,
                'problem_id' => $filterPid !== '' ? $filterPid : null,
                'problem' => $filterProblem,
                'submitter' => $filterSubmitter,
                'language' => $filterLang,
                'status' => $filterStatus,
            ],
            'isFiltered' => $practiceId > 0 || $filterPid !== '' || $filterProblem !== '' || $filterLang !== '' || $filterStatus !== ''
                || (!$liveRestricted && ($mine || $filterSubmitter !== '')),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[IsGranted(new Expression("is_granted('ROLE_TEAM') or is_granted('ROLE_JURY')"))]
    #[Route('/team/p/{pid<\d+>}/submit', name: 'xmu_problemset_submit', methods: ['POST'])]
    public function submit(Request $request, int $pid): Response
    {
        if (!$this->isCsrfTokenValid('problemset-submit-' . $pid, (string)$request->request->get('_token'))) {
            if ($request->isXmlHttpRequest()) {
                return $this->json(['error' => '登录或表单已过期。请先复制代码，再刷新页面。'], 403);
            }
            throw $this->createAccessDeniedException('表单已过期，请刷新页面后重试。');
        }
        [, $publicMeta, , $archive] = $this->problemAccess($request, $pid);
        if (!isset($publicMeta[$pid])) {
            throw $this->createNotFoundException();
        }
        $state = $request->attributes->get('xmu');
        $user = $this->getUser();
        $isAdmin = $this->isAdmin();
        $team = $state && $user instanceof User ? $user->getTeam() : null;
        if (!$isAdmin && $team !== null && $this->registration->hasRegisteredLiveContest($team->getTeamid())) {
            $msg = XmuContestRegistration::LIVE_PROBLEMSET_SUBMIT_DENIED;
            if ($request->isXmlHttpRequest()) {
                return $this->json(['error' => $msg], 403);
            }
            throw $this->createAccessDeniedException($msg);
        }
        $submitTeam = $isAdmin && $user instanceof User ? $this->adminSubmitTeam($user) : $team;
        $sourceContest = $this->submissionSource($pid, $archive, $team);
        if (!$sourceContest || !$submitTeam || !$user instanceof User || !$user->getEnabled() || !$submitTeam->getEnabled()
            || !$sourceContest->getAllowSubmit()
            || (!$isAdmin && empty($state['canSubmit']))) {
            throw $this->createAccessDeniedException('当前账号无法提交该题，请确认已登录并完善资料。');
        }
        $cp = $this->practice->problems($sourceContest)[$pid] ?? null;
        if (!$cp || !$cp->getAllowJudge()) {
            throw $this->createNotFoundException('该题目未开放提交。');
        }

        $langId = trim((string)$request->request->get('language', ''));
        $code = (string)$request->request->get('code', '');
        $entry = trim((string)$request->request->get('entry_point', ''));
        $file = $request->files->get('answer');
        if (!$file instanceof UploadedFile) {
            $file = null;
        }

        try {
            $sid = $this->practice->withLockedContest(
                $sourceContest,
                fn() => $this->practice->upsolve($cp, $user, $langId, $file, $code, $entry, $isAdmin ? $submitTeam : null)
            );
            $detailUrl = $this->generateUrl('xmu_submission', ['submitId' => $sid]);
            // 保留已安装的 submit 1.1.2 用于确认提交成功的响应字段。
            return $request->isXmlHttpRequest() ? $this->json([
                'url' => $this->generateUrl('xmu_problemset_submission', ['pid' => $pid, 'submitId' => $sid]),
                'detailUrl' => $detailUrl,
            ]) : $this->redirect($detailUrl);
        } catch (DomainException $e) {
            if ($request->isXmlHttpRequest()) {
                return $this->json(['error' => $e->getMessage()], 422);
            }
            $this->addFlash('danger', $e->getMessage());
            return $this->show($request, $pid)->setStatusCode(422);
        }
    }

    private function historyDetail(int $cid, int $pid, int $submitId, bool $poll): Response
    {
        $contest = $this->practice->contest($cid);
        $cp = $this->practice->problems($contest)[$pid] ?? throw $this->createNotFoundException();
        $data = $this->history->submission($contest, $pid, $submitId);
        $row = $data['selected'];
        if ($poll) {
            return $this->json(['result' => $row['result']])->setPrivate()->setMaxAge(0);
        }
        $user = $this->getUser();
        $deleted = $this->access->isDeleted($pid);
        $canViewData = !$deleted && ($this->isAdmin()
            || $this->canViewReleasedTestdata($user instanceof User ? $user : null, $pid));
        $files = $canViewData && $row['tests'] ? $this->historyTestFiles($pid, $row['tests']) : [];
        $cases = [];
        foreach ($row['tests'] as $i => $test) {
            $cases[] = [
                'ranknumber' => $i + 1,
                'runresult' => match ($test['verdict']) {
                    'AC' => 'correct', 'WA' => 'wrong-answer', 'TLE' => 'timelimit',
                    'RE' => 'run-error', 'MLE' => 'memory-limit', 'OLE' => 'output-limit',
                    default => $test['verdict'],
                },
                'runtime' => $test['time'] === null ? null : $test['time'] / 1000,
                'memory' => $test['memory'],
                'can_view_data' => isset($files[$i]),
            ] + ($files[$i] ?? []);
        }
        $response = $this->render('xmu/problemset/submission.html.twig', [
            'cases' => $cases,
            'totalMs' => $row['time_ms'],
            'peakMemory' => $row['memory_kib'],
            'sourceSize' => $row['source_size'],
            'profileIds' => $this->practice->submitterProfiles([$row['teamid']]),
            'teamView' => $this->getUser()?->getTeam() !== null,
            'submission' => [
                'submitid' => $submitId, 'probid' => $pid, 'practice_id' => $cid, 'problem_deleted' => $deleted,
                'cid' => $cid, 'shortname' => $cp->getShortname(), 'archived' => (bool)$cp->getProblem()->getProblemstatementType(),
                'name' => $cp->getProblem()->getName(), 'team_name' => $data['name'], 'teamid' => $row['teamid'],
                'langid' => $row['language'], 'lang_name' => $row['language'],
                'result' => $row['result'],
                'output_compile' => $row['diagnostics'],
                'submittime' => $contest->getStarttime() + $row['rel_time'],
            ],
            'files' => $row['sourcecode'] === null ? [] : [['filename' => '源代码', 'sourcecode' => $row['sourcecode']]],
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/submission/{submitId<\d+>}', name: 'xmu_submission', defaults: ['_xmu_login_required' => true], methods: ['GET'])]
    public function shortSubmission(Request $request, int $submitId): Response
    {
        // 同号历史的显式场次只在保留题号的旧地址上生效。
        if ($request->query->has('history')) {
            throw $this->createNotFoundException();
        }
        $pid = $this->db->fetchOne('SELECT probid FROM submission WHERE submitid = ? AND valid = 1', [$submitId]);
        if ($pid === false) {
            $pid = array_key_first($this->history->uniqueSubmissionCids([$submitId]));
            if ($pid === null) {
                throw $this->createNotFoundException();
            }
        }
        $request->attributes->add(['_route' => 'xmu_problemset_submission', 'pid' => (int)$pid]);
        return $this->submissionDetail($request, (int)$pid, $submitId);
    }

    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/team/p/{pid<\d+>}/submission/{submitId<\d+>}', name: 'xmu_problemset_submission', methods: ['GET'])]
    public function submissionDetail(Request $request, int $pid, int $submitId): Response
    {
        if ($request->query->has('history')) {
            return $this->historyDetail($request->query->getInt('history'), $pid, $submitId, $request->query->getBoolean('status_only'));
        }
        $state = $request->attributes->get('xmu');
        $user = $this->getUser();
        $isAdmin = $this->isAdmin();
        $team = $state && $user instanceof User ? $user->getTeam() : null;
        $myTeamId = $team?->getTeamid();
        [$scope, $params, $liveRestricted, $liveCids] = $this->submissionScope($myTeamId);

        if ($liveRestricted) {
            $meta = $this->practice->submissionMeta($submitId);
            if ($myTeamId === null || ($meta !== null && $meta['teamid'] !== $myTeamId)) {
                throw $this->createAccessDeniedException(XmuSubmissionAccessListener::DENIED_MESSAGE);
            }
            if ($meta === null) {
                throw $this->createNotFoundException();
            }
            if ($liveCids !== [] && !in_array($meta['cid'], $liveCids, true)) {
                throw $this->createAccessDeniedException(XmuSubmissionAccessListener::DENIED_MESSAGE);
            }
        }

        [$visible, $publicMeta, , , $entries] = $this->problemAccess($request, $pid, records: true);
        if (!$visible && $liveCids === []) {
            throw $this->createNotFoundException();
        }
        $poll = $request->query->getBoolean('status_only');
        $fields = $poll ? 'j.result' : 's.submitid, s.teamid, s.langid, l.name AS lang_name, s.submittime,
            j.judgingid, j.result, j.output_compile, p.name, p.problemstatement_type, s.cid, s.probid, COALESCE(t.display_name, t.name) AS team_name,
            IF(u.submitid IS NULL, NULL, s.cid) AS practice_id';
        $joins = $poll
            ? ' JOIN contest c ON c.cid = s.cid'
            : ' JOIN contest c ON c.cid = s.cid JOIN team t ON t.teamid = s.teamid JOIN language l ON l.langid = s.langid JOIN problem p ON p.probid = s.probid
            LEFT JOIN xmu_upsolve u ON u.submitid = s.submitid';
        $row = $this->db->fetchAssociative(
            "SELECT $fields FROM submission s $joins
               " . $this->judgingJoin() . "
              WHERE s.submitid = ? AND s.probid = ? AND $scope",
            [$submitId, $pid, ...$params]
        );
        if (!$row) {
            if (!$liveRestricted && !$this->db->fetchOne(
                'SELECT 1 FROM submission WHERE submitid = ? AND probid = ? AND valid = 1',
                [$submitId, $pid]
            )) {
                $historyCids = $this->db->fetchFirstColumn(
                    'SELECT cid FROM xmu_history_submission WHERE probid = ? AND source_id = ? LIMIT 2',
                    [$pid, $submitId]
                );
                if (count($historyCids) === 1) {
                    return $this->historyDetail((int)$historyCids[0], $pid, $submitId, $poll);
                }
            }
            throw $this->createNotFoundException();
        }
        if ($poll) {
            return $this->json(['result' => $row['result']])->setPrivate()->setMaxAge(0);
        }
        $row['shortname'] = $entries[$row['cid']][$pid] ?? null;
        $row['archived'] = $row['problemstatement_type'] && $row['shortname'] !== null;
        if (isset($row['output_compile']) && is_resource($row['output_compile'])) {
            $row['output_compile'] = stream_get_contents($row['output_compile']) ?: '';
        }
        if ($this->practice->hideOwnSource($myTeamId, (int)$row['teamid'], $isAdmin)) {
            $files = [];
            $sourceSize = (int)$this->db->fetchOne(
                'SELECT SUM(OCTET_LENGTH(sourcecode)) FROM submission_file WHERE submitid = ?', [$submitId]
            );
        } else {
            $files = $this->db->fetchAllAssociative(
                'SELECT filename, sourcecode FROM submission_file WHERE submitid = ? ORDER BY ranknumber ASC',
                [$submitId]
            );
            $sourceSize = 0;
            foreach ($files as &$f) {
                if (is_resource($f['sourcecode'])) {
                    $f['sourcecode'] = stream_get_contents($f['sourcecode']);
                }
                $sourceSize += strlen((string)$f['sourcecode']);
            }
            unset($f);
        }

        $isOwner = $myTeamId !== null && (int)$row['teamid'] === $myTeamId;
        $row['problem_deleted'] = $this->access->isDeleted($pid);
        $cases = [];
        $released = !$isAdmin && $liveCids === [] && $this->access->dataReleased($pid, isset($publicMeta[$pid]));
        if ($row['judgingid'] !== null && ($isAdmin || $released)) {
            [$cases] = $this->loadTestcases($pid, (int)$row['judgingid']);
            $allowData = !$row['problem_deleted'] && ($isAdmin
                || (!$liveRestricted && $this->canViewReleasedTestdata($user instanceof User ? $user : null, $pid, released: true)));
            $allowRunOutput = $isAdmin || ($allowData && $isOwner);
            foreach ($cases as &$tc) {
                $tc['can_view_data'] = $allowData && !$tc['deleted'];
                if (!$tc['can_view_data']) {
                    $tc['input_data'] = null;
                    $tc['answer_data'] = null;
                    unset($tc['truncated']);
                }
                if (!$allowRunOutput || $tc['deleted']) {
                    $tc['user_output'] = null;
                    $tc['stderr'] = null;
                    $tc['message'] = null;
                    unset($tc['truncated']['user_output'], $tc['truncated']['stderr'], $tc['truncated']['message']);
                }
            }
            unset($tc);
        }
        $times = array_filter(array_column($cases, 'runtime'), 'is_numeric');
        $memory = array_filter(array_column($cases, 'memory'), 'is_numeric');
        $response = $this->render('xmu/problemset/submission.html.twig', [
            'cases' => $cases,
            'totalMs' => $times ? (int)round(array_sum($times) * 1000) : null,
            'peakMemory' => $memory ? max($memory) : null,
            'sourceSize' => $sourceSize,
            'teamView' => $team !== null,
            'submission' => $row,
            'profileIds' => $this->practice->submitterProfiles([$row['teamid']]),
            'files' => $files,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[Route('/public/p/{pid<\d+>}/samples.zip', name: 'xmu_problemset_samples', methods: ['GET'])]
    public function samples(Request $request, int $pid): Response
    {
        [$visible] = $this->problemAccess($request, $pid);
        if (!$visible) {
            throw $this->createNotFoundException();
        }
        $rows = $this->db->fetchAllAssociative(
            'SELECT t.ranknumber, tc.input, tc.output
               FROM testcase t JOIN testcase_content tc ON tc.testcaseid = t.testcaseid
               JOIN problem p ON p.probid = t.probid
              WHERE t.probid = ? AND t.deleted = 0 AND t.sample = 1 AND (p.types & ?) = 0 ORDER BY t.ranknumber ASC',
            [$pid, Problem::TYPE_INTERACTIVE]
        );
        if (!$rows) {
            throw $this->createNotFoundException();
        }
        return self::testcaseZip($pid, $rows, true);
    }

    private static function testcaseZip(int $pid, iterable $rows, bool $samplesOnly, bool $stream = false): Response
    {
        $tmp = tempnam(sys_get_temp_dir(), $samplesOnly ? 'xmu-smp-' : 'xmu-td-');
        if ($tmp === false) {
            throw new \RuntimeException('无法创建临时数据包。');
        }
        $suffix = $samplesOnly ? 'samples' : 'testdata';
        $headers = [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => "attachment; filename=\"problem-$pid-$suffix.zip\"",
            'Cache-Control' => 'private, no-store',
        ];
        try {
            $zip = new ZipArchive();
            $source = $stream ? tmpfile() : null;
            if ($source === false || $zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('无法打开临时数据包。');
            }
            // addFromString 会将全部内容保留到关包。大题将各文件写入同一私有临时文件，按区间压缩。
            $put = static function (string $name, string $bytes) use ($zip, $source): bool {
                if (!$source || $bytes === '') {
                    return $zip->addFromString($name, $bytes);
                }
                $offset = ftell($source);
                return $offset !== false && fwrite($source, $bytes) === strlen($bytes) && fflush($source)
                    && $zip->addFile(stream_get_meta_data($source)['uri'], $name, $offset, strlen($bytes));
            };
            $sample = $test = 0;
            foreach ($rows as $row) {
                $base = !$samplesOnly && $row['sample'] ? 'sample' . (++$sample) : (string)(++$test);
                if (!$put("$base.in", (string)$row['input']) || !$put("$base.ans", (string)$row['output'])) {
                    throw new \RuntimeException('无法写入测试数据。');
                }
            }
            if (!$zip->close() || ($content = $stream ? fopen($tmp, 'rb') : file_get_contents($tmp)) === false) {
                throw new \RuntimeException('无法生成测试数据包。');
            }
            if (!$stream) {
                return new Response($content, 200, $headers);
            }
            $size = fstat($content)['size'] ?? throw new \RuntimeException('无法读取测试数据包大小。');
            $headers['Content-Length'] = (string)$size;
            return new StreamedResponse(static function () use ($content, $size): void {
                try {
                    if (fpassthru($content) !== $size) {
                        throw new \RuntimeException('测试数据包传输中断。');
                    }
                } finally {
                    fclose($content);
                }
            }, 200, $headers);
        } finally {
            unset($put, $zip, $source);
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    #[Route('/public/p/{pid<\d+>}/attachment/{attachmentId<\d+>}', name: 'xmu_problemset_attachment', methods: ['GET'])]
    public function attachment(Request $request, int $pid, int $attachmentId): StreamedResponse
    {
        [$visible] = $this->problemAccess($request, $pid);
        if (!$visible) {
            throw $this->createNotFoundException();
        }
        $attachment = $this->em->createQueryBuilder()
            ->from(ProblemAttachment::class, 'a')
            ->join('a.content', 'ac')
            ->select('a', 'ac')
            ->andWhere('a.problem = :probid')
            ->andWhere('a.attachmentid = :attachmentid')
            ->setParameter('probid', $pid)
            ->setParameter('attachmentid', $attachmentId)
            ->getQuery()
            ->getOneOrNullResult();
        if (!$attachment instanceof ProblemAttachment) {
            throw $this->createNotFoundException();
        }
        $response = $attachment->getStreamedResponse();
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    private function historyTestFiles(int $pid, array $tests): array
    {
        [$rows] = $this->loadTestcases($pid, withFiles: true);
        // 本站重评按题库顺序保存，包含导入时补齐的样例。题包发生变化时不展示错位的预览。
        if (isset($tests[0]['input'])) {
            if (array_column($rows, 'orig_input_filename') !== array_column($tests, 'input')
                || count($rows) !== count($tests)) {
                return [];
            }
            foreach ($rows as &$file) {
                $file['download_rank'] = $file['ranknumber'];
            }
            unset($file);
            return $rows;
        }
        // 原站记录按数字文件名排序，没有额外样例。
        $files = [];
        foreach ($rows as $file) {
            $name = (string)$file['orig_input_filename'];
            if ($file['sample'] && preg_match('/^sample-\d+\.in$/D', $name)) {
                continue;
            }
            if (!preg_match('/^(\d+)\.in$/D', $name, $match) || isset($files[(int)$match[1]])) {
                return [];
            }
            $file['download_rank'] = $file['ranknumber'];
            $files[(int)$match[1]] = $file;
        }
        if (count($files) !== count($tests)) {
            return [];
        }
        ksort($files, SORT_NUMERIC);
        return array_values($files);
    }

    /**
     * 读取测试点列表并生成 YbtOJ 风格的输入/输出文件名和总大小。
     *
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private function loadTestcases(int $pid, ?int $judgingId = null, bool $withFiles = false): array
    {
        // 单个预览最多读取 4 KiB，下载保留原始字节。
        $preview = $withFiles || $judgingId !== null;
        $fields = $preview ? ', LEFT(tc.input, 4097) AS input_data, LEFT(tc.output, 4097) AS answer_data' : '';
        $joins = '';
        $where = 't.probid = ? AND t.deleted = 0';
        $order = 't.ranknumber';
        if ($judgingId !== null) {
            // DOMjudge 按当时的测试点顺序插入运行记录。删点后，旧顺序与当前下载序号可能不同。
            $order = 'r.runid';
            $where = 'r.judgingid = ? AND (t.probid = ? OR (t.probid IS NULL AND t.deleted = 1))';
            $fields .= ', t.deleted, r.runresult, r.runtime, LEFT(o.metadata, 4096) AS metadata,
                         LEFT(o.output_run, 4097) AS user_output, LEFT(o.output_error, 4097) AS stderr,
                         LEFT(o.team_message, 4097) AS message';
            $joins = 'JOIN judging_run r ON r.testcaseid = t.testcaseid
                      LEFT JOIN judging_run_output o ON o.runid = r.runid';
        }
        $rows = $this->db->fetchAllAssociative(
            "SELECT t.ranknumber, t.sample, t.orig_input_filename,
                    OCTET_LENGTH(tc.input) AS in_size, OCTET_LENGTH(tc.output) AS out_size
                    $fields
               FROM testcase t LEFT JOIN testcase_content tc ON tc.testcaseid = t.testcaseid AND t.deleted = 0
               $joins
              WHERE $where ORDER BY $order ASC",
            $judgingId !== null ? [$judgingId, $pid] : [$pid]
        );
        $sampleIdx = 0;
        $secretIdx = 0;
        $totalSize = 0;
        foreach ($rows as $offset => &$r) {
            $isSample = !empty($r['sample']);
            $base = $isSample ? 'sample' . (++$sampleIdx) : (string)(++$secretIdx);
            $r['in_name'] = $base . '.in';
            $r['out_name'] = $base . '.ans';
            $r['in_size'] = (int)($r['in_size'] ?? 0);
            $r['out_size'] = (int)($r['out_size'] ?? 0);
            if ($judgingId !== null) {
                $r['download_rank'] = $r['ranknumber'];
                $r['ranknumber'] = $offset + 1;
                $r['memory'] = preg_match('/^memory-bytes:\s*(\d+)/m', (string)$r['metadata'], $match)
                    ? (int)ceil((int)$match[1] / 1024) : null;
                unset($r['metadata']);
            }
            if ($preview) {
                foreach (['input_data', 'answer_data', 'user_output', 'stderr', 'message'] as $key) {
                    if (isset($r[$key]) && strlen($r[$key]) > 4096) {
                        $r['truncated'][$key] = true;
                        $r[$key] = mb_strcut($r[$key], 0, 4096, 'UTF-8');
                    }
                }
            }
            $totalSize += (int)($r['in_size'] ?? 0) + (int)($r['out_size'] ?? 0);
        }
        unset($r);
        return [$rows, $totalSize];
    }

    #[IsGranted(new Expression("is_granted('ROLE_TEAM') or is_granted('ROLE_JURY')"))]
    #[Route('/team/p/preview-markdown', name: 'xmu_problemset_preview', methods: ['POST'])]
    public function previewMarkdown(Request $request): Response
    {
        $this->requireSoloUid($request);
        if (!$this->isCsrfTokenValid('problemset-preview', (string)$request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $form = $request->request;
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            if ($form->getString('preview_form') === '1') {
                $pid = $form->getInt('preview_pid');
                $problem = $pid ? $this->checkOwnedEditable($request, $pid, true)[0] : null;
                $html = $this->editor->preview($form, $problem, !$pid || !$this->access->impact($pid, false)['locked']);
            } else {
                $html = XmuProblemArchive::renderMarkdownFragment($form->getString('s'));
            }
            return new Response(XmuStatementHtml::preservePreNewlines($html), 200,
                $headers + ['Content-Type' => 'text/html; charset=UTF-8']);
        } catch (DomainException $e) {
            return new Response($e->getMessage(), 422, $headers + ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
    }

    private function contestId(Request $request, ?int $pid = null): ?int
    {
        if (!$request->query->has('contest')) {
            return null;
        }
        $raw = $request->query->getString('contest');
        $cid = (int)$raw;
        if ($cid < 1 || (string)$cid !== $raw) {
            throw $this->createNotFoundException();
        }
        return $pid === null || $this->drafts->includes($cid, $pid) ? $cid : null;
    }

    #[IsGranted(new Expression("is_granted('ROLE_TEAM') or is_granted('ROLE_JURY')"))]
    #[Route('/team/p/new', name: 'xmu_problemset_new', methods: ['GET', 'POST'])]
    public function create(Request $request, XmuProblemArchive $archive): Response
    {
        $uid = $this->requireSoloUid($request);
        $cid = $this->contestId($request);
        $form = $request->request;
        $online = $request->isMethod('POST') ? $form->getString('create_mode') === 'online' : $request->query->get('mode') !== 'zip';
        if (!$online && $cid === null) {
            $importForm = $this->createForm(ProblemUploadType::class);
            $importForm->remove('contest');
            if ($request->isMethod('POST')) {
                $importForm->handleRequest($request);
                if ($importForm->isSubmitted() && $importForm->isValid()) {
                    try {
                        $problem = $this->db->transactional(function () use ($uid, $importForm, $archive) {
                            $p = $archive->import($importForm->get('archive')->getData(), null, null, $uid);
                            $this->db->insert('xmu_problem_author', ['probid' => $p->getProbid(), 'userid' => $uid]);
                            return $p;
                        });
                        [$samples, $tests] = $this->db->fetchNumeric(
                            'SELECT SUM(sample = 1), SUM(sample = 0) FROM testcase WHERE probid = ? AND deleted = 0',
                            [$problem->getProbid()]
                        );
                        $this->addFlash('success', "已导入题目 #{$problem->getProbid()}，样例 {$samples} 组，正式点 {$tests} 个。"
                            . '未导入验题程序，需在比赛中另行验题。');
                        return $this->redirectToRoute('xmu_problemset_show', ['pid' => $problem->getProbid()]);
                    } catch (DomainException $e) {
                        $this->addFlash('danger', $e->getMessage());
                    }
                } else {
                    $this->addFlash('danger', '请选择有效的 ZIP 题包后重新导入。');
                }
            }
            return $this->render('xmu/problemset/new.html.twig', [
                'teamView' => true, 'importForm' => $importForm->createView(),
            ]);
        }

        $query = $cid ? ['contest' => $cid] : [];
        $intent = 'problemset-create' . ($cid ? "-$cid" : '');
        $fields = $this->editor->fields();
        if ($request->isMethod('POST')) {
            if (!$online || !$this->isCsrfTokenValid($intent, $form->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            try {
                $fields = XmuProblemEditor::submitted($form, $fields);
                [$seconds, $memory] = XmuProblemEditor::limits($fields);
                $spec = [
                    'name' => $fields['title'], 'timelimit' => $seconds, 'memlimit' => $memory,
                    'statement' => XmuProblemEditor::markdown($fields), 'linkSamples' => true,
                    'cases' => array_map(static fn(array $pair) => ['input' => $pair[0], 'output' => $pair[1], 'sample' => true],
                        XmuProblemEditor::pairs($fields)),
                ];
                $problem = $this->db->transactional(function () use ($uid, $spec, $archive, $cid) {
                    $contest = $cid ? $this->drafts->requireEditable($cid) : null;
                    $p = $archive->createOnline(null, $spec, null, $uid);
                    $this->db->insert('xmu_problem_author', ['probid' => $p->getProbid(), 'userid' => $uid]);
                    if ($contest) {
                        $this->drafts->attach($contest, $p);
                    }
                    return $p;
                });
                if ($form->getString('next') === 'trial') {
                    return $this->redirectToRoute('xmu_problemset_trial', ['pid' => $problem->getProbid()] + $query);
                }
                $this->addFlash('success', "题目 #{$problem->getProbid()} 已创建。");
                return $cid ? $this->redirectToRoute('xmu_manage_edit', ['id' => $cid, '_fragment' => 'problem-' . $problem->getProbid()])
                    : $this->redirectToRoute('xmu_problemset_show', ['pid' => $problem->getProbid()]);
            } catch (DomainException $e) {
                $this->addFlash('danger', $e->getMessage());
            }
        }
        if ($cid) {
            $this->drafts->requireEditable($cid);
        }
        return $this->render('xmu/problemset/edit.html.twig', [
            'teamView' => true, 'isNew' => true, 'problem' => null, 'contestId' => $cid,
            'formAction' => $this->generateUrl('xmu_problemset_new', $query),
            'csrfIntent' => $intent, 'fields' => $fields,
        ], new Response('', 200, ['Cache-Control' => 'private, no-store']));
    }

    #[IsGranted(new Expression("is_granted('ROLE_TEAM') or is_granted('ROLE_JURY')"))]
    #[Route('/team/p/{pid<\d+>}/edit', name: 'xmu_problemset_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, int $pid): Response
    {
        $uid = $this->requireSoloUid($request);
        [$problem] = $this->checkOwnedEditable($request, $pid, true);
        $cid = $this->contestId($request, $pid);
        $query = ['pid' => $pid] + ($cid ? ['contest' => $cid] : []);
        $returnTrial = $request->query->get('from') === 'trial' && $this->access->canRun($pid, $uid);
        // 与测试数据页使用同一份编辑权限和锁定状态，验题整包应用的权限另行核对。
        $impact = $this->access->impact($pid, $this->isAdmin());
        $original = $fields = $this->editor->fields($problem, !$impact['locked']);
        $form = $request->request;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid("problemset-edit-$pid", $form->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            try {
                $fields = XmuProblemEditor::submitted($form, $fields);
                $contests = $this->access->contests($pid);
                $this->db->transactional(function () use ($request, $pid, $uid, $fields, $original, $contests, $form) {
                    $this->access->lockForApply($pid, $contests, $form->getString('impact'));
                    [$problem] = $this->checkOwnedEditable($request, $pid, true);
                    $samples = $form->getString('samples_form') === '1';
                    // 只改限制时，旧题从正文识别出的样例不应被转成文件或重排题面。
                    if ($samples && ((string)$fields['time_limit'] !== (string)$original['time_limit']
                            || (string)$fields['memory_limit'] !== (string)$original['memory_limit'])
                        && $fields['title'] === $original['title']
                        && XmuProblemEditor::markdown($fields, false) === XmuProblemEditor::markdown($original, false)
                        && XmuProblemEditor::pairs($fields, $original['savedSamples']) === XmuProblemEditor::pairs($original, $original['savedSamples'])) {
                        $samples = false;
                    }
                    $this->editor->save($problem, $uid, $original, $fields, $samples,
                        !$this->access->impact($pid, false)['locked']);
                    $this->em->flush();
                });
                if ($returnTrial || ($form->getString('next') === 'trial' && $this->access->canRun($pid, $uid))) {
                    return $this->redirectToRoute('xmu_problemset_trial', $query);
                }
                $this->addFlash('success', '题目已保存。');
                return $cid ? $this->redirectToRoute('xmu_manage_edit', ['id' => $cid, '_fragment' => "problem-$pid"])
                    : $this->redirectToRoute('xmu_problemset_show', ['pid' => $pid]);
            } catch (DomainException $e) {
                if ($impact['locked']) {
                    $fields['time_limit'] = $original['time_limit'];
                    $fields['memory_limit'] = $original['memory_limit'];
                }
                $this->addFlash('danger', $e->getMessage());
            }
        }
        return $this->render('xmu/problemset/edit.html.twig', [
            'teamView' => true, 'isNew' => false, 'problem' => $problem, 'contestId' => $cid, 'returnTrial' => $returnTrial,
            'formAction' => $this->generateUrl('xmu_problemset_edit', $query + ($returnTrial ? ['from' => 'trial'] : [])),
            'csrfIntent' => "problemset-edit-$pid", 'fields' => $fields, 'impact' => $impact,
        ], new Response('', 200, ['Cache-Control' => 'private, no-store']));
    }

    // 切回标签页时与首屏共用公开结论和个人状态的可见范围。
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/team/p/build-states', name: 'xmu_problemset_build_states', methods: ['GET'])]
    public function buildStates(Request $request, XmuBuildJobs $jobs): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $ids = $request->query->getString('ids');
        $headers = ['Cache-Control' => 'private, no-store'];
        if (!preg_match('/^\d{1,10}(?:,\d{1,10}){0,49}$/D', $ids)) {
            return $this->json([], 400, $headers);
        }
        $states = $jobs->indicators($user->getUserid(), array_unique(array_map('intval', explode(',', $ids))));
        return $this->json(array_map(static fn(string $state) => [$state, ...XmuBuildJobs::LABELS[$state]], $states),
            200, $headers);
    }

    #[IsGranted(new Expression("is_granted('ROLE_TEAM') or is_granted('ROLE_JURY')"))]
    #[Route('/team/p/{pid<\d+>}/trial', name: 'xmu_problemset_trial', methods: ['GET', 'POST'])]
    public function trial(Request $request, int $pid, XmuBuildJobs $jobs, XmuBuildFiles $files, XmuStatementLint $lint,
                          XmuAssistJobs $assist, XmuAssistConfig $assistConfig): Response
    {
        $uid = $this->requireSoloUid($request);
        if (!$this->isGranted('IS_AUTHENTICATED_FULLY') || $this->isGranted('IS_IMPERSONATOR')) {
            throw $this->createAccessDeniedException();
        }
        [$problem, , , $canApply, $lockReason] = $this->checkOwnedEditable($request, $pid);
        $principal = $this->access->trialMode($pid, $uid);
        if ($principal === null && (!$lockReason || !$this->access->isProblemAuthor($pid, $uid))) {
            throw $this->createNotFoundException();
        }
        // 公开后的出题人可复验个人草稿，不能通过验题页写回原题或取走整包数据。
        $canManage = $principal === 'admin' || $canApply;
        $private = ['Cache-Control' => 'private, no-store'];
        $intent = "problem-trial-$pid-$uid";
        $cid = $this->contestId($request, $pid);
        if ($principal === null && ($request->isMethod('POST') || $request->query->has('status'))) {
            return $this->json(['error' => $lockReason . '验题已锁定，请保留当前修改，再刷新查看自己的程序。'], 422, $private);
        }
        if (!$canManage && $request->query->has('download')) {
            throw $this->createAccessDeniedException('题目已锁定，不能下载题包。');
        }
        if ($principal === null || (!$canManage && $request->isMethod('GET')
            && ($request->query->has('programs') || $request->query->has('program')))) {
            return $this->myPrograms($request, $problem, $uid, $lockReason, $jobs, $cid);
        }
        try {
            if ($request->isMethod('POST')) {
                $form = $request->request;
                if (!$this->isCsrfTokenValid($intent, $form->getString('_token'))) {
                    throw $this->createAccessDeniedException('表单已过期，请刷新后再试。');
                }
                $action = $form->getString('action');
                if ($action === 'run') {
                    throw new DomainException('请先确认 AI 检查，再开始验题。');
                }
                if (!$canManage && !in_array($action, ['save', 'cancel'], true)) {
                    throw new DomainException('题目和数据已锁定，只能复验自己的草稿。');
                }
                if ($action === 'samples') {
                    return $this->json($this->saveTrialSamples($request, $pid, $uid, $files, $jobs), 200, $private);
                }
                $append = null;
                if (in_array($action, ['prepare', 'append'], true)) {
                    if ($form->has('draft')) {
                        throw new DomainException('请使用本人账号和已通过的验题草稿追加正式点。');
                    }
                    $append = ['principal' => $principal, 'count' => $form->getInt('count', -1),
                        'approval' => $form->getString('approval'), 'confirmed' => $form->getString('confirm') === 'yes'];
                }
                $contests = $action === 'apply' || $append ? $this->access->contests($pid) : [];
                $this->db->transactional(function () use ($request, $pid, $uid, $form, $jobs, $action, $contests, $append) {
                    if ($action === 'apply' || $append) {
                        $this->access->lockForApply($pid, $contests, $form->getString('impact'));
                    }
                    [$problem, , , $mayReplace] = $this->checkOwnedEditable($request, $pid, $action === 'apply' || $append);
                    if (!$this->access->canRun($pid, $uid)) {
                        throw $this->createAccessDeniedException();
                    }
                    if ($action === 'apply' && (!$mayReplace || $form->getString('confirm') !== 'yes')) {
                        throw new DomainException('请确认替换。已发布或已有提交的题目不能在这里替换数据。');
                    }
                    $jobs->change($problem, $uid, $form->getInt('version', -1), $action,
                        $form->getString('draft'), $form->getString('fingerprint'), $form->getString('request_id'),
                        removeChecker: $form->getString('remove_checker') === 'yes', append: $append);
                });
                return $this->json($jobs->status($pid, $uid, principal: $principal), 200, $private);
            }
            if ($request->query->has('download')) {
                $zip = $jobs->download($pid, $uid, $request->query->getInt('download'));
                return new Response($zip, 200, $private + [
                    'Content-Type' => 'application/zip',
                    'Content-Disposition' => "attachment; filename=\"problem-$pid.zip\"",
                ]);
            }
            if ($request->query->has('status')) {
                $job = $jobs->status($pid, $uid, principal: $principal);
                if ($job['state'] === 'queued' && !$this->db->fetchOne("SELECT IS_USED_LOCK('xmu_build_worker')")) {
                    $job['message'] = '验题服务暂时离线，恢复后自动运行。';
                }
                return $this->json($job, 200, $private);
            }
            $snapshot = $files->snapshot($pid);
            $canApply = $canApply && !$snapshot['reportOnly'];
            $job = $jobs->status($pid, $uid, true, $principal, $snapshot);
            $job['stale'] ??= isset($job['fingerprint']) && $job['fingerprint'] !== $snapshot['fingerprint'];
            $agentEnabled = $assist->available($pid, $uid);
            if ($job['stale'] || !isset($job['report']['lint'])) {
                $job['initialLint'] = $lint->lintProblem($problem);
            }
            $impact = $this->access->impact($pid, $this->isAdmin());
            $fields = $this->editor->fields($problem, $canManage && !$impact['locked']);
            $previousTests = $previousSamples = null;
            $base = $job['draft']['base'] ?? [];
            if ($base) {
                $previous = array_filter($snapshot['cases'], static fn(array $c) => in_array($c['md5sum_input'], $base, true));
                if (count($previous) === count($base)) {
                    $previousSamples = array_sum(array_column($previous, 'sample'));
                    $previousTests = count($previous) - $previousSamples;
                }
            }
            $response = $this->render('xmu/problemset/trial.html.twig', [
                'problem' => $problem, 'job' => $job, 'intent' => $intent, 'fingerprint' => $snapshot['fingerprint'],
                'samples' => $snapshot['samples'], 'tests' => count($snapshot['cases']) - $snapshot['samples'],
                'canManage' => $canManage, 'canApply' => $canApply, 'contestId' => $cid,
                'reportOnly' => !$canManage || $snapshot['reportOnly'],
                'linkedSamples' => XmuProblemArchive::linkedSamples($problem),
                'agentEnabled' => $agentEnabled,
                'assistConfig' => $agentEnabled ? $assistConfig->view($uid) : null,
                'officialChecker' => $snapshot['checker'] !== null,
                'agentDisabledReason' => $agentEnabled ? '' : 'AI 检查服务暂时离线，请稍后重试。',
                'impact' => $impact, 'sampleFields' => $fields,
                'lockReason' => $lockReason,
                'previousTests' => $previousTests, 'previousSamples' => $previousSamples,
                'memory' => (int)ceil($snapshot['problem']['memlimit'] / 1024),
            ]);
            $response->headers->set('Cache-Control', $private['Cache-Control']);
            return $response;
        } catch (DomainException $e) {
            if ($request->isMethod('POST') || $request->query->has('status')) {
                return $this->json(['error' => $e->getMessage()] + ($e instanceof XmuTrialException ? ['target' => $e->target] : []),
                    422, $private);
            }
            if (!$request->query->has('download')) {
                // 暂不支持的交互题仍可在验题页查看题面检查。
                return $this->render('xmu/problemset/trial.html.twig', [
                    'problem' => $problem, 'unavailable' => $e->getMessage(), 'issues' => $lint->lintProblem($problem),
                    'contestId' => $cid, 'canManage' => $canManage,
                ], new Response('', 200, $private));
            }
            $this->addFlash('warning', $e->getMessage());
            return $this->redirectToRoute('xmu_problemset_show', ['pid' => $pid]);
        }
    }

    private function saveTrialSamples(Request $request, int $pid, int $uid, XmuBuildFiles $files, XmuBuildJobs $jobs): array
    {
        $form = $request->request;
        $inputs = $form->all('sample_input');
        $outputs = $form->all('sample_output');
        if ($form->getString('confirm') !== 'yes' || $form->getInt('count', -1) !== count($inputs)
            || count($inputs) !== count($outputs)) {
            throw new DomainException('请核对要保存的样例。');
        }
        $contests = $this->access->contests($pid);
        return $this->db->transactional(function () use ($request, $form, $pid, $uid, $contests, $files, $jobs, $inputs, $outputs) {
            $this->access->lockForApply($pid, $contests, $form->getString('impact'));
            [$problem, , , $canApply] = $this->checkOwnedEditable($request, $pid, true);
            $mode = $this->access->trialMode($pid, $uid);
            if ($mode === null || ($mode !== 'admin' && !$canApply)) {
                throw $this->createAccessDeniedException();
            }
            $files->snapshot($pid, $form->getString('fingerprint'));
            $job = $jobs->status($pid, $uid);
            if ($job['version'] !== $form->getInt('version', -1) || in_array($job['state'], ['queued', 'running'], true)) {
                throw new DomainException('验题草稿已变化或正在运行，请刷新后再修改样例。');
            }
            $original = $this->editor->fields($problem, !$this->access->impact($pid, false)['locked']);
            // 只接受样例两列及原组序号。题面、标题和限制使用锁内读取的原值。
            $fields = $original;
            $fields['revision'] = $form->getString('revision');
            $fields['samples'] = XmuProblemEditor::submitted(new InputBag([
                'samples_form' => '1', 'sample_input' => $inputs, 'sample_output' => $outputs,
                'sample_origin' => $form->all('sample_origin'),
            ]), $original)['samples'];
            $this->editor->save($problem, $uid, $original, $fields, true, $original['samplesEditable']);
            $this->em->flush();
            return ['fingerprint' => $files->snapshot($pid)['fingerprint'], 'version' => $jobs->status($pid, $uid)['version']];
        });
    }

    /** 保持题目锁定，只允许登录用户取回自己上次保存的源程序。每次下载都重查参赛状态。 */
    private function myPrograms(Request $request, Problem $problem, int $uid, ?string $lockReason,
                                XmuBuildJobs $jobs, ?int $cid): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || $user->getUserid() !== $uid || !$user->getEnabled()
            || !$this->isGranted('IS_AUTHENTICATED_FULLY') || ($user->getTeam() && !$user->getTeam()->getEnabled())) {
            throw $this->createAccessDeniedException();
        }
        $pid = $problem->getProbid();
        $paused = $this->practice->hasLiveContest()
            || $this->access->hasActiveVirtualParticipationForProblem($pid, $uid, $user->getTeamId());
        $programs = $paused ? [] : $jobs->programs($pid, $uid);
        $private = ['Cache-Control' => 'private, no-store'];
        if ($request->query->has('program')) {
            $file = $programs[$request->query->getString('program')] ?? throw $this->createNotFoundException();
            return new Response($file['code'], 200, $private + [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Content-Disposition' => "attachment; filename=\"problem-$pid-{$file['filename']}\"",
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }
        return $this->render('xmu/problemset/trial.html.twig', [
            'problem' => $problem, 'contestId' => $cid, 'lockReason' => $lockReason, 'paused' => $paused,
            'programs' => array_map(static fn(array $p) => ['name' => $p['name'], 'language' => $p['language']], $programs),
        ], new Response('', 200, $private));
    }

    #[IsGranted(new Expression("is_granted('ROLE_TEAM') or is_granted('ROLE_JURY')"))]
    #[Route('/team/p/{pid<\d+>}/manage', name: 'xmu_problemset_manage', methods: ['GET'])]
    public function manage(Request $request, int $pid): Response
    {
        $this->requireSoloUid($request);
        $this->checkOwnedEditable($request, $pid, true);
        $cid = $this->contestId($request, $pid);
        return $this->redirectToRoute('xmu_problemset_edit', ['pid' => $pid] + ($cid ? ['contest' => $cid] : []));
    }

    #[Route('/public/p/{pid<\d+>}/testdata', name: 'xmu_problemset_public_testdata', methods: ['GET'])]
    public function publicTestdata(int $pid): Response
    {
        if (!$this->isAdmin()) {
            throw $this->createAccessDeniedException('没有查看全部测试数据的权限。');
        }
        if (!$this->access->dataReleased($pid)) {
            throw $this->createNotFoundException();
        }
        return $this->renderTestdata($this->em->find(Problem::class, $pid) ?? throw $this->createNotFoundException(), false);
    }

    private function canManageProblemTestdata(Request $request, int $pid): bool
    {
        if ($this->isAdmin()) {
            return !$this->access->isDeleted($pid);
        }
        if (!$this->soloUid($request)) {
            return false;
        }
        try {
            [, $canEdit] = $this->checkOwnedEditable($request, $pid, false);
            return $canEdit;
        } catch (\Throwable) {
            return false;
        }
    }

    private function canViewReleasedTestdata(?User $user, int $pid, ?bool $released = null): bool
    {
        if (!$user instanceof User || !$user->getEnabled() || !$this->isGranted('IS_AUTHENTICATED_FULLY')) {
            return false;
        }
        if ($user->getTeam() !== null && !$user->getTeam()->getEnabled()) {
            return false;
        }
        if (!($released ?? $this->access->dataReleased($pid))) {
            return false;
        }
        return !$this->practice->hasLiveContest()
            && !$this->access->hasActiveVirtualParticipationForProblem($pid, $user->getUserid(), $user->getTeamId());
    }

    private function requireFullDataDownload(Request $request, int $pid): void
    {
        if (!$this->canManageProblemTestdata($request, $pid)) {
            throw $this->createAccessDeniedException('没有下载全部测试数据的权限。');
        }
    }

    private function requireSingleTestcaseDownload(Request $request, int $pid): void
    {
        if ($this->canManageProblemTestdata($request, $pid)) {
            return;
        }
        $user = $this->getUser();
        if (!$user instanceof User || !$user->getEnabled() || !$this->isGranted('IS_AUTHENTICATED_FULLY')) {
            throw $this->createAccessDeniedException('请先登录后再下载测试点数据。');
        }
        if (!$this->canViewReleasedTestdata($user, $pid)) {
            throw $this->createAccessDeniedException('没有下载该测试点数据的权限。');
        }
    }

    #[IsGranted(new Expression("is_granted('ROLE_TEAM') or is_granted('ROLE_JURY')"))]
    #[Route('/team/p/{pid<\d+>}/testdata', name: 'xmu_problemset_testdata', methods: ['GET', 'POST'])]
    public function testdata(Request $request, int $pid, XmuProblemArchive $archive): Response
    {
        $uid = $this->requireSoloUid($request);
        [$problem, $canEdit, , , $reason] = $this->checkOwnedEditable($request, $pid);
        if (!$canEdit) {
            if ($reason === null) {
                throw $this->createAccessDeniedException();
            }
            if ($request->request->getString('action') === 'preview') {
                return $this->json(['error' => $reason . '无法替换测试数据。'], 409, ['Cache-Control' => 'private, no-store']);
            }
            $this->addFlash('warning', $reason . '无法替换测试数据。');
            return $this->redirectToRoute('xmu_problemset_show', ['pid' => $pid]);
        }
        $cid = $this->contestId($request, $pid);

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid("problemset-testdata-$pid", (string)$request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $action = $request->request->getString('action');
            $private = ['Cache-Control' => 'private, no-store'];
            try {
                $revision = $request->request->getString('revision');
                $impact = $this->access->impact($pid, $this->isAdmin());
                if ($impact['locked']) {
                    throw new DomainException('关联比赛已锁定，不能修改测试数据。');
                }
                if (!hash_equals($this->dataRevision($pid, $impact), $revision)) {
                    throw new DomainException('题目、数据或关联比赛已变化，请刷新后重新核对。');
                }
                $ranks = $samples = $tests = [];
                if ($action === 'delete') {
                    if ($request->request->getString('confirmed') !== '1' || $request->files->count()) {
                        throw new DomainException('请勾选测试点并确认删除。');
                    }
                    $mode = 'delete';
                    $selected = $request->request->all('ranks');
                    if (!$selected || !array_is_list($selected) || count($selected) !== $request->request->getInt('delete_count')) {
                        throw new DomainException('所选测试点不完整，请重新勾选。');
                    }
                    foreach ($selected as $rank) {
                        if (!is_string($rank) || !preg_match('/^[1-9][0-9]*$/D', $rank)) {
                            throw new DomainException('测试点编号无效。');
                        }
                        $ranks[] = (int)$rank;
                    }
                } else {
                    [$mode, $samples, $tests, $digest] = $this->readTestdataUpload($request, $archive);
                    $session = $request->getSession();
                    $key = "xmu.testdata.$uid.$pid";
                    if ($action === 'preview') {
                        $before = $total = 0;
                        if ($mode === 'append') {
                            $archive->checkAppendCases($problem, $samples ?: $tests, (bool)$samples);
                            [$before, $total] = $this->db->fetchNumeric(
                                'SELECT COALESCE(SUM(sample), 0), COUNT(*) FROM testcase WHERE probid = ? AND deleted = 0', [$pid]
                            );
                        }
                        $this->editor->dataStatement($problem, $mode, $samples);
                        $confirmation = bin2hex(random_bytes(16));
                        $session->set($key, compact('revision', 'digest', 'confirmation'));
                        return $this->json(['samples' => $before + count($samples), 'tests' => $total - $before + count($tests),
                            'mode' => $mode, 'confirmation' => $confirmation], 200, $private);
                    }
                    $confirmation = $request->request->getString('confirmation');
                    if ($action !== '' || $confirmation === '' || $session->get($key) !== compact('revision', 'digest', 'confirmation')) {
                        throw new DomainException($mode === 'append' ? '请重新选择文件并确认追加。' : '请重新选择数据包并确认替换。');
                    }
                    $session->remove($key);
                }
                $contests = $this->access->contests($pid);
                $this->db->transactional(function () use ($request, $pid, $contests, $revision, $impact, $samples, $tests, $archive, $mode, $ranks) {
                    $this->access->lockForApply($pid, $contests, $impact['token']);
                    [$problem] = $this->checkOwnedEditable($request, $pid, true);
                    if (!hash_equals($this->dataRevision($pid, $impact), $revision)) {
                        throw new DomainException('题目或原数据已改变，请刷新后重新核对。');
                    }
                    if ($mode !== 'replace' || !XmuProblemArchive::linkedSamples($problem)) {
                        $statement = $this->editor->dataStatement($problem, $mode, $samples, $ranks);
                        if ($statement !== null) {
                            $problem->getProblemStatementContent()->setContent($statement);
                        }
                    }
                    match ($mode) {
                        'delete' => $archive->removeCases($problem, $ranks),
                        'append' => $archive->appendCases($problem, $samples ?: $tests, (bool)$samples),
                        'replace' => $archive->replacePairs($problem, $samples, $tests),
                    };
                });
                $message = match ($mode) {
                    'delete' => '已删除 ' . count($ranks) . ' 个测试点。',
                    'append' => $samples ? '已追加 ' . count($samples) . ' 组公开样例。' : '已追加 ' . count($tests) . ' 个正式点。',
                    'replace' => '测试数据已更新。',
                };
                $this->addFlash('success', $message . ($impact['hasSubmissions'] ? '请重新核对关联比赛的验题结果。' : ''));
                return $cid && $mode === 'replace'
                    ? $this->redirectToRoute('xmu_manage_edit', ['id' => $cid, '_fragment' => "problem-$pid"])
                    : $this->redirectToRoute('xmu_problemset_testdata', ['pid' => $pid] + ($cid ? ['contest' => $cid] : []));
            } catch (DomainException $e) {
                if ($action === 'preview') {
                    return $this->json(['error' => $e->getMessage()], 422, $private);
                }
                $this->addFlash('danger', $e->getMessage());
            }
        }

        return $this->renderTestdata($problem, true, $cid);
    }

    /** 兼容旧页面的单个 ZIP。多选超过 PHP 限制会截断文件列表，核对时和确认时都要检查。 */
    private function readTestdataUpload(Request $request, XmuProblemArchive $archive): array
    {
        $zip = $request->files->get('testdata_zip');
        if ($zip === null) {
            $files = $request->files->all('testdata_files');
            if (!$files || !array_is_list($files) || $request->request->getInt('file_count') !== count($files)) {
                throw new DomainException('上传文件不完整，请重新选择或分批追加。');
            }
            if (count($files) === 1 && $files[0] instanceof UploadedFile && strtolower($files[0]->getClientOriginalExtension()) === 'zip') {
                $zip = $files[0];
            } else {
                $kind = $request->request->getString('data_kind', 'secret');
                if (!in_array($kind, ['sample', 'secret'], true)) {
                    throw new DomainException('请选择正式点或公开样例。');
                }
                $pairs = $archive->readTestdataFiles($files);
                $names = array_map(static fn(UploadedFile $file) => $file->getClientOriginalName(), $files);
                $digest = hash('sha256', serialize(['append', $kind, $names, $pairs]));
                return ['append', $kind === 'sample' ? $pairs : [], $kind === 'secret' ? $pairs : [], $digest];
            }
        } elseif ($request->files->has('testdata_files')) {
            throw new DomainException('ZIP 数据包须单独上传。');
        }
        if (!$zip instanceof UploadedFile || !$zip->isValid()) {
            throw new DomainException('请选择有效的 ZIP 数据包。');
        }
        [$samples, $tests] = $archive->readTestdata($zip);
        return ['replace', $samples, $tests, hash_file('sha256', $zip->getPathname())];
    }

    private function dataRevision(int $pid, array $impact): string
    {
        return hash('sha256', $this->editor->revision($pid) . $impact['token']);
    }

    private function renderTestdata(Problem $problem, bool $canEdit, ?int $cid = null): Response
    {
        $impact = $canEdit ? $this->access->impact($problem->getProbid(), $this->isAdmin()) : null;
        $revision = $canEdit ? $this->dataRevision($problem->getProbid(), $impact) : null;
        [$tcRows, $totalSize] = $this->loadTestcases($problem->getProbid());
        return $this->render('xmu/problemset/testdata.html.twig', [
            'canEdit' => $canEdit,
            'contestId' => $cid, 'impact' => $impact,
            'problem' => $problem,
            'tcRows' => $tcRows,
            'revision' => $revision,
            'linkedSamples' => $canEdit && !$impact['locked'] && $this->editor->hasSampleTemplate($problem),
            'fileLimit' => XmuProblemArchive::uploadLimit(),
            'totalSize' => $totalSize,
        ], new Response('', 200, ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/team/p/{pid<\d+>}/testdata/download', name: 'xmu_problemset_testdata_download_zip_legacy', methods: ['GET'])]
    #[Route('/public/p/{pid<\d+>}/testdata/download', name: 'xmu_problemset_testdata_download_zip', methods: ['GET'])]
    public function testdataDownloadZip(Request $request, int $pid): Response
    {
        $this->requireFullDataDownload($request, $pid);

        return $this->db->transactional(function () use ($pid): Response {
            $size = $this->db->fetchOne(
                'SELECT SUM(OCTET_LENGTH(tc.input) + OCTET_LENGTH(tc.output))
                   FROM testcase t JOIN testcase_content tc USING (testcaseid)
                  WHERE t.probid = ? AND t.deleted = 0', [$pid]
            );
            if ($size === null) {
                throw $this->createNotFoundException();
            }
            $stream = $size > 32 * 1024 * 1024;
            $rows = $stream ? $this->largeTestcases($pid) : $this->db->fetchAllAssociative(
                'SELECT t.sample, tc.input, tc.output
                   FROM testcase t JOIN testcase_content tc USING (testcaseid)
                  WHERE t.probid = ? AND t.deleted = 0 ORDER BY t.ranknumber', [$pid]
            );
            return self::testcaseZip($pid, $rows, false, $stream);
        });
    }

    private function largeTestcases(int $pid): \Generator
    {
        $index = $this->db->fetchAllAssociative(
            'SELECT testcaseid, sample FROM testcase WHERE probid = ? AND deleted = 0 ORDER BY ranknumber', [$pid]
        );
        foreach ($index as $item) {
            $data = $this->db->fetchAssociative('SELECT input, output FROM testcase_content WHERE testcaseid = ?',
                [$item['testcaseid']]);
            if (!$data) {
                throw new \RuntimeException('测试数据不完整。');
            }
            yield $item + $data;
        }
    }

    #[Route('/team/p/{pid<\d+>}/testdata/download/{rank<\d+>}/{part<in|out>}', name: 'xmu_problemset_testdata_download_file_legacy', methods: ['GET'])]
    #[Route('/public/p/{pid<\d+>}/testdata/download/{rank<\d+>}/{part<in|out>}', name: 'xmu_problemset_testdata_download_file', methods: ['GET'])]
    public function testdataDownloadFile(Request $request, int $pid, int $rank, string $part): Response
    {
        $this->requireSingleTestcaseDownload($request, $pid);

        [$tcRows] = $this->loadTestcases($pid);
        $filename = null;
        foreach ($tcRows as $tc) {
            if ((int)$tc['ranknumber'] === $rank) {
                $filename = $part === 'in' ? $tc['in_name'] : $tc['out_name'];
                break;
            }
        }
        if ($filename === null) {
            throw $this->createNotFoundException();
        }
        $col = $part === 'in' ? 'tc.input' : 'tc.output';
        $bytes = $this->db->fetchOne(
            "SELECT {$col} FROM testcase t JOIN testcase_content tc ON tc.testcaseid = t.testcaseid
              WHERE t.probid = ? AND t.deleted = 0 AND t.ranknumber = ?",
            [$pid, $rank]
        );
        if ($bytes === false) {
            throw $this->createNotFoundException();
        }
        return new Response((string)$bytes, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    #[IsGranted(new Expression("is_granted('ROLE_TEAM') or is_granted('ROLE_JURY')"))]
    #[Route('/team/p/{pid<\d+>}/delete', name: 'xmu_problemset_delete', methods: ['POST'])]
    public function delete(Request $request, int $pid): Response
    {
        $uid = $this->requireSoloUid($request);
        if ($request->request->getString('confirm') !== 'yes'
            || !$this->isCsrfTokenValid("problemset-delete-$pid", $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $this->db->transactional(function () use ($request, $pid, $uid) {
            [$problem, , $canDelete, , , $removeOnly] = $this->checkOwnedEditable($request, $pid, true);
            if (!$canDelete) {
                throw new ConflictHttpException('无权删除已关联比赛或提交的题目。');
            }
            if ($request->request->getString('mode') !== ($removeOnly ? 'remove' : 'delete')) {
                throw new ConflictHttpException('题目关联已变化，请刷新后重新确认。');
            }
            if ($removeOnly) {
                $this->db->insert('xmu_problem_deleted', ['probid' => $pid, 'deleted_by' => $uid]);
                return;
            }
            $this->em->remove($problem);
            $this->em->flush();
        });
        $this->addFlash('success', '已从题库删除。');
        return $this->redirectToRoute('xmu_problemset_library');
    }
}
