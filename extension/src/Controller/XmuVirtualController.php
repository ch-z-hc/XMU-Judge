<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\{Contest, User};
use App\Form\Type\XmuArchiveSubmitType;
use App\Service\{ConfigurationService, SubmissionService, XmuContestRegistration, XmuHistory, XmuPractice, XmuScoreboardService, XmuVirtualService};
use App\Utils\Utils;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\{FormError, FormFactoryInterface};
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
        private readonly XmuHistory $history,
        private readonly XmuScoreboardService $boards,
        private readonly XmuContestRegistration $registration,
        private readonly ConfigurationService $config,
        private readonly Connection $db,
        private readonly FormFactoryInterface $forms,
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
            if (isset($this->virtual->officialContestIds($team->getTeamid(), [$cid])[$cid])) {
                throw $this->createAccessDeniedException(XmuVirtualService::ALREADY_OFFICIAL);
            }
            return $this->redirectToRoute('xmu_virtual_view', ['cid' => $cid]);
        }
        if ($error = $this->virtual->eligibilityError($contest, $team)) {
            throw $this->createAccessDeniedException($error);
        }

        $zone = new DateTimeZone('Asia/Shanghai');
        $nowDt = new DateTimeImmutable('now', $zone);
        $formTime = $nowDt->format('Y-m-d\TH:i');
        $immediate = true;
        $formError = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('virtual-setup-' . $cid, (string)$request->request->get('_token'))) {
                throw $this->createAccessDeniedException('表单已过期，请刷新页面后重试。');
            }
            $immediate = $request->request->get('start_mode') === 'now';
            $formTime = trim((string)$request->request->get('start_time', ''));
            try {
                $startTs = null;
                if (!$immediate) {
                    $parsed = str_contains($formTime, "\0") ? false
                        : DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $formTime, $zone);
                    if (!$parsed || $parsed->format('Y-m-d\TH:i') !== $formTime) {
                        throw new DomainException('请选择有效的开始时间。');
                    }
                    $startTs = (float)$parsed->getTimestamp();
                }
                $this->virtual->create($contest, $user, $startTs);
                $this->addFlash('success', $immediate ? '虚拟参赛已开始，祝你发挥顺利！' : '虚拟参赛已预约，到点将自动开赛。');
                return $this->redirectToRoute('xmu_virtual_view', ['cid' => $cid], Response::HTTP_SEE_OTHER);
            } catch (DomainException $e) {
                $formError = $e->getMessage();
            } catch (\Doctrine\DBAL\Exception\RetryableException) {
                $formError = '参赛信息正在更新，请重试。';
            }
        }

        $durationSec = max(60, (int)round((float)$contest->getEndtime() - (float)$contest->getStarttime()));
        $problems = $this->practice->problems($contest);
        $group = $contest->getTeamCategories()->first()?->getExternalid() ?? 'xmu-solo';

        $response = $this->render('xmu/virtual/setup.html.twig', [
            'contest' => $contest,
            'group' => $group,
            'durationSeconds' => $durationSec,
            'immediate' => $immediate,
            'serverNow' => $nowDt->format('Uv'),
            'problemCount' => count($problems),
            'teamView' => true,
            'startNowConflict' => XmuContestRegistration::overlaps(
                $this->registration->schedule($team->getTeamid()), (float)$nowDt->format('U.u'),
                (float)$nowDt->format('U.u') + $durationSec
            ) ? XmuContestRegistration::CONFLICT : null,
            'formTime' => $formTime,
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
        try {
            if ($this->virtual->cancel($cid, $team->getTeamid())) {
                $this->addFlash('success', '已取消虚拟参赛预约。');
            } else {
                $this->addFlash('warning', '虚拟参赛已经开始或不存在，无法取消。');
            }
        } catch (\Doctrine\DBAL\Exception\RetryableException) {
            $this->addFlash('warning', '参赛信息正在更新，请重试。');
        }
        return $this->redirectToRoute('xmu_contests', [], Response::HTTP_SEE_OTHER);
    }

    // 预约后可能调整组别或补录历史参赛身份。原账号仍可取消预约、查看已提交的记录。
    private function participation(Request $request, int $cid): array
    {
        [$user, $team, $state] = $this->requireTeam($request);
        $contest = $this->practice->contest($cid);
        $state['official'] = isset($this->virtual->officialContestIds($team->getTeamid(), [$cid])[$cid]);
        $error = $state['official'] ? XmuVirtualService::ALREADY_OFFICIAL : $this->virtual->categoryError($contest, $team);
        if ($error) {
            $state['participationError'] = $error;
            $state['canSubmit'] = false;
        }
        return [$user, $team, $state, $contest];
    }

    private function pageData(Contest $contest, array $vp, array $state, float $now, string $tab): array
    {
        $duration = max(60.0, $vp['endtime'] - $vp['starttime']);
        $stage = $now < $vp['starttime'] ? 'upcoming' : ($now < $vp['endtime'] ? 'live' : 'finished');
        return [
            'contest' => $contest, 'current_team_contest' => $contest, 'vp' => $vp,
            'tab' => $stage === 'upcoming' ? 'problems' : $tab, 'stage' => $stage,
            'state' => $state, 'duration' => $duration, 'nowTs' => $now,
            'elapsed' => max(0.0, min($now - $vp['starttime'], $duration)),
        ];
    }

    #[Route('/{tab<problems|board|records>}', name: 'view', methods: ['GET'])]
    public function view(Request $request, int $cid, string $tab = 'problems'): Response
    {
        [, $team, $state, $contest] = $this->participation($request, $cid);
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
        $data = $this->pageData($contest, $vp, $state, $now, $tab);
        $stage = $data['stage'];
        if ($stage === 'live' && $state['official']) {
            throw $this->createAccessDeniedException(XmuVirtualService::ALREADY_OFFICIAL);
        }
        $data['team'] = $team;
        $data['submission_languages'] = [];
        if ($stage !== 'upcoming') {
            $problems = $this->practice->problems($contest);
            $data['problems'] = $problems;
            if ($tab === 'problems') {
                $data += $this->practice->problemData($contest);
                $data['stats'] = $this->boards->getVirtualProblemStats($contest, $this->virtual, $data['elapsed'], $now);
            } else {
                $data += $this->boards->getPracticeTwigData(
                    $contest, $this->virtual, $teamId, $stage === 'finished' ? null : $data['elapsed'], $now
                );
                if ($tab === 'board' && $stage === 'finished' && !empty($data['xmuHistory'])) {
                    $data['historyLinks'] = $this->history->links($contest);
                }
                if ($tab === 'records') {
                    $data['submissions'] = $this->virtual->submissionsForVirtual($vp['vpid']);
                }
                if ($request->isXmlHttpRequest()) {
                    $template = $tab === 'records' ? 'xmu/virtual/records_partial.html.twig' : 'partials/scoreboard.html.twig';
                    $resp = $this->render($template, $data);
                    $resp->headers->set('Cache-Control', 'private, no-store');
                    return $resp;
                }
                if ($stage === 'live') {
                    $data['refresh'] = [
                        'url' => $this->generateUrl('xmu_virtual_view', ['cid' => $cid, 'tab' => $tab]),
                        'after' => $tab === 'records' ? 10 : 15, 'ajax' => true,
                    ];
                }
            }
            if ($stage === 'live' && $state['canSubmit']) {
                $data['submission_languages'] = $this->practice->submissionLanguages($problems);
            }
        }

        $response = $this->render('xmu/virtual/view.html.twig', $data);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[Route('/problem/{pid<\d+>}', name: 'problem', methods: ['GET'])]
    public function problem(Request $request, int $cid, int $pid): Response
    {
        [, $team, $state, $contest] = $this->participation($request, $cid);
        $vp = $this->virtual->find($cid, $team->getTeamid());
        $now = Utils::now();
        if (!$vp || $now < $vp['starttime']) {
            throw $this->createAccessDeniedException('虚拟参赛尚未开始，暂不能查看题面。');
        }
        if ($now < $vp['endtime'] && $state['official']) {
            throw $this->createAccessDeniedException(XmuVirtualService::ALREADY_OFFICIAL);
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
        [$user, $team, $state, $contest] = $this->participation($request, $cid);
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
        if (isset($state['participationError'])) {
            throw $this->createAccessDeniedException($state['participationError']);
        }
        if (!$this->registration->isCurrent($teamId, 'vp', $cid, $now)) {
            throw $this->createAccessDeniedException(XmuContestRegistration::CONFLICT);
        }
        if (empty($state['canSubmit'])) {
            throw $this->createAccessDeniedException('请先完善个人资料后再提交代码。');
        }

        if (!$contest->getAllowSubmit()) {
            throw $this->createAccessDeniedException('该场比赛已暂停提交。');
        }
        $problems = array_filter(
            $this->practice->problems($contest),
            static fn($cp) => $cp->getAllowJudge()
        );
        if ($pid !== null && !isset($problems[$pid])) {
            throw $this->createNotFoundException('题目不存在或未开放提交。');
        }
        $languages = $this->practice->submissionLanguages($problems);
        $selectedPid = $pid;
        $selectedLang = null;
        $error = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('virtual-submit-' . $cid, (string)$request->request->get('_token'))) {
                throw $this->createAccessDeniedException('表单已过期，请刷新后再试。');
            }
            $selectedPid = $request->request->getInt('problem_id', $selectedPid ?? 0);
            $selectedLang = trim((string)$request->request->get('language', ''));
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
                    $url = $this->generateUrl('xmu_virtual_view', ['cid' => $cid, 'tab' => 'records']);
                    return $request->isXmlHttpRequest() ? $this->json(['url' => $url]) : $this->redirect($url, Response::HTTP_SEE_OTHER);
                } catch (DomainException $e) {
                    $error = $e->getMessage();
                }
            }
        }

        if ($error && $request->isXmlHttpRequest()) {
            return $this->json(['error' => $error], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $modal = $request->isXmlHttpRequest();
        $problem = isset($problems[$selectedPid]) ? $problems[$selectedPid]->getProblem() : null;
        $form = $this->forms->createNamed('submit_problem', XmuArchiveSubmitType::class, [], [
            'action' => $this->generateUrl('xmu_virtual_submit', ['cid' => $cid, 'pid' => $pid]),
            'csrf_token_id' => 'virtual-submit-' . $cid,
            'problems' => $problems, 'languages' => $languages, 'selected_problem' => $problem,
            'selected_language' => $languages[$selectedLang] ?? null, 'virtual' => true,
            'problem_separator' => $modal ? ' - ' : '. ',
        ]);
        if ($error) {
            $form->addError(new FormError($error));
        }
        $response = $this->render($modal ? 'team/submit_modal.html.twig' : 'xmu/virtual/submit.html.twig',
            $this->pageData($contest, $vp, $state, $now, 'submit') + [
                'submission_languages' => $languages, 'problem' => $problem, 'form' => $form,
                'validFilenameRegex' => SubmissionService::FILENAME_REGEX,
                'isPractice' => !$modal,
            ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[Route('/submission/{submitId<\d+>}', name: 'submission', methods: ['GET'])]
    public function submission(Request $request, int $cid, int $submitId): Response
    {
        [, $team, $state, $contest] = $this->participation($request, $cid);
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
        $data = $this->pageData($contest, $vp, $state, $now, 'records');
        $response = $this->render('xmu/virtual/submission.html.twig', $data + [
            'submission' => $row, 'files' => $files, 'showCompile' => $showCompile,
            'submission_languages' => !$request->isXmlHttpRequest() && $data['stage'] === 'live' && $state['canSubmit']
                ? $this->practice->submissionLanguages($this->practice->problems($contest)) : [],
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
