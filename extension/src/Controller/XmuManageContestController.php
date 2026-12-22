<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\{Contest, ContestProblem, Problem, ProblemStatementContent, User};
use App\Form\Type\{ContestType, ProblemUploadType};
use App\Service\{XmuContestCheck, XmuPractice, XmuProblemArchive};
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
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
    ) {}

    private function isAdmin(): bool
    {
        return $this->isGranted('ROLE_ADMIN') || $this->isGranted('ROLE_JURY');
    }

    private function author(Request $request): int
    {
        if ($this->isAdmin()) {
            $u = $this->getUser();
            if ($u instanceof User) {
                return $u->getUserid();
            }
        }
        throw $this->createAccessDeniedException('只有管理员可以创建或管理比赛。');
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->author($request);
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

    /** @return array{Contest, bool} */
    private function owned(Request $request, int $id, bool $editing = false): array
    {
        $isAdmin = $this->isAdmin();
        if ($isAdmin) {
            $row = $this->em->getConnection()->fetchAssociative(
                'SELECT c.enabled, a.published_at FROM contest c LEFT JOIN xmu_contest_author a ON a.cid = c.cid
                  WHERE c.cid = ?' . ($editing && $request->isMethod('POST') ? ' FOR UPDATE' : ''),
                [$id]
            );
        } else {
            $row = $this->em->getConnection()->fetchAssociative(
                'SELECT c.enabled, a.published_at FROM xmu_contest_author a JOIN contest c ON c.cid = a.cid
                  WHERE a.userid = ? AND a.cid = ?' . ($editing && $request->isMethod('POST') ? ' FOR UPDATE' : ''),
                [$this->author($request), $id]
            );
        }
        if (!$row) {
            throw $this->createNotFoundException();
        }
        $contest = $this->em->find(Contest::class, $id);
        $editable = $isAdmin
            ? !$row['enabled']
            : (!$row['enabled'] && !$row['published_at'] && !$contest->isLocked()
                && $contest->getSubmissions()->isEmpty() && $contest->getTeams()->isEmpty()
                && !$this->em->getConnection()->fetchOne('SELECT 1 FROM xmu_rated_contest WHERE cid = ?', [$id]));
        if ($editing && !$editable) {
            throw new ConflictHttpException('这场比赛已发布或由管理员接管。');
        }
        return [$contest, $editable];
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
        if (!$allIds) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($allIds), '?'));
        $rows = $db->fetchAllAssociative("SELECT probid, name FROM problem WHERE probid IN ($ph) ORDER BY probid DESC", $allIds);
        $mineSet = array_flip($mineIds);
        $mine = [];
        $pub = [];
        foreach ($rows as $r) {
            $pid = (int)$r['probid'];
            $isPriv = !isset($publicIds[$pid]);
            $item = ['probid' => $pid, 'name' => (string)$r['name'], 'private' => $isPriv];
            if (isset($mineSet[$pid])) {
                $mine[] = $item;
            } else {
                $pub[] = $item;
            }
        }
        return array_merge($mine, $pub);
    }

    /** @return list<array{probid:int, name:string, private:bool}> */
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
        if (!$allIds) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($allIds), '?'));
        $rows = $db->fetchAllAssociative("SELECT probid, name FROM problem WHERE probid IN ($ph) ORDER BY probid ASC", $allIds);
        $result = [];
        foreach ($rows as $r) {
            $pid = (int)$r['probid'];
            $result[] = ['probid' => $pid, 'name' => (string)$r['name'], 'private' => !isset($publicIds[$pid])];
        }
        return $result;
    }

    private function alphaLabel(int $index): string
    {
        $label = '';
        $n = $index;
        do {
            $label = chr(ord('A') + ($n % 26)) . $label;
            $n = intdiv($n, 26) - 1;
        } while ($n >= 0);
        return $label;
    }

    /** @param list<int> $selectedIds */
    private function syncContestProblems(Contest $contest, array $selectedIds, int $uid, XmuPractice $practice): void
    {
        $colors = ['#e85d57', '#3589dc', '#e8b72f', '#43b988', '#9464cc', '#ed872f', '#44bbcf', '#e270a0', '#7ca737', '#4258a6'];
        $allowed = [];
        foreach ($this->selectableProblems($uid, $contest, $practice) as $item) {
            $allowed[$item['probid']] = true;
        }
        $ordered = array_values(array_unique($selectedIds));
        if (array_diff_key(array_flip($ordered), $allowed)) {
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
                $problem = $cp->getProblem();
                if (str_starts_with((string)$problem->getExternalid(), "xmu-$cid-")) {
                    $db->executeStatement('INSERT IGNORE INTO xmu_problem_author (probid, userid) VALUES (?, ?)', [$pid, $uid]);
                }
                $this->em->remove($cp);
            }
        }
        $this->em->flush();

        // 先用临时题号避免 (cid, shortname) 唯一键冲突，再依次写回 A, B, C...
        foreach ($ordered as $idx => $pid) {
            if (isset($existing[$pid])) {
                $db->executeStatement('UPDATE contestproblem SET shortname = ? WHERE cid = ? AND probid = ?', ['__t' . $idx . '_' . $pid, $cid, $pid]);
            }
        }
        foreach ($ordered as $idx => $pid) {
            $label = $this->alphaLabel($idx);
            $color = $colors[$idx % count($colors)];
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
    public function show(Request $request, int $id): Response
    {
        [$contest, $editable] = $this->owned($request, $id);
        if ($editable) {
            return $this->redirectToRoute('xmu_manage_edit', ['id' => $id]);
        }
        if ($contest->getEnabled()) {
            return $contest->getFreezeData()->stopped()
                ? $this->redirectToRoute('xmu_after_view', ['cid' => $id])
                : $this->redirectToRoute('team_problems', ['cid' => $id]);
        }
        return $this->redirectToRoute('xmu_contests');
    }

    #[Route('/{id<\d+>}/problems/attach', name: 'problem_attach', methods: ['POST'])]
    public function attachProblem(Request $request, int $id, XmuProblemArchive $archive, XmuPractice $practice): Response
    {
        if (!$this->isCsrfTokenValid("contest-attach-$id", (string)$request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $uid = $this->author($request);
        $pid = $request->request->getInt('probid');
        $label = trim((string)$request->request->get('shortname', ''));
        $db = $this->em->getConnection();
        try {
            $db->transactional(function () use ($request, $id, $uid, $pid, $label, $archive, $practice) {
                [$contest] = $this->owned($request, $id, true);
                $allowed = [];
                foreach ($this->pickableProblems($uid, $contest, $practice) as $item) {
                    $allowed[$item['probid']] = true;
                }
                if ($pid <= 0 || !isset($allowed[$pid])) {
                    throw new DomainException('请选择有效的题库题目。');
                }
                $problem = $this->em->find(Problem::class, $pid);
                if (!$problem) {
                    throw new DomainException('题目不存在。');
                }
                $used = [];
                foreach ($contest->getProblems() as $existing) {
                    $used[] = strtoupper($existing->getShortname());
                }
                $short = $label !== '' ? $label : $archive->nextLabel($contest);
                if (!preg_match('/\A[A-Za-z0-9_-]{1,16}\z/', $short) || in_array(strtoupper($short), $used, true)) {
                    throw new DomainException("题号 {$short} 无效或与本场已有题号重复。");
                }
                $cp = (new ContestProblem())
                    ->setContest($contest)
                    ->setProblem($problem)
                    ->setShortname($short)
                    ->setColor('#3589dc')
                    ->setAllowSubmit(true)
                    ->setAllowJudge(true);
                $this->em->persist($cp);
                $this->em->flush();
            });
            $this->addFlash('success', '已从题库添加题目到本场比赛。');
        } catch (DomainException $e) {
            $this->addFlash('danger', $e->getMessage());
        }
        return $this->redirectToRoute('xmu_manage_show', ['id' => $id]);
    }

    #[Route('/{id<\d+>}/problems/new', name: 'problem_new', methods: ['GET'])]
    public function newProblem(Request $request, int $id, XmuProblemArchive $archive): Response
    {
        [$contest, $editable] = $this->owned($request, $id);
        if (!$editable) {
            throw new ConflictHttpException('这场比赛已发布或由管理员接管。');
        }
        $form = $this->createForm(ProblemUploadType::class);
        $form->remove('contest');
        $mode = $request->query->get('mode') === 'online' ? 'online' : 'zip';
        return $this->render('xmu/manage/problem_new.html.twig', [
            'contest' => $contest,
            'editable' => true,
            'manageTab' => 'problems',
            'nextLabel' => $archive->nextLabel($contest),
            'importForm' => $form->createView(),
            'mode' => $mode,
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
            $this->addFlash('danger', '未发布，已保留草稿。请处理赛前检查中标红的问题。');
            return false;
        }
        if ($check['review'] && $check['token'] === null) {
            $this->addFlash('warning', '积分赛不能跳过赛前检查，请先处理待核对项。');
            return false;
        }
        if ($check['token'] !== null && !hash_equals($check['token'], (string)$request->request->get('reviewed'))) {
            $this->addFlash('warning', '草稿已保存。请核对赛前检查结果后再发布。');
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

    #[Route('/add', name: 'add', methods: ['GET', 'POST'])]
    #[Route('/{id<\d+>}/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, XmuPractice $practice, ?int $id = null): Response
    {
        $uid = $this->author($request);
        $db = $this->em->getConnection();
        try {
            return $db->transactional(function () use ($request, $practice, $uid, $id, $db) {
                $zone = new DateTimeZone('Asia/Shanghai');
                $now = new DateTimeImmutable('now', $zone);
                if ($id) {
                    [$contest] = $this->owned($request, $id, true);
                } else {
                    $key = 'xmu-' . bin2hex(random_bytes(10));
                    $contest = (new Contest())->setEnabled(false)->setOpenToAllTeams(false)
                        ->setExternalid($key)->setShortname($key)
                        ->setActivatetimeString($now->format(DATE_ATOM))
                        ->setStarttimeString($now->modify('+1 hour')->format(DATE_ATOM));
                    // 语言列表留空时，DOMjudge 会沿用全站开放的语言。
                }

                // 沿用 Jury 的类型、组别和原生校验。未授权的字段不参与映射，额外提交会触发表单错误。
                $form = $this->createForm(ContestType::class, $contest);
                foreach (array_diff(array_keys($form->all()), ['name', 'teamCategories', 'starttimeString', 'save']) as $key) {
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
                    if ($form->isValid()) {
                        $this->em->persist($contest);
                        $this->em->flush();
                        if (!$id) {
                            $db->insert('xmu_contest_author', ['userid' => $uid, 'cid' => $contest->getCid()]);
                        }
                        $rawProblems = $request->request->all('problems');
                        $selectedIds = array_values(array_map('intval', is_array($rawProblems) ? $rawProblems : []));
                        $this->syncContestProblems($contest, $selectedIds, $uid, $practice);

                        if ($request->request->getBoolean('is_public')) {
                            return $this->publish($contest, $request)
                                ? $this->redirectToRoute('xmu_contests')
                                : $this->redirectToRoute('xmu_manage_edit', ['id' => $contest->getCid()]);
                        }

                        $this->addFlash('success', $id ? '比赛设置已保存。' : '草稿比赛已创建。');
                        return $this->redirectToRoute('xmu_manage_edit', ['id' => $contest->getCid()]);
                    }
                }
                if ($id && $form->isSubmitted()) {
                    $this->em->refresh($contest);
                }
                $selectedPids = [];
                if ($request->isMethod('POST')) {
                    $selectedPids = array_map('intval', $request->request->all('problems'));
                } elseif ($id) {
                    $cps = $contest->getProblems()->toArray();
                    usort($cps, static fn(ContestProblem $a, ContestProblem $b) =>
                        (strlen($a->getShortname()) <=> strlen($b->getShortname()))
                        ?: strnatcmp($a->getShortname(), $b->getShortname()));
                    foreach ($cps as $cp) {
                        $selectedPids[] = $cp->getProbid();
                    }
                }
                $choices = $this->selectableProblems($uid, $id ? $contest : null, $practice);
                $positions = array_flip($selectedPids);
                usort($choices, static fn(array $a, array $b) =>
                    ($positions[$a['probid']] ?? PHP_INT_MAX) <=> ($positions[$b['probid']] ?? PHP_INT_MAX));
                return $this->render('xmu/manage/settings.html.twig', [
                    'form' => $form->createView(),
                    'start' => $start,
                    'id' => $id,
                    'contest' => $id ? $contest : null,
                    'editable' => true,
                    'allProblems' => $choices,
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
        [$contest, $editable] = $this->owned($request, $id);
        if (!$editable) {
            throw new ConflictHttpException('这场比赛已发布或由管理员接管。');
        }
        if ($request->isMethod('GET')) {
            return $this->redirectToRoute('xmu_manage_problem_new', ['id' => $id, 'mode' => 'zip']);
        }
        $form = $this->createForm(ProblemUploadType::class);
        $form->remove('contest');
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $labelOverride = trim((string)$request->request->get('shortname', ''));
                $uid = $this->author($request);
                $db->transactional(function () use ($request, $id, $uid, $form, $archive, $labelOverride, $db) {
                    [$contest] = $this->owned($request, $id, true);
                    $p = $archive->import($form->get('archive')->getData(), $contest, $labelOverride !== '' ? $labelOverride : null, $uid);
                    $db->executeStatement('INSERT IGNORE INTO xmu_problem_author (probid, userid) VALUES (?, ?)', [$p->getProbid(), $uid]);
                });
                $this->addFlash('success', '题包已导入。');
                return $this->redirectToRoute('xmu_manage_show', ['id' => $id]);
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
                'color' => (string)$request->request->get('color', '#3589dc'),
                'statement' => (string)$request->request->get('statement', ''),
                'cases' => $cases,
            ];
            $testdataZip = $request->files->get('testdata_zip');
            $uid = $this->author($request);
            $db->transactional(function () use ($request, $id, $uid, $spec, $testdataZip, $archive, $db) {
                [$contest] = $this->owned($request, $id, true);
                $p = $archive->createOnline($contest, $spec, $testdataZip instanceof UploadedFile ? $testdataZip : null, $uid);
                $db->executeStatement('INSERT IGNORE INTO xmu_problem_author (probid, userid) VALUES (?, ?)', [$p->getProbid(), $uid]);
            });
            $this->addFlash('success', '题目已添加到本场比赛。');
            return $this->redirectToRoute('xmu_manage_show', ['id' => $id]);
        } catch (DomainException $e) {
            $this->addFlash('danger', $e->getMessage());
            return $this->redirectToRoute('xmu_manage_problem_new', ['id' => $id, 'mode' => 'online']);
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

    #[Route('/{id<\d+>}/problems/{pid<\d+>}/edit', name: 'problem_edit', methods: ['GET', 'POST'])]
    public function editProblem(Request $request, int $id, int $pid): Response
    {
        $db = $this->em->getConnection();
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid("contest-edit-$id-$pid", (string)$request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            try {
                $db->transactional(function () use ($request, $id, $pid) {
                    [$contest] = $this->owned($request, $id, true);
                    $entry = $this->problem($contest, $pid);
                    $problem = $entry->getProblem();

                    $shortname = trim((string)$request->request->get('shortname', ''));
                    if (!preg_match('/\A[A-Za-z0-9_-]{1,16}\z/', $shortname)) {
                        throw new DomainException('题号须为 1-16 位字母、数字、下划线或连字符。');
                    }
                    foreach ($contest->getProblems() as $other) {
                        if ($other->getProbid() !== $pid && strtoupper($other->getShortname()) === strtoupper($shortname)) {
                            throw new DomainException("题号 {$shortname} 已被本场其他题目占用。");
                        }
                    }

                    $name = trim((string)$request->request->get('name', ''));
                    if ($name === '' || mb_strlen($name) > 120 || !mb_check_encoding($name, 'UTF-8') || preg_match('/[\x00-\x1f<>]/', $name)) {
                        throw new DomainException('请填写有效的题目标题（最多 120 个字符）。');
                    }

                    $timelimit = $request->request->get('timelimit');
                    $memlimitMb = $request->request->get('memlimit');
                    $color = trim((string)$request->request->get('color', '')) ?: '#3589dc';
                    if (!is_numeric($timelimit) || $timelimit < 0.01 || $timelimit > 60
                        || !is_numeric($memlimitMb) || $memlimitMb < 1 || $memlimitMb > 2048
                        || !preg_match('/^#[a-f0-9]{6}$/iD', $color)) {
                        throw new DomainException('请检查时间限制（0.01-60 s）、内存限制（1-2048 MB）与气球颜色。');
                    }

                    $entry->setShortname($shortname)->setColor($color);
                    $problem->setName($name)
                        ->setTimelimit((float)$timelimit)
                        ->setMemlimit((int)$memlimitMb * 1024);

                    // 可选更新题面：上传新题面文件，或直接编辑文本/Markdown 题面
                    $file = $request->files->get('statement_file');
                    if ($file instanceof UploadedFile) {
                        if ($file->getSize() > 8 * 1024 * 1024) {
                            throw new DomainException('题面文件不能超过 8 MB。');
                        }
                        $ext = strtolower($file->getClientOriginalExtension());
                        if (!in_array($ext, ['pdf', 'html', 'txt'], true)) {
                            throw new DomainException('题面文件仅支持 .pdf、.html 或 .txt。');
                        }
                        $bytes = file_get_contents($file->getPathname());
                        if ($bytes === false || trim($bytes) === '') {
                            throw new DomainException('题面文件内容为空。');
                        }
                        if ($ext === 'pdf' ? !str_starts_with($bytes, '%PDF-') : !mb_check_encoding($bytes, 'UTF-8')) {
                            throw new DomainException('请上传有效的 PDF 或 UTF-8 文本/HTML 题面。');
                        }
                        if ($ext === 'html') {
                            $policy = "default-src 'none'; style-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'none'";
                            $doc = '<meta http-equiv="Content-Security-Policy" content="' . $policy . '">' . $bytes;
                            $bytes = '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
                                . '<iframe sandbox title="Problem statement" style="position:fixed;inset:0;width:100%;height:100%;border:0" srcdoc="'
                                . htmlspecialchars($doc, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"></iframe>';
                        }
                        $content = $problem->getProblemStatementContent() ?? (new ProblemStatementContent())->setProblem($problem);
                        $content->setContent($bytes);
                        $problem->setProblemstatementType($ext)->setProblemStatementContent($content);
                        $this->em->persist($content);
                    } elseif ($request->request->getBoolean('update_statement')) {
                        $text = trim((string)$request->request->get('statement_text', ''));
                        if ($text === '' || !mb_check_encoding($text, 'UTF-8') || strlen($text) > 2 * 1024 * 1024) {
                            throw new DomainException('题面内容不能为空且须为有效的 UTF-8 文本。');
                        }
                        $fmt = (string)$request->request->get('statement_format', 'markdown');
                        $content = $problem->getProblemStatementContent() ?? (new ProblemStatementContent())->setProblem($problem);
                        if ($fmt === 'txt') {
                            $content->setContent($text);
                            $problem->setProblemstatementType('txt');
                        } else {
                            $content->setContent(XmuProblemArchive::renderMarkdownHtml($text));
                            $problem->setProblemstatementType('html');
                        }
                        $problem->setProblemStatementContent($content);
                        $this->em->persist($content);
                    }

                    $this->em->flush();
                });
                $this->addFlash('success', '题目设置已保存。');
                return $this->redirectToRoute('xmu_manage_show', ['id' => $id]);
            } catch (DomainException $e) {
                $this->addFlash('danger', $e->getMessage());
            }
        }

        [$contest, $editable] = $this->owned($request, $id);
        if (!$editable) {
            throw new ConflictHttpException('这场比赛已发布或由管理员接管。');
        }
        $entry = $this->problem($contest, $pid);
        $problem = $entry->getProblem();
        $memLimitMb = (int)round(($problem->getMemlimit() ?? 262144) / 1024);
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
            'memLimitMb' => $memLimitMb,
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
        $db->transactional(function () use ($request, $id, $pid, $dir, $db) {
            [$contest] = $this->owned($request, $id, true);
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
        [$contest, $editable] = $this->owned($request, $id);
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
        $db->transactional(function () use ($request, $id, $pid, $db) {
            [$contest] = $this->owned($request, $id, true);
            if ($pid !== null) {
                $entry = $this->problem($contest, $pid);
                $problem = $entry->getProblem();
                $uid = $this->author($request);
                // 若题目为该作者专属旧题，先登记到题库归属表再移出比赛，避免误删题目本体（LOJ 模式）。
                if (str_starts_with((string)$problem->getExternalid(), "xmu-$id-")) {
                    $db->executeStatement('INSERT IGNORE INTO xmu_problem_author (probid, userid) VALUES (?, ?)', [$problem->getProbid(), $uid]);
                }
                $this->em->remove($entry);
                $this->addFlash('success', '已从本场比赛中移除该题目（题目仍保留在题库中）。');
            } else {
                $this->publish($contest, $request);
                return;
            }
            $this->em->flush();
        });
        return $this->redirectToRoute('xmu_manage_show', ['id' => $id]);
    }

    #[Route('/{id<\d+>}/delete', name: 'delete', methods: ['POST'])]
    public function delete(Request $request, int $id): Response
    {
        if (!$this->isCsrfTokenValid("contest-delete-$id", (string)$request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $db = $this->em->getConnection();
        $db->transactional(function () use ($request, $id) {
            [$contest] = $this->owned($request, $id, true);
            $orphanProblems = [];
            foreach ($contest->getProblems() as $entry) {
                $problem = $entry->getProblem();
                if (str_starts_with((string)$problem->getExternalid(), "xmu-$id-")
                    && $problem->getContestProblems()->count() === 1) {
                    $orphanProblems[] = $problem;
                }
                $this->em->remove($entry);
            }
            $this->em->flush();
            foreach ($orphanProblems as $problem) {
                $this->em->remove($problem);
            }
            $this->em->remove($contest);
            $this->em->flush();
        });
        $this->addFlash('success', '草稿比赛已删除。');
        return $this->redirectToRoute('xmu_contests');
    }
}
