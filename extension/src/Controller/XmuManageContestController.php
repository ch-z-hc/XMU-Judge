<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\{Contest, ContestProblem, Problem};
use App\Form\Type\{ContestType, ProblemUploadType};
use App\Service\{XmuContestCheck, XmuContestDraft, XmuContestFormat, XmuPractice, XmuProblemAccess, XmuProblemArchive, XmuProblemEditor};
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\{InputBag, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/team/manage/contests', name: 'xmu_manage_')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class XmuManageContestController extends AbstractController
{
    private const DEFAULT_HOURS = 5;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly XmuContestCheck $check,
        private readonly XmuContestDraft $drafts,
        private readonly XmuProblemAccess $access,
        private readonly XmuProblemEditor $editor,
    ) {}

    private function isAdmin(): bool
    {
        return $this->isGranted('ROLE_ADMIN') || $this->isGranted('ROLE_JURY');
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $this->drafts->author();
        return $this->redirectToRoute('xmu_contests');
    }

    #[Route('/example.zip', name: 'example', methods: ['GET'])]
    public function example(Request $request): Response
    {
        $user = $request->attributes->get('xmu');
        if (!$this->isAdmin() && ($user['category'] ?? null) !== 'xmu-solo') {
            throw $this->createAccessDeniedException('没有访问权限。');
        }
        return $this->file(dirname(__DIR__, 2) . '/resources/xmu-example.zip', 'A.zip');
    }

    /** @return array<int, array{sample:int, total:int}> */
    private function testcaseStats(Contest $contest): array
    {
        $pids = [];
        foreach ($contest->getProblems() as $entry) {
            $pids[] = $entry->getProblem()->getProbid();
        }
        if (!$pids) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($pids), '?'));
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT probid, COUNT(*) AS total, SUM(CASE WHEN sample = 1 THEN 1 ELSE 0 END) AS sample_cnt
               FROM testcase WHERE deleted = 0 AND probid IN ($placeholders) GROUP BY probid",
            $pids
        );
        $stats = [];
        foreach ($rows as $r) {
            $stats[(int)$r['probid']] = [
                'sample' => (int)$r['sample_cnt'],
                'total' => (int)$r['total'],
            ];
        }
        return $stats;
    }

    /** 已移除的题目仅在原场次保留。新增关联前锁定题目并重查。 */
    private function problemChoices(array $ids, array $existing = [], bool $lock = false): array
    {
        if (!$ids) {
            return [];
        }
        return $this->em->getConnection()->fetchAllAssociative(
            'SELECT p.probid, p.name, d.probid IS NOT NULL AS removed,
                    EXISTS (SELECT 1 FROM contestproblem cp WHERE cp.probid = p.probid) AS assigned
               FROM problem p LEFT JOIN xmu_problem_deleted d ON d.probid = p.probid
              WHERE p.probid IN (?) AND (d.probid IS NULL OR p.probid IN (?))
              ORDER BY p.probid' . ($lock ? ' FOR UPDATE' : ''),
            [$ids, $existing], [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER]
        );
    }

    /** @return list<array{probid:int, name:string, private:bool}> */
    private function pickableProblems(int $uid, Contest $contest, XmuPractice $practice): array
    {
        $inContest = [];
        foreach ($contest->getProblems() as $cp) {
            $inContest[$cp->getProbid()] = true;
        }
        $db = $this->em->getConnection();
        $mineIds = array_map('intval', $db->fetchFirstColumn('SELECT probid FROM xmu_problem_author WHERE userid = ?', [$uid]));
        $publicIds = [];
        foreach ($practice->archiveProblems($practice->archive()) as $entries) {
            foreach ($entries as $pid => $_) {
                $publicIds[$pid] = true;
            }
        }
        $allIds = array_values(array_unique(array_merge($mineIds, array_keys($publicIds))));
        $allIds = array_values(array_filter($allIds, static fn(int $p) => !isset($inContest[$p])));
        $rows = array_reverse($this->problemChoices($allIds));
        $mineSet = array_flip($mineIds);
        $mine = [];
        $pub = [];
        foreach ($rows as $r) {
            $pid = (int)$r['probid'];
            $item = ['probid' => $pid, 'name' => (string)$r['name'], 'private' => !$r['assigned']];
            if (isset($mineSet[$pid])) {
                $mine[] = $item;
            } else {
                $pub[] = $item;
            }
        }
        return array_merge($mine, $pub);
    }

    /** @return list<array{probid:int, name:string, private:bool, removed:bool}> */
    private function selectableProblems(int $uid, ?Contest $contest, XmuPractice $practice): array
    {
        $db = $this->em->getConnection();
        $inContestIds = [];
        if ($contest !== null) {
            foreach ($contest->getProblems() as $cp) {
                $inContestIds[] = $cp->getProbid();
            }
        }
        $mineIds = array_map('intval', $db->fetchFirstColumn('SELECT probid FROM xmu_problem_author WHERE userid = ?', [$uid]));
        $publicIds = [];
        foreach ($practice->archiveProblems($practice->archive()) as $entries) {
            foreach ($entries as $pid => $_) {
                $publicIds[$pid] = true;
            }
        }
        $allIds = array_values(array_unique(array_merge($inContestIds, $mineIds, array_keys($publicIds))));
        if ($this->isAdmin()) {
            $allIds = array_values(array_unique(array_merge($allIds, array_map('intval', $db->fetchFirstColumn('SELECT probid FROM problem')))));
        }
        $result = [];
        foreach ($this->problemChoices($allIds, $inContestIds) as $r) {
            $pid = (int)$r['probid'];
            $result[] = ['probid' => $pid, 'name' => (string)$r['name'],
                'private' => !$r['assigned'], 'removed' => (bool)$r['removed']];
        }
        return $result;
    }

    /**
     * @param list<int> $ordered
     * @param array<int, string> $savedLabels
     */
    private function syncContestProblems(Contest $contest, array $ordered, array $savedLabels, int $uid, XmuPractice $practice): void
    {
        $allowed = [];
        foreach ($this->selectableProblems($uid, $contest, $practice) as $item) {
            $allowed[$item['probid']] = true;
        }
        $added = array_values(array_diff($ordered, array_keys($savedLabels)));
        if (array_diff_key(array_flip($ordered), $allowed) || count($this->problemChoices($added, lock: true)) !== count($added)) {
            throw new DomainException('有题目已不可用，请重新选择后再保存。');
        }
        $db = $this->em->getConnection();
        $cid = $contest->getCid();
        $existing = [];
        foreach ($contest->getProblems() as $cp) {
            $existing[$cp->getProbid()] = $cp;
        }
        foreach ($existing as $pid => $cp) {
            if (!in_array($pid, $ordered, true)) {
                $this->drafts->detach($cp);
            }
        }
        $this->em->flush();

        // 仅在末尾追加时，不重写原有题号与颜色。重排时先释放旧题号，避免唯一键冲突。
        $append = array_slice($ordered, 0, count($savedLabels)) === array_keys($savedLabels);
        if (!$append) {
            foreach ($ordered as $idx => $pid) {
                if (isset($existing[$pid])) {
                    $db->executeStatement('UPDATE contestproblem SET shortname = ? WHERE cid = ? AND probid = ?', ['__t' . $idx . '_' . $pid, $cid, $pid]);
                }
            }
        }
        $label = $append && $savedLabels ? end($savedLabels) : '';
        foreach ($ordered as $idx => $pid) {
            if ($append && isset($existing[$pid])) {
                continue;
            }
            [$label, $color] = XmuContestDraft::defaults($idx, $label);
            if (isset($existing[$pid])) {
                $db->executeStatement('UPDATE contestproblem SET shortname = ?, color = ? WHERE cid = ? AND probid = ?', [$label, $color, $cid, $pid]);
            } else {
                $problem = $this->em->find(Problem::class, $pid);
                if ($problem) {
                    $cp = (new ContestProblem())
                        ->setContest($contest)
                        ->setProblem($problem)
                        ->setShortname($label)
                        ->setColor($color)
                        ->setAllowSubmit(true)
                        ->setAllowJudge(true);
                    $this->em->persist($cp);
                }
            }
        }
        $this->em->flush();
    }

    #[Route('/{id<\d+>}', name: 'show', methods: ['GET'])]
    public function show(int $id): Response
    {
        [$contest, $editable] = $this->drafts->find($id);
        if ($editable) {
            return $this->redirectToRoute('xmu_manage_edit', ['id' => $id]);
        }
        if ($contest->getEnabled()) {
            return $contest->getFreezeData()->stopped()
                ? $this->redirectToRoute('xmu_after_view', ['cid' => $id])
                : $this->redirectToRoute('team_problems', ['cid' => $id]);
        }
        return $this->redirectToRoute('jury_contest', ['contestId' => $id]);
    }

    #[Route('/{id<\d+>}/problems/attach', name: 'problem_attach', methods: ['POST'])]
    public function attachProblem(Request $request, int $id, XmuPractice $practice): Response
    {
        if (!$this->isCsrfTokenValid("contest-attach-$id", (string)$request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $uid = $this->drafts->author();
        $pid = $request->request->getInt('probid');
        $label = trim((string)$request->request->get('shortname', ''));
        $db = $this->em->getConnection();
        try {
            $db->transactional(function () use ($id, $uid, $pid, $label, $practice) {
                $contest = $this->drafts->requireEditable($id);
                $allowed = [];
                foreach ($this->pickableProblems($uid, $contest, $practice) as $item) {
                    $allowed[$item['probid']] = true;
                }
                if ($pid <= 0 || !isset($allowed[$pid]) || !$this->problemChoices([$pid], lock: true)) {
                    throw new DomainException('请选择有效的题库题目。');
                }
                $problem = $this->em->find(Problem::class, $pid);
                if (!$problem) {
                    throw new DomainException('题目不存在。');
                }
                $this->drafts->attach($contest, $problem, $label);
            });
            $this->addFlash('success', '已从题库添加题目到本场比赛。');
        } catch (DomainException $e) {
            $this->addFlash('danger', $e->getMessage());
        }
        return $this->redirectToRoute('xmu_manage_show', ['id' => $id]);
    }

    #[Route('/{id<\d+>}/problems/new', name: 'problem_new', methods: ['GET'])]
    public function newProblem(Request $request, int $id): Response
    {
        $contest = $this->drafts->requireEditable($id);
        if ($request->query->get('mode') !== 'zip') {
            return $this->redirectToRoute('xmu_problemset_new', ['contest' => $id]);
        }
        $form = $this->createForm(ProblemUploadType::class);
        $form->remove('contest');
        return $this->render('xmu/manage/problem_new.html.twig', [
            'contest' => $contest,
            'importForm' => $form->createView(),
        ]);
    }

    private function freeze(Contest $contest, DateTimeImmutable $start, DateTimeImmutable $end): void
    {
        // 短于 1 小时的比赛从开赛起封榜。赛后立即解冻，滚榜只影响榜单展示。
        $contest->setFreezetimeString(max($start, $end->modify('-1 hour'))->format(DATE_ATOM))
            ->setUnfreezetimeString($end->format(DATE_ATOM));
    }

    private function publish(Contest $contest, Request $request): bool
    {
        $db = $this->em->getConnection();
        $cid = $contest->getCid();
        $check = $this->check->inspect($contest);
        if (!$check['rows'] || $contest->getStarttime(false) <= time()) {
            $this->addFlash('danger', '未发布。请至少添加一道题，并将开赛时间设在当前时间之后。');
            return false;
        }
        if ($check['errors']) {
            $this->addFlash('danger', '未发布。' . $check['errors'][0]);
            return false;
        }
        if (!hash_equals($check['fingerprint'], $request->request->getString('inspection'))) {
            $this->addFlash('warning', '题目或验题结果已更新，未发布。请核对最新检查结果。');
            return false;
        }
        if ($check['review'] && $check['token'] === null) {
            $this->addFlash('warning', '积分赛不能跳过赛前检查，请先处理待核对项。');
            return false;
        }
        if ($check['token'] !== null && !hash_equals($check['token'], (string)$request->request->get('reviewed'))) {
            $this->addFlash('warning', '未发布。请先核对本场训练赛的待处理项。');
            return false;
        }
        if ($contest->getFreezetime() === null) {
            $start = new DateTimeImmutable($contest->getStarttimeString());
            $this->freeze($contest, $start, $start->setTimestamp((int)$contest->getEndtime()));
        }
        $contest->setEnabled(true);
        $this->em->flush();
        $db->executeStatement('UPDATE xmu_contest_author SET published_at = NOW() WHERE cid = ?', [$cid]);
        $this->addFlash('success', '比赛已发布到公开列表。');
        return true;
    }

    /** 仅允许继续办理属于这份草稿的操作，避免把浏览器传入的任意地址当成跳转目标。 */
    private function afterSave(Contest $contest, string $next): Response
    {
        $cid = $contest->getCid();
        $back = ['id' => $cid];
        if ($next === 'new') {
            return $this->redirectToRoute('xmu_problemset_new', ['contest' => $cid]);
        }
        if ($next === 'zip') {
            return $this->redirectToRoute('xmu_manage_problem_new', $back + ['mode' => 'zip']);
        }
        if ($next === 'list') {
            return $this->redirectToRoute('xmu_contests');
        }
        if (preg_match('/^(trial|lint|testdata|edit|verify|show|refresh)-([0-9]+)$/D', $next, $m)
            && $this->drafts->includes($cid, (int)$m[2])) {
            $pid = (int)$m[2];
            if ($this->access->isDeleted($pid)) {
                return $this->redirectToRoute('xmu_manage_preview', ['id' => $cid, 'pid' => $pid]);
            }
            $params = ['pid' => $pid, 'contest' => $cid];
            if (in_array($m[1], ['trial', 'lint'], true) && !$this->access->canRun($pid, $this->drafts->author())) {
                return $this->redirectToRoute('xmu_problemset_show', $params);
            }
            if ($m[1] === 'verify' && $this->isGranted('ROLE_ADMIN')) {
                return $this->redirectToRoute('jury_problem_edit', [
                    'probId' => $pid, 'contest' => $cid, '_fragment' => 'xmu-verify',
                ]);
            }
            if ($m[1] === 'lint') {
                return $this->redirectToRoute('xmu_problemset_trial', $params + ['_fragment' => 'trial-issues']);
            }
            if (in_array($m[1], ['trial', 'testdata', 'edit', 'show'], true)) {
                return $this->redirectToRoute('xmu_problemset_' . $m[1], $params);
            }
            $back['_fragment'] = 'problem-' . $pid;
        }
        return $this->redirectToRoute('xmu_manage_edit', $back);
    }

    #[Route('/add', name: 'add', methods: ['GET', 'POST'])]
    #[Route('/{id<\d+>}/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, XmuPractice $practice, ?int $id = null): Response
    {
        $uid = $this->drafts->author();
        $db = $this->em->getConnection();
        try {
            return $db->transactional(function () use ($request, $practice, $uid, $id, $db) {
                $zone = new DateTimeZone('Asia/Shanghai');
                $now = new DateTimeImmutable('now', $zone);
                if ($id) {
                    $contest = $this->drafts->requireEditable($id, $request->isMethod('POST'));
                } else {
                    $key = 'xmu-' . bin2hex(random_bytes(10));
                    $contest = (new Contest())->setEnabled(false)->setOpenToAllTeams(false)
                        ->setExternalid($key)->setShortname($key)
                        ->setActivatetimeString($now->format(DATE_ATOM))
                        ->setStarttimeString($now->modify('+1 hour')->format(DATE_ATOM));
                    // 语言列表留空时，DOMjudge 会沿用全站开放的语言。
                }

                $savedLabels = $id ? $this->drafts->labels($contest) : [];
                $savedPids = array_keys($savedLabels);
                $version = $id ? $this->drafts->version($id) : '';
                $conflict = false;
                // 沿用 Jury 的类型、组别和原生校验。未授权的字段不参与映射，额外提交会触发表单错误。
                $form = $this->createForm(ContestType::class, $contest);
                foreach (array_diff(array_keys($form->all()), ['name', 'teamCategories', 'xmuFormat', 'starttimeString', 'save']) as $key) {
                    $form->remove($key);
                }
                $form->add('duration', NumberType::class, [
                    'label' => 'Duration (h)', 'html5' => true, 'mapped' => false,
                    'data' => $id ? round(($contest->getEndtime() - $contest->getStarttime(false)) / 3600, 4) : self::DEFAULT_HOURS,
                    'invalid_message' => '请按小时填写时长。',
                    'attr' => ['min' => 0, 'step' => 'any'],
                ]);
                $format = 'Y-m-d\TH:i';
                $start = (new DateTimeImmutable($contest->getStarttimeString()))->setTimezone($zone)->format($format);
                if ($request->isMethod('POST')) {
                    $data = $request->request->all($form->getName());
                    $start = is_string($data['starttimeString'] ?? null) ? $data['starttimeString'] : '';
                    $date = str_contains($start, "\0") ? false : DateTimeImmutable::createFromFormat('!' . $format, $start, $zone);
                    $validDate = $date && $date->format($format) === $start && $date->format('Y') <= 2100 && $date > $now;
                    $minutes = is_numeric($data['duration'] ?? null) ? round((float)$data['duration'] * 60) : 0;
                    $validDuration = $minutes >= 1 && $minutes <= (strtotime('2101-01-01 Asia/Shanghai') - ($date ?: $now)->getTimestamp()) / 60;
                    $from = $validDate ? $date : $now;
                    $end = $from->modify('+' . ($validDuration ? (int)$minutes : 60) . ' minutes');
                    $data['starttimeString'] = $from->format(DATE_ATOM);
                    $this->freeze($contest, $from, $end);
                    $contest->setEndtimeString($end->format(DATE_ATOM))
                        ->setDeactivatetimeString($end->modify('+1 hour')->format(DATE_ATOM));
                    $form->submit($data);
                    if (!$validDate) {
                        $form->get('starttimeString')->addError(new FormError('请选择晚于现在的开赛时间。'));
                    }
                    if (!$validDuration) {
                        $form->get('duration')->addError(new FormError('请输入有效时长，至少 1 分钟。'));
                    }
                    if (mb_strlen($contest->getName()) > 120 || preg_match('/[\x00-\x1f<>]/', $contest->getName())) {
                        $form->get('name')->addError(new FormError('比赛名称最多 120 个字符，不能包含尖括号或换行。'));
                    }
                    // 保留旧页输入供比对，不把最新版本号交给旧表单继续提交。
                    $conflict = $id && !hash_equals($version, $request->request->getString('draft_version'));
                    if (!$conflict && $form->isValid()) {
                        $this->em->persist($contest);
                        $this->em->flush();
                        if (!$id) {
                            $db->insert('xmu_contest_author', ['userid' => $uid, 'cid' => $contest->getCid()]);
                        }
                        if ($form->has('xmuFormat')) {
                            (new XmuContestFormat($db))->set($contest->getCid(), (string)$form->get('xmuFormat')->getData());
                        }
                        $selectedIds = array_values(array_unique(array_map('intval', $request->request->all('problems'))));
                        // 仅修改比赛设置或发布时，保留评委设定的题号和气球颜色。
                        if ($selectedIds !== $savedPids) {
                            $this->syncContestProblems($contest, $selectedIds, $savedLabels, $uid, $practice);
                        }

                        // 设置页只保存。发布入口只接受核对过的已保存版本。
                        $next = $request->request->getString('continue');
                        if ($next === '' || $next === 'check') {
                            $this->addFlash('success', $id ? '比赛设置已保存。' : '草稿比赛已创建。');
                        }
                        return $this->afterSave($contest, $next);
                    }
                }
                if ($id && $form->isSubmitted()) {
                    $this->em->refresh($contest);
                }
                $selectedPids = $request->isMethod('POST')
                    ? array_map('intval', $request->request->all('problems')) : $savedPids;
                $differences = [];
                if ($conflict) {
                    $savedStart = (new DateTimeImmutable($contest->getStarttimeString()))->setTimezone($zone);
                    $category = $contest->getTeamCategories()->first();
                    $differences = array_keys(array_filter([
                        '名称' => $form->get('name')->getViewData() !== $contest->getName(),
                        '组别' => !$category || (int)$form->get('teamCategories')->getViewData() !== $category->getCategoryid(),
                        '开赛时间' => $start !== $savedStart->format($format),
                        '时长' => $minutes !== round(($contest->getEndtime() - $contest->getStarttime(false)) / 60),
                        '题单' => $selectedPids !== $savedPids,
                    ]));
                }
                $choices = $this->selectableProblems($uid, $id ? $contest : null, $practice);
                $positions = array_flip($selectedPids);
                usort($choices, static fn(array $a, array $b) =>
                    ($positions[$a['probid']] ?? PHP_INT_MAX) <=> ($positions[$b['probid']] ?? PHP_INT_MAX));
                $check = $id ? $this->check->inspect($contest) : null;
                $rows = array_column($check['rows'] ?? [], null, 'pid');
                foreach ($choices as $choice) {
                    if ($choice['removed'] && isset($rows[$choice['probid']])) {
                        $rows[$choice['probid']]['removed'] = true;
                    }
                }
                $trials = $id ? $db->fetchAllKeyValue(
                    'SELECT probid, COUNT(*) FROM submission WHERE cid = ? GROUP BY probid', [$id]
                ) : [];
                return $this->render('xmu/manage/settings.html.twig', [
                    'form' => $form->createView(),
                    'start' => $start,
                    'id' => $id,
                    'contest' => $id ? $contest : null,
                    'version' => $conflict ? '' : $version,
                    'conflict' => $conflict,
                    'differences' => $differences,
                    'unsaved' => $form->isSubmitted(),
                    'check' => $check,
                    'rows' => $rows,
                    'trials' => $trials,
                    'trialCount' => array_sum($trials),
                    'allProblems' => $choices,
                    'savedLabels' => $savedLabels,
                    'selectedPids' => $selectedPids,
                ]);
            });
        } catch (DomainException $e) {
            $this->addFlash('danger', $e->getMessage());
            return $id ? $this->redirectToRoute('xmu_manage_edit', ['id' => $id]) : $this->redirectToRoute('xmu_manage_add');
        } catch (UniqueConstraintViolationException) {
            $this->addFlash('danger', '比赛标识冲突，请重新保存。');
            return $this->redirectToRoute('xmu_contests');
        }
    }

    #[Route('/{id<\d+>}/import', name: 'import', methods: ['GET', 'POST'])]
    public function import(Request $request, int $id, XmuProblemArchive $archive): Response
    {
        $db = $this->em->getConnection();
        if ($request->isMethod('GET')) {
            $this->drafts->requireEditable($id);
            return $this->redirectToRoute('xmu_manage_problem_new', ['id' => $id, 'mode' => 'zip']);
        }
        $uid = $this->drafts->author();
        $form = $this->createForm(ProblemUploadType::class);
        $form->remove('contest');
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $labelOverride = trim((string)$request->request->get('shortname', ''));
                [$pid, $samples, $tests] = $db->transactional(function () use ($id, $uid, $form, $archive, $labelOverride, $db) {
                    $contest = $this->drafts->requireEditable($id);
                    // 自动编号时忽略题包内置的 A，兼容旧表单显式指定的题号。
                    $label = $labelOverride;
                    if ($label === '') {
                        $labels = $this->drafts->labels($contest);
                        [$label] = XmuContestDraft::defaults(count($labels), $labels ? end($labels) : '');
                    }
                    $p = $archive->import($form->get('archive')->getData(), $contest, $label, $uid);
                    $db->executeStatement('INSERT IGNORE INTO xmu_problem_author (probid, userid) VALUES (?, ?)', [$p->getProbid(), $uid]);
                    $counts = $db->fetchNumeric(
                        'SELECT SUM(sample = 1), SUM(sample = 0) FROM testcase WHERE probid = ? AND deleted = 0',
                        [$p->getProbid()]
                    );
                    return [$p->getProbid(), ...$counts];
                });
                $this->addFlash('success', "已加入题目，样例 $samples 组，正式点 $tests 个。此入口不导入程序，本场验题入队 0 份。");
                return $this->redirectToRoute('xmu_manage_edit', ['id' => $id, '_fragment' => 'problem-' . $pid]);
            } catch (DomainException $e) {
                $this->addFlash('danger', $e->getMessage());
            }
        } else {
            $errors = [];
            foreach ($form->getErrors(true) as $err) {
                $errors[] = $err->getMessage();
            }
            $this->addFlash('danger', $errors ? implode('；', $errors) : '请选择有效的 ZIP 题包后重新导入。');
        }
        return $this->redirectToRoute('xmu_manage_problem_new', ['id' => $id, 'mode' => 'zip']);
    }

    // 兼容已打开的旧版在线建题表单。后续操作统一使用题库编辑器。
    #[Route('/{id<\d+>}/problems/create', name: 'problem_create', methods: ['POST'])]
    public function createProblem(Request $request, int $id, XmuProblemArchive $archive): Response
    {
        if (!$this->isCsrfTokenValid("contest-create-$id", (string)$request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $db = $this->em->getConnection();
        try {
            $inputs = $request->request->all('case_in');
            $outputs = $request->request->all('case_out');
            $sampleFlags = $request->request->all('case_sample');
            $cases = [];
            $n = max(count($inputs), count($outputs));
            for ($i = 0; $i < $n; ++$i) {
                $cases[] = [
                    'input' => is_string($inputs[$i] ?? null) ? $inputs[$i] : '',
                    'output' => is_string($outputs[$i] ?? null) ? $outputs[$i] : '',
                    'sample' => in_array((string)$i, array_map('strval', $sampleFlags), true),
                ];
            }
            $spec = [
                'shortname' => (string)$request->request->get('shortname', ''),
                'name' => (string)$request->request->get('name', ''),
                'timelimit' => (string)$request->request->get('timelimit', '1'),
                'memlimit' => (string)$request->request->get('memlimit', '256'),
                'color' => (string)$request->request->get('color', XmuContestDraft::DEFAULT_COLOR),
                'statement' => (string)$request->request->get('statement', ''),
                'cases' => $cases,
            ];
            $testdataZip = $request->files->get('testdata_zip');
            $uid = $this->drafts->author();
            $db->transactional(function () use ($id, $uid, $spec, $testdataZip, $archive, $db) {
                $contest = $this->drafts->requireEditable($id);
                $p = $archive->createOnline($contest, $spec, $testdataZip instanceof UploadedFile ? $testdataZip : null, $uid);
                $db->executeStatement('INSERT IGNORE INTO xmu_problem_author (probid, userid) VALUES (?, ?)', [$p->getProbid(), $uid]);
            });
            $this->addFlash('success', '题目已添加到本场比赛。');
            return $this->redirectToRoute('xmu_manage_show', ['id' => $id]);
        } catch (DomainException $e) {
            $this->addFlash('danger', $e->getMessage());
            return $this->redirectToRoute('xmu_problemset_new', ['contest' => $id]);
        }
    }

    private function problem(Contest $contest, int $pid): ContestProblem
    {
        foreach ($contest->getProblems() as $entry) {
            if ($entry->getProblem()->getProbid() === $pid) {
                return $entry;
            }
        }
        throw $this->createNotFoundException();
    }

    private function usesProblemsetEditor(Problem $problem): bool
    {
        return $problem->getTypes() === [Problem::TYPE_PASS_FAIL]
            && !$problem->getRunExecutable() && !$problem->getCompareExecutable() && !$problem->getSpecialCompareArgs()
            && XmuProblemArchive::linkedSamples($problem);
    }

    private function problemRestriction(int $pid, int $uid, array $impact): ?string
    {
        [, , $canApply, $reason] = $this->access->permissions($pid, $uid, $this->isAdmin());
        if (!$canApply || $impact['locked']) {
            return $reason ?? '题目只读。';
        }
        return $impact['count'] === 1 ? null : '本题关联了多场比赛。';
    }

    private function updateLegacyProblem(Problem $problem, InputBag $form): void
    {
        if ($this->usesProblemsetEditor($problem)) {
            throw new DomainException('请在题库编辑器中修改题面和公开样例。');
        }
        $name = trim($form->getString('name'));
        if ($name === '' || mb_strlen($name) > 120 || !mb_check_encoding($name, 'UTF-8') || preg_match('/[\x00-\x1f<>]/', $name)) {
            throw new DomainException('请填写有效的题目标题（最多 120 个字符）。');
        }
        $seconds = $form->getString('timelimit');
        $memory = filter_var($form->getString('memlimit'), FILTER_VALIDATE_INT);
        if (!is_numeric($seconds) || $seconds < 0.01 || $seconds > 60 || $memory < 1 || $memory > 2048) {
            throw new DomainException('请检查时间限制（0.01-60 s）和内存限制（1-2048 MiB）。');
        }
        if ($form->getBoolean('update_statement')) {
            $plainText = $form->getString('statement_format') === 'txt';
            $original = $plainText && $problem->getProblemstatementType() === 'txt'
                ? $problem->getProblemstatement() : null;
            XmuProblemArchive::updateStatement($problem, $form->getString('statement_text'), $plainText, $original);
        }
        $problem->setName($name)->setTimelimit((float)$seconds);
        if ($this->editor->memory($problem) !== $memory) {
            $problem->setMemlimit($memory * 1024);
        }
    }

    private function entryRevision(ContestProblem $entry): string
    {
        return hash('sha256', serialize([$entry->getCid(), $entry->getShortname(), $entry->getColor(),
            $this->editor->revision($entry->getProbid())]));
    }

    #[Route('/{id<\d+>}/problems/{pid<\d+>}/edit', name: 'problem_edit', methods: ['GET', 'POST'])]
    public function editProblem(Request $request, int $id, int $pid): Response
    {
        $db = $this->em->getConnection();
        $uid = $this->drafts->author();
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid("contest-edit-$id-$pid", (string)$request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            try {
                $contests = $this->access->contests($pid);
                if (!in_array($id, $contests, true)) {
                    throw $this->createNotFoundException();
                }
                $db->transactional(function () use ($request, $id, $pid, $uid, $contests) {
                    $form = $request->request;
                    $this->access->lockForApply($pid, $contests, $form->getString('impact'));
                    $contest = $this->drafts->requireEditable($id);
                    $entry = $this->problem($contest, $pid);
                    $problem = $entry->getProblem();
                    if (!hash_equals($this->entryRevision($entry), $form->getString('revision'))) {
                        throw new DomainException('题号、颜色、题目或数据已变化，请重新核对。');
                    }
                    if ($request->files->count() || $form->has('case_in') || $form->has('case_out')) {
                        throw new DomainException('请在测试数据页修改数据。');
                    }

                    $shortname = trim($form->getString('shortname'));
                    if (!preg_match('/\A[A-Za-z0-9_-]{1,16}\z/', $shortname)) {
                        throw new DomainException('题号须为 1-16 位字母、数字、下划线或连字符。');
                    }
                    foreach ($contest->getProblems() as $other) {
                        if ($other->getProbid() !== $pid && strtoupper($other->getShortname()) === strtoupper($shortname)) {
                            throw new DomainException("题号 {$shortname} 已被本场其他题目占用。");
                        }
                    }

                    $color = trim($form->getString('color')) ?: XmuContestDraft::DEFAULT_COLOR;
                    if (!preg_match('/^#[a-f0-9]{6}$/iD', $color)) {
                        throw new DomainException('请检查气球颜色。');
                    }

                    if (array_intersect($form->keys(), ['name', 'timelimit', 'memlimit', 'update_statement', 'statement_text'])) {
                        $restriction = $this->problemRestriction($pid, $uid, $this->access->impact($pid, false));
                        if ($restriction !== null) {
                            throw new DomainException($restriction . '仅可修改本场题号和气球颜色。');
                        }
                        $this->updateLegacyProblem($problem, $form);
                    }
                    $entry->setShortname($shortname)->setColor($color);
                    $this->em->flush();
                });
                $this->addFlash('success', '题目设置已保存。');
                return $this->redirectToRoute('xmu_manage_show', ['id' => $id]);
            } catch (DomainException $e) {
                $this->addFlash('danger', $e->getMessage());
            }
        }

        $contest = $this->drafts->requireEditable($id);
        $entry = $this->problem($contest, $pid);
        $problem = $entry->getProblem();
        $impact = $this->access->impact($pid, false);
        $restriction = $this->problemRestriction($pid, $uid, $impact);
        if ($restriction === null && $this->usesProblemsetEditor($problem)) {
            return $this->redirectToRoute('xmu_problemset_edit', ['pid' => $pid, 'contest' => $id]);
        }
        $rawType = strtolower((string)$problem->getProblemstatementType());
        $editableText = null;
        if ($rawType === 'txt') {
            $editableText = (string)($problem->getProblemstatement() ?? '');
        }
        $tcRows = $db->fetchAllAssociative(
            'SELECT t.ranknumber, t.sample, t.description,
                    OCTET_LENGTH(tc.input) AS in_size, OCTET_LENGTH(tc.output) AS out_size
               FROM testcase t LEFT JOIN testcase_content tc ON tc.testcaseid = t.testcaseid
              WHERE t.probid = ? AND t.deleted = 0 ORDER BY t.ranknumber ASC',
            [$pid]
        );

        return $this->render('xmu/manage/problem_edit.html.twig', [
            'contest' => $contest,
            'editable' => true,
            'manageTab' => 'problems',
            'entry' => $entry,
            'problem' => $problem,
            'impact' => $impact['token'],
            'revision' => $this->entryRevision($entry),
            'removed' => $this->access->isDeleted($pid),
            'restriction' => $restriction,
            'memLimitMb' => $this->editor->memory($problem),
            'rawType' => $rawType,
            'editableText' => $editableText,
            'tcRows' => $tcRows,
        ]);
    }

    #[Route('/{id<\d+>}/problems/{pid<\d+>}/move', name: 'problem_move', methods: ['POST'])]
    public function moveProblem(Request $request, int $id, int $pid): Response
    {
        if (!$this->isCsrfTokenValid("contest-move-$id-$pid", (string)$request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $dir = (string)$request->request->get('dir', '');
        if (!in_array($dir, ['up', 'down'], true)) {
            return $this->redirectToRoute('xmu_manage_show', ['id' => $id]);
        }
        $db = $this->em->getConnection();
        $db->transactional(function () use ($id, $pid, $dir, $db) {
            $contest = $this->drafts->requireEditable($id);
            $entries = array_values($contest->getProblems()->toArray());
            $idx = null;
            foreach ($entries as $i => $e) {
                if ($e->getProbid() === $pid) {
                    $idx = $i;
                    break;
                }
            }
            if ($idx === null) {
                throw $this->createNotFoundException();
            }
            $targetIdx = $dir === 'up' ? $idx - 1 : $idx + 1;
            if (!isset($entries[$targetIdx])) {
                return;
            }
            $a = $entries[$idx];
            $b = $entries[$targetIdx];
            $nameA = $a->getShortname();
            $nameB = $b->getShortname();
            $tmp = '__sw_' . bin2hex(random_bytes(4));
            $db->executeStatement('UPDATE contestproblem SET shortname = ? WHERE cid = ? AND probid = ?', [$tmp, $id, $a->getProbid()]);
            $db->executeStatement('UPDATE contestproblem SET shortname = ? WHERE cid = ? AND probid = ?', [$nameA, $id, $b->getProbid()]);
            $db->executeStatement('UPDATE contestproblem SET shortname = ? WHERE cid = ? AND probid = ?', [$nameB, $id, $a->getProbid()]);
        });
        return $this->redirectToRoute('xmu_manage_show', ['id' => $id]);
    }

    #[Route('/{id<\d+>}/problems/{pid<\d+>}', name: 'preview', methods: ['GET'])]
    public function preview(Request $request, int $id, int $pid): Response
    {
        [$contest, $editable] = $this->drafts->find($id);
        $entry = $this->problem($contest, $pid);
        $problem = $entry->getProblem();
        if ($request->query->getBoolean('raw')) {
            $response = $problem->getProblemStatementStreamedResponse();
            $response->headers->set('Cache-Control', 'private, no-store');
            return $response;
        }
        $problems = [];
        foreach ($contest->getProblems() as $p) {
            $problems[$p->getProbid()] = $p;
        }
        $tcStats = $this->testcaseStats($contest);
        $samples = [];
        foreach ($tcStats as $probid => $s) {
            $samples[$probid] = $s['sample'];
        }
        return $this->render('xmu/problem_view.html.twig', [
            'archived' => false,
            'teamView' => true,
            'managePreview' => true,
            'editable' => $editable,
            'manageTab' => 'problems',
            'contest' => $contest,
            'current_contest' => $contest,
            'problems' => $problems,
            'cp' => $entry,
            'statement' => XmuProblemViewController::prepareStatement($problem),
            'rawUrl' => $this->generateUrl('xmu_manage_preview', ['id' => $id, 'pid' => $pid, 'raw' => 1]),
            'samplesUrl' => null,
            'attachmentRoute' => 'team_problem_attachment',
            'problemRoute' => 'xmu_manage_preview',
            'listUrl' => $this->generateUrl('xmu_manage_show', ['id' => $id]),
            'submitUrl' => null,
            'editProblemUrl' => $editable ? $this->generateUrl('xmu_manage_problem_edit', ['id' => $id, 'pid' => $pid]) : null,
            'samples' => $samples,
            'showLimits' => true,
            'timeFactorDiffers' => false,
            'defaultMemoryLimit' => 262144,
        ]);
    }

    #[Route('/{id<\d+>}/problems/{pid<\d+>}/remove', name: 'remove', methods: ['POST'])]
    #[Route('/{id<\d+>}/enable', name: 'enable', methods: ['POST'])]
    public function change(Request $request, int $id, ?int $pid = null): Response
    {
        if (!$this->isCsrfTokenValid("contest-$id-$pid", (string)$request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $db = $this->em->getConnection();
        $published = $db->transactional(function () use ($request, $id, $pid, $db): bool {
            if ($pid === null && $db->fetchOne(
                'SELECT 1 FROM xmu_contest_author a JOIN contest c ON c.cid = a.cid
                  WHERE a.cid = ? AND a.published_at IS NOT NULL AND c.enabled = 1 FOR UPDATE', [$id]
            )) {
                $this->drafts->author();
                $this->addFlash('info', '比赛已发布，无需重复操作。');
                return true;
            }
            $contest = $this->drafts->requireEditable($id);
            if (!hash_equals($this->drafts->version($id), $request->request->getString('draft_version'))) {
                $this->addFlash('danger', '草稿已经更新，操作已取消。请核对最新的赛程和题单。');
                return false;
            }
            if ($pid !== null) {
                $entry = $this->problem($contest, $pid);
                $this->drafts->detach($entry);
                $this->addFlash('success', '已从本场比赛中移除该题目（题目仍保留在题库中）。');
            } else {
                return $this->publish($contest, $request);
            }
            $this->em->flush();
            return false;
        });
        return $published ? $this->redirectToRoute('xmu_contests')
            : $this->redirectToRoute('xmu_manage_edit', ['id' => $id]);
    }

    #[Route('/{id<\d+>}/delete', name: 'delete', methods: ['POST'])]
    public function delete(Request $request, int $id): Response
    {
        if (!$this->isCsrfTokenValid("contest-delete-$id", (string)$request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $db = $this->em->getConnection();
        $deleted = $db->transactional(function () use ($id, $request): bool {
            $contest = $this->drafts->requireEditable($id);
            if (!hash_equals($this->drafts->version($id), $request->request->getString('draft_version'))) {
                return false;
            }
            foreach ($contest->getProblems() as $entry) {
                $this->drafts->detach($entry);
            }
            $this->em->flush();
            $this->em->remove($contest);
            $this->em->flush();
            return true;
        });
        if (!$deleted) {
            $this->addFlash('danger', '草稿已经更新，未删除。请先核对最新内容。');
            return $this->redirectToRoute('xmu_manage_edit', ['id' => $id]);
        }
        $this->addFlash('success', '草稿比赛已删除，题库题目、测试数据和私人验题草稿已保留。');
        return $this->redirectToRoute('xmu_contests');
    }
}
