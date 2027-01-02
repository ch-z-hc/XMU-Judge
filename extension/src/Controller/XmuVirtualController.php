<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\{Contest, User};
use App\Form\Type\XmuArchiveSubmitType;
use App\Service\{ConfigurationService, SubmissionService, XmuContestRegistration, XmuHistory, XmuPractice, XmuScoreboardService, XmuVirtualService};
use App\Utils\Scoreboard\Filter;
use App\Utils\Utils;
use Doctrine\DBAL\Connection;
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\{FormError, FormFactoryInterface};
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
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

    // 兼容旧链接和命令行客户端的未开赛判断。访问旧地址或提交旧预约表单都不能启动计时。
    #[Route('/setup', name: 'setup', methods: ['GET', 'POST'])]
    public function setup(Request $request, int $cid): Response
    {
        [, $team] = $this->requireTeam($request);
        if ($this->virtual->find($cid, $team->getTeamid()) !== null) {
            return $this->redirectToRoute('xmu_virtual_view', ['cid' => $cid], Response::HTTP_SEE_OTHER);
        }
        if ($request->isMethod('POST')) {
            $this->addFlash('info', '请在比赛列表点击「虚拟参赛」，确认后开始计时。');
        }
        return $this->redirectToRoute('xmu_contests', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/start', name: 'start', methods: ['POST'])]
    public function start(Request $request, int $cid): Response
    {
        [$user, $team, $state] = $this->requireTeam($request);
        if (!$this->isCsrfTokenValid('virtual-start-' . $cid, (string)$request->request->get('_token'))) {
            throw $this->createAccessDeniedException('表单已过期，请刷新比赛列表后再试。');
        }
        // 旧标签页的表单不含确认按钮，不能直接启动计时。
        if ($request->request->get('confirm') !== '1') {
            $this->addFlash('info', '请在比赛列表确认开始虚拟参赛。');
            return $this->redirectToRoute('xmu_contests', [], Response::HTTP_SEE_OTHER);
        }
        $contest = $this->practice->contest($cid);
        $teamId = $team->getTeamid();
        try {
            if (!$this->virtual->find($cid, $teamId)) {
                if (!empty($state['needsProfile'])) {
                    $this->addFlash('warning', '请先完善个人资料，以便核对参赛记录。');
                    return $this->redirectToRoute('xmu_contests', [], Response::HTTP_SEE_OTHER);
                }
                $this->virtual->create($contest, $user, null);
            }
            return $this->redirectToRoute('xmu_virtual_view', ['cid' => $cid], Response::HTTP_SEE_OTHER);
        } catch (DomainException $e) {
            // 并发点击只进入已创建的场次，不重置开赛时间。
            if ($this->virtual->find($cid, $teamId)) {
                return $this->redirectToRoute('xmu_virtual_view', ['cid' => $cid], Response::HTTP_SEE_OTHER);
            }
            $this->addFlash('warning', $e->getMessage());
        } catch (\Doctrine\DBAL\Exception\RetryableException) {
            $this->addFlash('warning', '参赛信息正在更新，请重试。');
        }
        return $this->redirectToRoute('xmu_contests', [], Response::HTTP_SEE_OTHER);
    }

    private function missingParticipation(int $cid, bool $empty): Response
    {
        if ($empty) {
            $this->addFlash('info', '本次虚拟参赛没有提交，已自动结束。你可以重新参加。');
            return $this->redirectToRoute('xmu_contests');
        }
        return $this->redirectToRoute('xmu_virtual_setup', ['cid' => $cid]);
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
        // 显示时间使用独立副本。回放查询仍基于原比赛，不改写托管实体。
        $clock = (clone $contest)->setStarttime($vp['starttime'])->setEndtime((string)$vp['endtime'])
            ->setUnfreezetime($vp['endtime']);
        if ($contest->getFreezetime() !== null) {
            $clock->setFreezetime((string)($vp['starttime'] + ($contest->getFreezetime() - $contest->getStarttime())));
        }
        return [
            'contest' => $clock, 'current_team_contest' => $clock, 'current_contest' => $clock, 'vp' => $vp,
            'replayOffset' => $vp['starttime'] - $contest->getStarttime(),
            'tab' => $stage === 'upcoming' && $tab === 'problems' ? 'records' : $tab, 'stage' => $stage,
            'state' => $state, 'duration' => $duration, 'nowTs' => $now,
            'elapsed' => max(0.0, min($now - $vp['starttime'], $duration)),
        ];
    }

    #[Route('/{tab<problems|board|records>}', name: 'view', methods: ['GET'])]
    public function view(Request $request, int $cid, string $tab = 'problems'): Response
    {
        [, $team, $state, $contest] = $this->participation($request, $cid);
        if ($tab === 'board' && !$this->config->get('enable_ranking')) {
            throw new BadRequestHttpException('Scoreboard is not available.');
        }
        $teamId = $team->getTeamid();
        $pruned = $this->virtual->pruneEmptyFinished($cid, $teamId);
        $vp = $this->virtual->find($cid, $teamId);
        if (!$vp) {
            return $this->missingParticipation($cid, $pruned > 0);
        }

        $now = Utils::now();
        $data = $this->pageData($contest, $vp, $state, $now, $tab);
        $stage = $data['stage'];
        if ($stage === 'live' && $state['official']) {
            throw $this->createAccessDeniedException(XmuVirtualService::ALREADY_OFFICIAL);
        }
        $data['team'] = $team;
        $data['submission_languages'] = [];
        if ($stage === 'upcoming') {
            $data += ['scoreboard' => null, 'groupedAffiliations' => []];
        } else {
            $problems = $this->practice->problems($contest);
            $data['problems'] = $problems;
            if ($tab === 'problems') {
                $data += $this->practice->problemData($contest);
                $data['stats'] = $this->boards->getVirtualProblemStats(
                    $contest, $this->virtual, $data['elapsed'], $now, $data['duration']
                );
                foreach ($this->practice->publicClarifications($contest, $data['elapsed']) as $notice) {
                    if ($notice->getProblemId() !== null) {
                        $data['clarifications'][$notice->getProblemId()][] = $notice;
                    }
                }
            } else {
                $filter = $tab === 'board' ? $this->scoreFilter($request) : null;
                $data += $this->boards->getPracticeTwigData(
                    $contest, $this->virtual, $teamId, $stage === 'finished' ? null : $data['elapsed'], $now, $filter,
                    $data['duration']
                );
                if ($tab === 'board' && $stage === 'finished') {
                    $data['xmuReplayUrl'] = $this->generateUrl('xmu_after_replay_data', ['cid' => $cid]);
                    if (!empty($data['xmuHistory'])) {
                        $data['historyLinks'] = $this->history->links($contest);
                    }
                }
                if ($tab === 'records') {
                    // 正式赛只在完整榜单高亮本队，Home 的单行概要不额外着色。
                    unset($data['myTeamId']);
                    $data += $this->practice->submissionData($contest, $teamId, vpid: $vp['vpid']);
                    $data['limitToTeams'] = [$team];
                    $data['clarifications'] = $this->practice->publicClarifications($contest, $data['elapsed']);
                    $data['clarificationRequests'] = [];
                    $data['categories'] = $this->config->get('clar_categories');
                }
                if ($request->isXmlHttpRequest()) {
                    $template = $tab === 'records' ? 'xmu/virtual/records_partial.html.twig' : 'partials/scoreboard.html.twig';
                    $resp = $this->render($template, $data);
                    $resp->headers->set('Cache-Control', 'private, no-store');
                    return $resp;
                }
                if ($stage === 'live') {
                    $data['refresh'] = [
                        'url' => $this->generateUrl('xmu_virtual_view', ['cid' => $cid, 'tab' => $tab] +
                            ($filter && $filter->getFilteredOn() ? (array)$filter : [])),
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

    // 榜单筛选留在本次回放的 URL 内，不读写正式赛的筛选 Cookie。
    private function scoreFilter(Request $request): Filter
    {
        if ($request->query->has('clear')) {
            return new Filter();
        }
        $values = static fn(string $key) => array_filter($request->query->all($key), 'is_string');
        return new Filter(
            array_map('intval', $values('affiliations')), $values('countries'), array_map('intval', $values('categories'))
        );
    }

    #[Route('/problem/{label}', name: 'problem', methods: ['GET'])]
    public function problem(Request $request, int $cid, string $label): Response
    {
        [, $team, $state, $contest] = $this->participation($request, $cid);
        $vp = $this->virtual->find($cid, $team->getTeamid());
        $now = Utils::now();
        if (!$vp) {
            if ($this->practice->available($contest)) {
                $this->addFlash('info', '本次虚拟参赛没有提交，已自动结束，已切换为赛后查看题面。');
                return $this->redirectToRoute('xmu_after_statement', [
                    'cid' => $cid,
                    'label' => $label,
                    ...($request->query->getBoolean('raw') ? ['raw' => 1] : []),
                ], Response::HTTP_SEE_OTHER);
            }
            throw $this->createAccessDeniedException('虚拟参赛不存在或已结束，请返回比赛列表查看。');
        }
        if ($now < $vp['starttime']) {
            throw $this->createAccessDeniedException('虚拟参赛尚未开始，暂不能查看题面。');
        }
        if ($now < $vp['endtime'] && $state['official']) {
            throw $this->createAccessDeniedException(XmuVirtualService::ALREADY_OFFICIAL);
        }
        $problems = $this->practice->problems($contest);
        $cp = XmuPractice::byLabel($problems, $label);
        if (!$cp->getProblem()->getProblemstatementType()) {
            throw $this->createNotFoundException();
        }
        if ($request->query->getBoolean('raw')) {
            $resp = $cp->getProblem()->getProblemStatementStreamedResponse();
            $resp->headers->set('Cache-Control', 'private, no-store');
            return $resp;
        }
        $view = [
            'cp' => $cp,
            'statement' => XmuProblemViewController::prepareStatement($cp->getProblem()),
            'rawUrl' => $this->generateUrl('xmu_virtual_problem', ['cid' => $cid, 'label' => $label, 'raw' => 1]),
            'listUrl' => $this->generateUrl('xmu_virtual_view', ['cid' => $cid, 'tab' => 'problems']),
        ];
        $template = 'xmu/statement.html.twig';
        if (!$request->query->getBoolean('statement')) {
            $template = 'xmu/problem_view.html.twig';
            $canSubmit = $now < $vp['endtime'] && $state['canSubmit'] && $contest->getAllowSubmit() && $cp->getAllowJudge();
            $view += $this->pageData($contest, $vp, $state, $now, 'problems') + $this->practice->problemData($contest) + [
                'archived' => true, 'teamView' => true, 'problems' => $problems,
                'samplesUrl' => $this->generateUrl('xmu_after_samples', ['cid' => $cid, 'label' => $label]),
                'attachmentRoute' => 'xmu_after_attachment', 'problemRoute' => 'xmu_virtual_problem',
                'submitUrl' => $canSubmit ? $this->generateUrl('xmu_virtual_submit', ['cid' => $cid, 'label' => $label]) : null,
                'submission_languages' => $canSubmit ? $this->practice->submissionLanguages($problems) : [],
            ];
        }
        $response = $this->render($template, $view);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[Route('/clarification/{clarId<\d+>}', name: 'clarification', methods: ['GET'])]
    #[Route('/problem/{label}/clarifications', name: 'problem_clarifications', methods: ['GET'])]
    #[Route('/updates', name: 'updates', methods: ['GET'])]
    public function clarification(Request $request, int $cid, ?int $clarId = null, ?string $label = null): Response
    {
        [, $team, $state, $contest] = $this->participation($request, $cid);
        $vp = $this->virtual->find($cid, $team->getTeamid());
        $now = Utils::now();
        if (!$vp || $now < $vp['starttime'] || ($now < $vp['endtime'] && $state['official'])) {
            throw $this->createAccessDeniedException();
        }
        $data = $this->pageData($contest, $vp, $state, $now, $label === null ? 'records' : 'problems');
        $notices = $this->practice->publicClarifications($contest, $data['elapsed']);
        if ($clarId === null && $label === null) {
            // 通知只使用回放中刚发布的公开摘要，不触发正式赛的已读操作。
            $items = [];
            foreach ($notices as $notice) {
                if ($notice->getSubmittime() >= $contest->getStarttime() + $data['elapsed'] - 30) {
                    $items[] = [
                        'id' => $notice->getClarid(), 'body' => $notice->getSummary(),
                        'url' => $this->generateUrl('xmu_virtual_clarification', ['cid' => $cid, 'clarId' => $notice->getClarid()]),
                    ];
                }
            }
            return $this->json($items, headers: ['Cache-Control' => 'private, no-store']);
        }

        $problems = $this->practice->problems($contest);
        if ($label !== null) {
            $data['problem'] = XmuPractice::byLabel($problems, $label)->getProblem();
            $pid = $data['problem']->getProbid();
            $data['clarifications'] = array_filter($notices, static fn($notice) => $notice->getProblemId() === $pid);
        } else {
            $data['clarification'] = $notices[$clarId] ?? throw $this->createNotFoundException();
        }
        $data['team'] = $team;
        $data['categories'] = $this->config->get('clar_categories');
        $data['submission_languages'] = !$request->isXmlHttpRequest() && $data['stage'] === 'live' && $state['canSubmit']
            ? $this->practice->submissionLanguages($problems) : [];
        $response = $this->render('xmu/virtual/clarification.html.twig', $data);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    // 已发布的 submit 客户端按旧 HTML 读取题号、回执和判定。只区分显示格式和轮询，不影响权限。
    private function isSubmitClient(Request $request): bool
    {
        return str_starts_with((string)$request->headers->get('User-Agent'), 'XMUOJ-Submit/');
    }

    #[Route('/submit/{label}', name: 'submit', methods: ['GET', 'POST'])]
    public function submit(Request $request, int $cid, ?string $label = null): Response
    {
        [$user, $team, $state, $contest] = $this->participation($request, $cid);
        $teamId = $team->getTeamid();
        $pruned = $this->virtual->pruneEmptyFinished($cid, $teamId);
        $vp = $this->virtual->find($cid, $teamId);
        if (!$vp) {
            return $this->missingParticipation($cid, $pruned > 0);
        }
        $now = Utils::now();
        if ($now < $vp['starttime']) {
            throw $this->createAccessDeniedException('虚拟参赛尚未开始，无法提交代码。');
        }
        if ($now >= $vp['endtime']) {
            throw $this->createAccessDeniedException('本场虚拟参赛已结束，请从原比赛补题。');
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
        $languages = $this->practice->submissionLanguages($problems);
        $cp = $label === null ? null : XmuPractice::byLabel($problems, $label, $request);
        $selectedLang = null;
        $error = null;

        // 旧窗口不能把前一场未交出的程序计入重新开始的虚拟赛。
        $intent = sprintf('virtual-submit-%d-%d-%d-%d', $user->getUserid(), $teamId, $cid, $vp['vpid']);
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid($intent, (string)$request->request->get('_token'))) {
                throw $this->createAccessDeniedException('表单已过期，请刷新后再试。');
            }
            $selected = $request->request->getString('problem_id');
            $cp = $selected === '' ? null : XmuPractice::byLabel($problems, $selected, $request);
            $selectedLang = trim((string)$request->request->get('language', ''));
            if ($selectedLang === 'cpp' && XmuPractice::legacyClient($request)) {
                $selectedLang = 'cpp23';
            }
            $code = (string)$request->request->get('code', '');
            $entry = trim((string)$request->request->get('entry_point', ''));
            $file = $request->files->get('file');
            if (!$file instanceof UploadedFile) {
                $file = null;
            }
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
                    $this->addFlash('success', $this->isSubmitClient($request)
                        ? "已提交（#{$submitId}），正在评测。" : 'Submission done! Watch for the verdict in the list below.');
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
        $problem = $cp?->getProblem();
        $form = $this->forms->createNamed('submit_problem', XmuArchiveSubmitType::class, [], [
            'action' => $this->generateUrl('xmu_virtual_submit', ['cid' => $cid, 'label' => $label]),
            'csrf_token_id' => $intent,
            'problems' => $problems, 'languages' => $languages, 'selected_problem' => $problem,
            'selected_language' => $languages[$selectedLang] ?? null, 'virtual' => true, 'client' => $request,
            'problem_separator' => $this->isSubmitClient($request) ? '. ' : ' - ',
        ]);
        if ($error) {
            $form->addError(new FormError($error));
        }
        $response = $this->render($modal ? 'team/submit_modal.html.twig' : 'xmu/virtual/submit.html.twig',
            $this->pageData($contest, $vp, $state, $now, 'submit') + [
                'submission_languages' => $languages, 'problem' => $problem, 'form' => $form,
                'validFilenameRegex' => SubmissionService::FILENAME_REGEX,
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
        $now = Utils::now();
        $data = $this->pageData($contest, $vp, $state, $now, 'records');
        $data['submitClient'] = $this->isSubmitClient($request);
        $data += $this->practice->submissionData(
            $contest, $team->getTeamid(), $submitId, vpid: $vp['vpid'], markSeen: !$data['submitClient']
        );
        $modal = $request->isXmlHttpRequest();
        $data['submission_languages'] = !$modal && $data['stage'] === 'live' && $state['canSubmit']
            ? $this->practice->submissionLanguages($this->practice->problems($contest)) : [];
        $response = $this->render($modal ? 'team/submission_modal.html.twig' : 'xmu/virtual/submission.html.twig', $data);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
