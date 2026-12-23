<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\{Contest, User};
use App\Service\{ConfigurationService, XmuContestRegistration, XmuPractice, XmuVirtualService};
use App\Utils\Utils;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_FULLY')]
#[Route('/team/virtual/{cid<\d+>}', name: 'xmu_virtual_')]
final class XmuVirtualController extends AbstractController
{
    public function __construct(
        private readonly XmuPractice $practice,
        private readonly XmuVirtualService $virtual,
        private readonly XmuContestRegistration $registration,
        private readonly ConfigurationService $config,
        private readonly Connection $db,
    ) {}

    private function requireTeam(Request $request): array
    {
        $state = $request->attributes->get('xmu');
        $user = $this->getUser();
        $team = $state && $user instanceof User ? $user->getTeam() : null;
        if (!$user instanceof User || !$team || !$user->getEnabled() || !$team->getEnabled()) {
            throw $this->createAccessDeniedException('请使用已启用的参赛账号参加虚拟参赛。');
        }
        return [$user, $team, $state];
    }

    #[Route('/setup', name: 'setup', methods: ['GET', 'POST'])]
    public function setup(Request $request, int $cid): Response
    {
        [$user, $team, $state] = $this->requireTeam($request);
        $contest = $this->practice->contest($cid);
        if ($this->virtual->find($cid, $team->getTeamid()) !== null) {
            return $this->redirectToRoute('xmu_virtual_view', ['cid' => $cid]);
        }
        if ($error = $this->virtual->eligibilityError($contest, $team)) {
            throw $this->createAccessDeniedException($error);
        }

        $zone = new DateTimeZone('Asia/Shanghai');
        $nowDt = new DateTimeImmutable('now', $zone);
        $defaultCustom = $nowDt->modify('+5 minutes')->format('Y-m-d\TH:i');
        $formMode = 'now';
        $formTime = $defaultCustom;
        $formError = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('virtual-setup-' . $cid, (string)$request->request->get('_token'))) {
                throw $this->createAccessDeniedException('表单已过期，请刷新页面后重试。');
            }
            $formMode = (string)$request->request->get('start_mode', 'now');
            $formTime = trim((string)$request->request->get('start_time', ''));
            try {
                if ($formMode === 'custom') {
                    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $formTime, $zone);
                    if (!$parsed || $parsed->format('Y-m-d\TH:i') !== $formTime) {
                        throw new DomainException('请选择有效的开始时间。');
                    }
                    $startTs = (float)$parsed->getTimestamp();
                } else {
                    $formMode = 'now';
                    $startTs = Utils::now();
                }
                $this->virtual->create($contest, $user, $startTs);
                $this->addFlash('success', $formMode === 'now' ? '虚拟参赛已开始，祝你发挥顺利！' : '虚拟参赛已预约，到点将自动开赛。');
                return $this->redirectToRoute('xmu_virtual_view', ['cid' => $cid], Response::HTTP_SEE_OTHER);
            } catch (DomainException $e) {
                $formError = $e->getMessage();
            }
        }

        $durationSec = max(60, (int)round((float)$contest->getEndtime() - (float)$contest->getStarttime()));
        $problems = $this->practice->problems($contest);
        $group = $contest->getTeamCategories()->first()?->getExternalid() ?? 'xmu-solo';

        $response = $this->render('xmu/virtual/setup.html.twig', [
            'contest' => $contest,
            'group' => $group,
            'durationMinutes' => (int)round($durationSec / 60),
            'problemCount' => count($problems),
            'teamView' => true,
            'formMode' => $formMode,
            'formTime' => $formTime,
            'minTime' => $nowDt->format('Y-m-d\TH:i'),
            'maxTime' => $nowDt->modify('+30 days')->format('Y-m-d\TH:i'),
            'error' => $formError,
            'needsProfile' => !empty($state['needsProfile']),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[Route('/cancel', name: 'cancel', methods: ['POST'])]
    public function cancel(Request $request, int $cid): Response
    {
        [, $team] = $this->requireTeam($request);
        if (!$this->isCsrfTokenValid('virtual-cancel-' . $cid, (string)$request->request->get('_token'))) {
            throw $this->createAccessDeniedException('表单已过期，请刷新后再试。');
        }
        if ($this->virtual->cancel($cid, $team->getTeamid())) {
            $this->addFlash('success', '已取消虚拟参赛预约。');
        } else {
            $this->addFlash('warning', '虚拟参赛已经开始或不存在，无法取消。');
        }
        return $this->redirectToRoute('xmu_contests', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/{tab<problems|board|records>}', name: 'view', methods: ['GET'])]
    public function view(Request $request, int $cid, string $tab = 'problems'): Response
    {
        [, $team, $state] = $this->requireTeam($request);
        $contest = $this->practice->contest($cid);
        $teamId = $team->getTeamid();
        $pruned = $this->virtual->pruneEmptyFinished($cid, $teamId);
        $vp = $this->virtual->find($cid, $teamId);
        if (!$vp) {
            if ($pruned > 0) {
                $this->addFlash('info', '本次虚拟参赛结束时没有任何提交记录，已自动视为未参加，你可以重新选择时间再次参加。');
                if ($this->virtual->eligibilityError($contest, $team) !== null) {
                    return $this->redirectToRoute('xmu_contests');
                }
            }
            return $this->redirectToRoute('xmu_virtual_setup', ['cid' => $cid]);
        }

        $now = Utils::now();
        $duration = max(60.0, $vp['endtime'] - $vp['starttime']);
        $stage = $now < $vp['starttime'] ? 'upcoming' : ($now < $vp['endtime'] ? 'live' : 'finished');
        $elapsed = max(0.0, min($now - $vp['starttime'], $duration));
        $remaining = max(0.0, $vp['endtime'] - $now);
        $untilStart = max(0.0, $vp['starttime'] - $now);

        $data = [
            'contest' => $contest,
            'vp' => $vp,
            'tab' => $tab,
            'stage' => $stage,
            'duration' => $duration,
            'elapsed' => $elapsed,
            'remaining' => $remaining,
            'untilStart' => $untilStart,
            'nowTs' => $now,
            'team' => $team,
            'state' => $state,
            'officialOnly' => $request->query->getBoolean('official'),
        ];

        if ($stage !== 'upcoming') {
            $problems = $this->practice->problems($contest);
            $data['problems'] = $problems;
            if ($tab === 'problems') {
                $data += $this->practice->problemData($contest);
                $mySubs = $this->virtual->submissionsForVirtual($vp['vpid']);
                $statusByProb = [];
                foreach (array_reverse($mySubs) as $s) {
                    $p = (int)$s['probid'];
                    if (($statusByProb[$p] ?? '') === 'ac') {
                        continue;
                    }
                    if ($s['result'] === 'correct') {
                        $statusByProb[$p] = 'ac';
                    } elseif (!$s['result']) {
                        $statusByProb[$p] = 'pending';
                    } else {
                        $statusByProb[$p] = 'tried';
                    }
                }
                $data['problemStatus'] = $statusByProb;
            } elseif ($tab === 'board') {
                $board = $this->virtual->buildScoreboard(
                    $contest,
                    elapsedLimit: $stage === 'finished' ? null : $elapsed,
                    officialOnly: $data['officialOnly'],
                    wallNow: $now,
                    myTeamId: $teamId
                );
                $data['board'] = $board;
                $data['boardToggleUrl'] = $this->generateUrl('xmu_virtual_view', [
                    'cid' => $cid,
                    'tab' => 'board',
                    'official' => $data['officialOnly'] ? null : 1,
                ]);
                if ($request->isXmlHttpRequest()) {
                    $resp = $this->render('xmu/partials/virtual_scoreboard.html.twig', $data + [
                        'problemRoute' => 'xmu_virtual_problem',
                        'problemRouteParams' => ['cid' => $cid],
                        'showToggle' => $stage === 'finished',
                    ]);
                    $resp->headers->set('Cache-Control', 'private, no-store');
                    return $resp;
                }
            } elseif ($tab === 'records') {
                $board = $this->virtual->buildScoreboard(
                    $contest,
                    elapsedLimit: $stage === 'finished' ? null : $elapsed,
                    officialOnly: false,
                    wallNow: $now,
                    myTeamId: $teamId
                );
                $myRow = null;
                foreach ($board['rows'] as $row) {
                    if ($row['teamid'] === $teamId) {
                        $myRow = $row;
                        break;
                    }
                }
                $data['board'] = $board;
                $data['myRow'] = $myRow;
                $data['submissions'] = $this->virtual->submissionsForVirtual($vp['vpid']);
                if ($request->isXmlHttpRequest()) {
                    $resp = $this->render('xmu/virtual/records_partial.html.twig', $data);
                    $resp->headers->set('Cache-Control', 'private, no-store');
                    return $resp;
                }
            }
        }

        $response = $this->render('xmu/virtual/view.html.twig', $data);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[Route('/problem/{pid<\d+>}', name: 'problem', methods: ['GET'])]
    public function problem(Request $request, int $cid, int $pid): Response
    {
        [, $team] = $this->requireTeam($request);
        $contest = $this->practice->contest($cid);
        $vp = $this->virtual->find($cid, $team->getTeamid());
        if (!$vp || Utils::now() < $vp['starttime']) {
            throw $this->createAccessDeniedException('虚拟参赛尚未开始，暂不能查看题面。');
        }
        $cp = $this->practice->problems($contest)[$pid] ?? null;
        if (!$cp || !$cp->getProblem()->getProblemstatementType()) {
            throw $this->createNotFoundException();
        }
        if ($request->query->getBoolean('raw')) {
            $resp = $cp->getProblem()->getProblemStatementStreamedResponse();
            $resp->headers->set('Cache-Control', 'private, no-store');
            return $resp;
        }
        return $this->render('xmu/statement.html.twig', [
            'cp' => $cp,
            'statement' => XmuProblemViewController::prepareStatement($cp->getProblem()),
            'rawUrl' => $this->generateUrl('xmu_virtual_problem', ['cid' => $cid, 'pid' => $pid, 'raw' => 1]),
            'listUrl' => $this->generateUrl('xmu_virtual_view', ['cid' => $cid, 'tab' => 'problems']),
        ]);
    }

    #[Route('/submit/{pid<\d+>}', name: 'submit', methods: ['GET', 'POST'])]
    public function submit(Request $request, int $cid, ?int $pid = null): Response
    {
        [$user, $team, $state] = $this->requireTeam($request);
        $contest = $this->practice->contest($cid);
        $teamId = $team->getTeamid();
        $pruned = $this->virtual->pruneEmptyFinished($cid, $teamId);
        $vp = $this->virtual->find($cid, $teamId);
        if (!$vp) {
            if ($pruned > 0) {
                $this->addFlash('info', '本次虚拟参赛结束时没有任何提交记录，已自动视为未参加，你可以重新选择时间再次参加。');
                if ($this->virtual->eligibilityError($contest, $team) !== null) {
                    return $this->redirectToRoute('xmu_contests');
                }
            }
            return $this->redirectToRoute('xmu_virtual_setup', ['cid' => $cid]);
        }
        $now = Utils::now();
        if ($now < $vp['starttime']) {
            throw $this->createAccessDeniedException('虚拟参赛尚未开始，无法提交代码。');
        }
        if ($now >= $vp['endtime']) {
            throw $this->createAccessDeniedException('本场虚拟参赛已结束，请前往题库进行补题。');
        }
        if ($this->registration->hasRegisteredLiveContest($teamId, $now)) {
            throw $this->createAccessDeniedException(XmuContestRegistration::LIVE_PROBLEMSET_SUBMIT_DENIED);
        }
        if (empty($state['canSubmit'])) {
            throw $this->createAccessDeniedException('请先完善个人资料后再提交代码。');
        }

        $problems = array_filter(
            $this->practice->problems($contest),
            static fn($cp) => $cp->getAllowJudge()
        );
        if ($pid !== null && !isset($problems[$pid])) {
            throw $this->createNotFoundException('题目不存在或未开放提交。');
        }
        $languages = $this->practice->submissionLanguages($problems);
        $selectedPid = $pid ?? (int)array_key_first($problems);
        $selectedLang = isset($languages['cpp']) ? 'cpp' : (string)array_key_first($languages);
        $error = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('virtual-submit-' . $cid, (string)$request->request->get('_token'))) {
                throw $this->createAccessDeniedException('表单已过期，请刷新后再试。');
            }
            $selectedPid = $request->request->getInt('problem_id', $selectedPid);
            $selectedLang = trim((string)$request->request->get('language', $selectedLang));
            $code = (string)$request->request->get('code', '');
            $entry = trim((string)$request->request->get('entry_point', ''));
            $file = $request->files->get('file');
            if (!$file instanceof UploadedFile) {
                $file = null;
            }
            $cp = $problems[$selectedPid] ?? null;
            if (!$cp) {
                $error = '请选择有效的题目。';
            } else {
                try {
                    $submitId = $this->practice->withLockedContest($contest, function () use ($cp, $user, $selectedLang, $file, $code, $entry, $vp): int {
                        $sid = $this->practice->upsolve($cp, $user, $selectedLang, $file, $code, $entry);
                        $submitTime = (float)($this->db->fetchOne('SELECT submittime FROM submission WHERE submitid = ?', [$sid]) ?: Utils::now());
                        $this->virtual->recordSubmission($sid, $vp, $submitTime);
                        return $sid;
                    });
                    $this->addFlash('success', "已提交（#{$submitId}），正在评测。");
                    return $this->redirectToRoute('xmu_virtual_view', ['cid' => $cid, 'tab' => 'records'], Response::HTTP_SEE_OTHER);
                } catch (DomainException $e) {
                    $error = $e->getMessage();
                }
            }
        }

        $duration = max(60.0, $vp['endtime'] - $vp['starttime']);
        $response = $this->render('xmu/virtual/submit.html.twig', [
            'contest' => $contest,
            'vp' => $vp,
            'tab' => 'submit',
            'stage' => 'live',
            'duration' => $duration,
            'elapsed' => max(0.0, min($now - $vp['starttime'], $duration)),
            'remaining' => max(0.0, $vp['endtime'] - $now),
            'untilStart' => 0.0,
            'nowTs' => $now,
            'team' => $team,
            'state' => $state,
            'problems' => $problems,
            'languages' => $languages,
            'selectedPid' => $selectedPid,
            'selectedLang' => $selectedLang,
            'error' => $error,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[Route('/submission/{submitId<\d+>}', name: 'submission', methods: ['GET'])]
    public function submission(Request $request, int $cid, int $submitId): Response
    {
        [, $team] = $this->requireTeam($request);
        $contest = $this->practice->contest($cid);
        $vp = $this->virtual->find($cid, $team->getTeamid());
        if (!$vp) {
            throw $this->createAccessDeniedException();
        }
        $row = $this->db->fetchAssociative(
            'SELECT vs.submitid, vs.rel_time, s.probid, cp.shortname, p.name AS prob_name,
                    s.langid, l.name AS lang_name, s.submittime, j.judgingid, j.result, j.output_compile
               FROM xmu_virtual_submission vs
               JOIN submission s ON s.submitid = vs.submitid
               JOIN contestproblem cp ON cp.cid = vs.cid AND cp.probid = s.probid
               JOIN problem p ON p.probid = s.probid
               JOIN language l ON l.langid = s.langid
               LEFT JOIN judging j ON j.submitid = s.submitid AND j.valid = 1
              WHERE vs.vpid = ? AND vs.submitid = ? AND s.valid = 1',
            [$vp['vpid'], $submitId]
        );
        if (!$row) {
            throw $this->createNotFoundException();
        }
        if (isset($row['output_compile']) && is_resource($row['output_compile'])) {
            $row['output_compile'] = stream_get_contents($row['output_compile']) ?: '';
        }
        $files = $this->db->fetchAllAssociative(
            'SELECT filename, sourcecode FROM submission_file WHERE submitid = ? ORDER BY ranknumber ASC',
            [$submitId]
        );
        foreach ($files as &$f) {
            if (isset($f['sourcecode']) && is_resource($f['sourcecode'])) {
                $f['sourcecode'] = stream_get_contents($f['sourcecode']) ?: '';
            }
        }
        unset($f);

        $compileMode = (int)$this->config->get('show_compile');
        $showCompile = $compileMode === 2 || ($compileMode === 1 && $row['result'] === 'compiler-error');
        $now = Utils::now();
        $duration = max(60.0, $vp['endtime'] - $vp['starttime']);
        $stage = $now < $vp['starttime'] ? 'upcoming' : ($now < $vp['endtime'] ? 'live' : 'finished');

        $response = $this->render('xmu/virtual/submission.html.twig', [
            'contest' => $contest,
            'vp' => $vp,
            'tab' => 'records',
            'stage' => $stage,
            'duration' => $duration,
            'elapsed' => max(0.0, min($now - $vp['starttime'], $duration)),
            'remaining' => max(0.0, $vp['endtime'] - $now),
            'untilStart' => max(0.0, $vp['starttime'] - $now),
            'nowTs' => $now,
            'state' => $request->attributes->get('xmu'),
            'submission' => $row,
            'files' => $files,
            'showCompile' => $showCompile,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
