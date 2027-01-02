<?php declare(strict_types=1);

namespace App\Controller;

use App\Controller\Team\SubmissionController;
use App\Entity\{Clarification, Contest, Judging, JudgingRun, Language, Submission, User};
use App\EventListener\XmuSubmissionAccessListener;
use App\Service\{ConfigurationService, DOMJudgeService, XmuContestRegistration, XmuHistory, XmuPractice, XmuScoreboardService, XmuVirtualService};
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use ZipArchive;

final class XmuPracticeController extends AbstractController
{
    public function __construct(
        private readonly XmuPractice $practice,
        private readonly XmuContestRegistration $registration,
        private readonly XmuVirtualService $virtual,
        private readonly XmuHistory $history,
        private readonly XmuScoreboardService $boards,
        private readonly Connection $db,
        private readonly EntityManagerInterface $em,
        private readonly ConfigurationService $config,
    ) {}

    private function teamId(Contest $contest, Request $request): ?int
    {
        $state = $request->attributes->get('xmu');
        $user = $this->getUser();
        if (!$state || !$user instanceof User || !$user->getEnabled() || !$user->getTeam()?->getEnabled()
            || !$this->practice->matchesCategory($contest, $user->getTeam())) {
            return null;
        }
        return $user->getTeamId();
    }

    #[Route('/public/practice', name: 'xmu_after', methods: ['GET'])]
    public function archive(): Response
    {
        return $this->redirectToRoute('xmu_contests');
    }

    #[IsGranted('ROLE_TEAM')]
    #[Route('/public/tracker', name: 'xmu_tracker', methods: ['GET'])]
    public function tracker(Request $request): Response
    {
        $state = $request->attributes->get('xmu');
        if (!$state) {
            throw $this->createAccessDeniedException();
        }
        $teamId = $state['teamId'];
        $playing = [];
        $live = null;
        foreach ($this->registration->running($teamId) as $slot) {
            if ($slot['teamid'] !== $teamId) {
                continue;
            }
            if ($slot['mode'] === 'vp') {
                $playing[$slot['cid']] = true;
            } else {
                $live = $slot['cid'];
            }
        }
        $archive = $live === null ? $this->practice->archive($state['category']) : [];
        $contests = $this->practice->progress($archive, $teamId, $this->history->progress($archive));
        $response = $this->render('xmu/tracker.html.twig', compact('contests', 'playing', 'live'));
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[Route('/public/practice/{cid<\d+>}/problem/{label}', name: 'xmu_after_statement', methods: ['GET'])]
    public function statement(Request $request, int $cid, string $label): Response
    {
        $contest = $this->practice->contest($cid);
        $problems = $this->practice->problems($contest);
        $cp = XmuPractice::byLabel($problems, $label);
        if (!$cp->getProblem()->getProblemstatementType()) {
            throw $this->createNotFoundException();
        }
        if ($request->query->getBoolean('raw')) {
            return $cp->getProblem()->getProblemStatementStreamedResponse();
        }
        return $this->render('xmu/statement.html.twig', [
            'cp' => $cp,
            'statement' => XmuProblemViewController::prepareStatement($cp->getProblem()),
            'rawUrl' => $this->generateUrl('xmu_after_statement', ['cid' => $cid, 'label' => $label, 'raw' => 1]),
            'listUrl' => $this->generateUrl('xmu_after_view', ['cid' => $cid]),
        ]);
    }

    #[Route('/public/practice/{cid<\d+>}/replay-data', name: 'xmu_after_replay_data', methods: ['GET'])]
    public function replayData(Request $request, int $cid): JsonResponse
    {
        $contest = $this->practice->contest($cid);
        $teamId = $this->teamId($contest, $request);
        $user = $this->getUser();
        $viewerId = $teamId;
        if ($viewerId && $user instanceof User) {
            $slot = $this->history->userSlot($contest, $user);
            if ($slot !== null) {
                $viewerId = -$slot;
            }
        }
        $payload = $this->boards->getReplayData($contest, $this->virtual, $viewerId);
        return new JsonResponse($payload, 200, ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/public/practice/{cid<\d+>}/{tab<upsolve|board|records>}', name: 'xmu_after_view', methods: ['GET'])]
    public function view(Request $request, int $cid, string $tab = 'upsolve'): Response
    {
        $contest = $this->practice->contest($cid);
        $teamId = $this->teamId($contest, $request);
        $problems = $this->practice->problems($contest);
        $isAdmin = $this->isGranted('ROLE_ADMIN') || $this->isGranted('ROLE_JURY');
        $registeredLiveCid = $teamId && !$isAdmin
            ? ($this->registration->registeredLiveContestIds($teamId)[0] ?? null) : null;
        if ($tab === 'records' && $registeredLiveCid !== null) {
            throw $this->createAccessDeniedException(XmuSubmissionAccessListener::DENIED_MESSAGE);
        }
        $data = [
            'tab' => $tab, 'event' => $contest, 'problems' => $problems, 'teamId' => $teamId,
            'current_contest' => $contest, 'registeredLiveCid' => $registeredLiveCid,
            'submission_languages' => $registeredLiveCid === null ? $this->practice->submissionLanguages($problems) : [],
            'state' => $request->attributes->get('xmu'),
        ];
        $user = $this->getUser();
        if ($tab === 'board') {
            $data += $this->boards->getPracticeTwigData($contest, $this->virtual, $teamId);
            $data['xmuReplayUrl'] = $this->generateUrl('xmu_after_replay_data', ['cid' => $cid]);
            if (!empty($data['xmuHistory'])) {
                $data['historyLinks'] = $this->history->links($contest);
                if ($teamId && $user instanceof User && !isset($data['scoreboard']->getScores()[$teamId])) {
                    $historySlot = $this->history->userSlot($contest, $user);
                    if ($historySlot !== null && isset($data['scoreboard']->getScores()[-$historySlot])) {
                        $data['myTeamId'] = -$historySlot;
                    }
                }
            }
            if ($data['showTeamSubmissions'] && !$data['xmuStars']) {
                $data['resolution'] = $this->practice->resolution($contest, $data['scoreboard']);
            }
        } elseif ($tab === 'records' && $teamId) {
            $data += $this->boards->getPracticeTwigData($contest, $this->virtual, $teamId);
        }
        if ($tab === 'board' && $teamId && !empty($data['state']['canSubmit']) && $contest->getAllowSubmit()
            && ($isAdmin || !$this->practice->hasLiveContest())) {
            foreach ($this->practice->acceptedByProblem($problems, $teamId) as $problemId => $submissions) {
                foreach ($submissions as $id => $entry) {
                    $data['xmuCodes'][$entry['teamid']][$problemId] ??= $id;
                }
            }
        }
        if ($tab === 'records') {
            if ($teamId) {
                $data += $this->practice->submissionData($contest, $teamId, includeUpsolves: true);
                $team = $user->getTeam();
                $data['team'] = $team;
                $data['limitToTeams'] = [$team];
                $data['historySubmissions'] = [];
                if (!empty($data['xmuHistory']) && $user instanceof User) {
                    $historySlot = $this->history->userSlot($contest, $user);
                    $historyTeam = $historySlot !== null
                        ? ($data['scoreboard']->getScores()[-$historySlot]->team ?? null)
                        : null;
                    if ($historyTeam) {
                        $data['historySubmissions'] = $this->history->userSubmissions($contest, $user);
                        if (!isset($data['scoreboard']->getScores()[$teamId])) {
                            $data['limitToTeams'] = [$historyTeam];
                            $data['myTeamId'] = -$historySlot;
                        }
                    }
                }
                $data['clarifications'] = $this->em->createQueryBuilder()
                    ->from(Clarification::class, 'c')
                    ->leftJoin('c.problem', 'p')
                    ->select('c', 'p')
                    ->andWhere('c.contest = :contest')
                    ->andWhere('c.sender IS NULL')
                    ->andWhere('c.recipient = :team OR c.recipient IS NULL')
                    ->setParameter('contest', $contest)
                    ->setParameter('team', $team)
                    ->addOrderBy('c.submittime', 'DESC')
                    ->addOrderBy('c.clarid', 'DESC')
                    ->getQuery()
                    ->getResult();
                $data['clarificationRequests'] = $this->em->createQueryBuilder()
                    ->from(Clarification::class, 'c')
                    ->leftJoin('c.problem', 'p')
                    ->select('c', 'p')
                    ->andWhere('c.contest = :contest')
                    ->andWhere('c.sender = :team')
                    ->setParameter('contest', $contest)
                    ->setParameter('team', $team)
                    ->addOrderBy('c.submittime', 'DESC')
                    ->addOrderBy('c.clarid', 'DESC')
                    ->getQuery()
                    ->getResult();
                $data['categories'] = $this->config->get('clar_categories');
                if ($request->isXmlHttpRequest()) {
                    return $this->render('xmu/partials/practice_records.html.twig', $data);
                }
                $data['refresh'] = ['after' => 30, 'ajax' => true, 'url' => $this->generateUrl(
                    'xmu_after_view', ['cid' => $cid, 'tab' => 'records']
                )];
            }
        } elseif ($tab === 'upsolve') {
            $data += $this->practice->problemData($contest);
        }
        return $this->render('xmu/practice.html.twig', $data);
    }

    #[IsGranted('ROLE_TEAM')]
    #[Route('/team/practice/{cid<\d+>}/clarification/{clarId<\d+>}', name: 'xmu_after_clarification', methods: ['GET'])]
    public function clarification(Request $request, int $cid, int $clarId): Response
    {
        $contest = $this->practice->contest($cid);
        $teamId = $this->teamId($contest, $request);
        if (!$teamId) {
            throw $this->createNotFoundException();
        }
        if (!$this->isGranted('ROLE_ADMIN') && !$this->isGranted('ROLE_JURY')
            && $this->registration->hasRegisteredLiveContest($teamId)) {
            throw $this->createAccessDeniedException(XmuSubmissionAccessListener::DENIED_MESSAGE);
        }

        // 与赛后 Home 使用同一场次和队伍。广播回复的原提问可能只对另一队可见。
        $team = $this->getUser()->getTeam();
        $visible = static fn(Clarification $message): bool => $message->getContest()->getCid() === $cid
            && $team->canViewClarification($message)
            && ($message->getSender() === null || $message->getSender()->getTeamid() === $teamId);
        $message = $this->em->getRepository(Clarification::class)->findOneBy(['contest' => $contest, 'clarid' => $clarId]);
        if (!$message || !$visible($message)) {
            throw $this->createNotFoundException();
        }
        $parent = $message->getInReplyTo();
        $root = $parent && $visible($parent) ? $parent : $message;
        $response = $this->render('xmu/archived_clarification.html.twig', [
            'event' => $contest, 'tab' => 'records', 'team' => $team, 'clarification' => $root,
            'replies' => $root->getReplies()->filter($visible), 'categories' => $this->config->get('clar_categories'),
            'submission_languages' => $request->isXmlHttpRequest() ? []
                : $this->practice->submissionLanguages($this->practice->problems($contest)),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[IsGranted('ROLE_TEAM')]
    #[Route('/team/practice/{cid<\d+>}/{label}/history/{submitId<\d+>}/home', name: 'xmu_after_history_home', methods: ['GET'])]
    public function historyHome(Request $request, int $cid, string $label, int $submitId): Response
    {
        $contest = $this->practice->contest($cid);
        $download = $request->query->getBoolean('download');
        $allowDownload = (bool)$this->config->get('allow_team_submission_download');
        if (!$this->teamId($contest, $request) || ($download && !$allowDownload)) {
            throw $this->createNotFoundException();
        }
        $problems = $this->practice->problems($contest);
        $cp = XmuPractice::byLabel($problems, $label);
        $row = $this->history->homeSubmission($contest, $cp->getProbid(), $submitId, $download);
        if ($download) {
            if ($row['sourcecode'] === '') {
                throw $this->createNotFoundException();
            }
            return self::historyZip($cid, $submitId, $row['langid'], $row['sourcecode']);
        }

        // 仅为原生模板构造展示数据。历史编号不写入 Submission，也不走本机提交下载地址。
        $submission = (new Submission())->setContest($contest)->setContestProblem($cp)
            ->setLanguage((new Language())->setLangid($row['langid'])->setName($row['language']))
            ->setSubmittime($contest->getStarttime() + $row['rel_time']);
        $judging = (new Judging())->setSubmission($submission)->setValid(true)->setResult($row['result']);
        if ($row['time_ms'] !== null) {
            $judging->addRun((new JudgingRun())->setRuntime($row['time_ms'] / 1000));
        }
        $compile = (int)$this->config->get('show_compile');
        $show = !empty($row['diagnostics']) && ($compile === SubmissionController::ALWAYS_SHOW_COMPILE_OUTPUT
            || ($compile === SubmissionController::ONLY_SHOW_COMPILE_OUTPUT_ON_ERROR && $row['result'] === 'compiler-error'));
        if ($show) {
            $output = fopen('php://memory', 'r+');
            fwrite($output, $row['diagnostics']);
            rewind($output);
            $judging->setOutputCompile($output);
        }
        $response = $this->render($request->isXmlHttpRequest() ? 'team/submission_modal.html.twig' : 'team/submission.html.twig', [
            'event' => $contest, 'tab' => 'records', 'current_team_contest' => $contest, 'contest' => $contest,
            'judging' => $judging, 'verificationRequired' => false, 'showTooLateResult' => true,
            'showCompile' => $show, 'showSampleOutput' => false, 'size' => $show ? 'xl' : 'lg',
            'allowDownload' => $allowDownload && $row['source_size'] > 0,
            'xmuHistoryDownload' => $this->generateUrl('xmu_after_history_home', [
                'cid' => $cid, 'label' => $label, 'submitId' => $submitId, 'download' => 1,
            ]),
            'submission_languages' => $request->isXmlHttpRequest() ? []
                : $this->practice->submissionLanguages($problems),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    private static function historyZip(int $cid, int $submitId, string $langid, string $code): Response
    {
        // 旧站只保存单份源码，文件名不取自导入数据。
        $name = match ($langid) {
            'cpp', 'cpp23' => 'main.cpp', 'c' => 'main.c', 'java' => 'Main.java',
            'py2', 'py3' => 'main.py', 'kt', 'kotlin' => 'main.kt', default => 'main.txt',
        };
        $path = tempnam(sys_get_temp_dir(), 'xmu-history-');
        if ($path === false) {
            throw new \RuntimeException('无法创建临时提交包。');
        }
        try {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true || !$zip->addFromString($name, $code)
                || !$zip->close() || ($content = file_get_contents($path)) === false) {
                throw new \RuntimeException('无法生成提交包。');
            }
            return new Response($content, 200, [
                'Content-Type' => 'application/zip',
                'Content-Disposition' => "attachment; filename=\"history-$cid-$submitId.zip\"",
                'Cache-Control' => 'private, no-store',
            ]);
        } finally {
            unlink($path);
        }
    }

    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/team/practice/{cid<\d+>}/{label}/history/{submitId<\d+>}', name: 'xmu_after_history', methods: ['GET'])]
    public function history(int $cid, string $label, int $submitId): Response
    {
        $contest = $this->practice->contest($cid);
        $problems = $this->practice->problems($contest);
        $cp = XmuPractice::byLabel($problems, $label);
        $pid = $cp->getProbid();
        $data = $this->history->submission($contest, $pid, $submitId);
        $plainCid = $this->history->uniqueSubmissionCids([$submitId])[$pid][$submitId] ?? null;
        $response = $this->render('xmu/history.html.twig', $data + [
            'detailCid' => $plainCid === $cid ? null : $cid,
            'profileIds' => $this->practice->submitterProfiles([$data['selected']['teamid']]),
            'event' => $contest, 'tab' => 'board', 'cp' => $cp,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/team/practice/{cid<\d+>}/{label}/code/{submitId<\d+>}', name: 'xmu_after_code', methods: ['GET'])]
    public function code(Request $request, int $cid, string $label, int $submitId): Response
    {
        if (!$this->isGranted('ROLE_ADMIN') && !$this->isGranted('ROLE_JURY') && $this->practice->hasLiveContest()) {
            throw $this->createAccessDeniedException(XmuSubmissionAccessListener::DENIED_MESSAGE);
        }
        $contest = $this->practice->contest($cid);
        $teamId = $this->teamId($contest, $request);
        $state = $request->attributes->get('xmu');
        if (!$teamId || empty($state['canSubmit']) || !$contest->getAllowSubmit()) {
            throw $this->createAccessDeniedException();
        }
        $problems = $this->practice->problems($contest);
        $cp = XmuPractice::byLabel($problems, $label);
        $submissions = $this->practice->acceptedByProblem([$cp], $teamId)[$cp->getProbid()] ?? [];
        $selected = $submissions[$submitId] ?? throw $this->createNotFoundException();
        $files = $this->db->fetchAllAssociative(
            'SELECT filename, sourcecode FROM submission_file WHERE submitid = ? ORDER BY ranknumber', [$submitId]
        );
        if (!$files) {
            throw $this->createNotFoundException();
        }
        $response = $this->render('xmu/contest_code.html.twig', [
            'event' => $contest, 'tab' => 'board', 'cp' => $cp, 'selected' => $selected,
            'versions' => array_filter($submissions, static fn($s) => $s['teamid'] === $selected['teamid']),
            'files' => $files,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/team/contest/{cid<\d+>}/submission/{submitId<\d+>}/source', name: 'xmu_team_source', methods: ['GET'])]
    public function source(Request $request, DOMJudgeService $dj, int $cid, int $submitId): Response
    {
        // 待判或待审核时只读本人的源文件，不把隐藏的判定传给模板。
        $user = $this->getUser();
        $myTeamId = $user instanceof User ? $user->getTeamId() : null;
        if (!$this->isGranted('ROLE_ADMIN') && !$this->isGranted('ROLE_JURY') && $this->practice->hasLiveContest()) {
            $meta = $this->practice->submissionMeta($submitId);
            if ($myTeamId === null || ($meta !== null && $meta['teamid'] !== $myTeamId)) {
                throw $this->createAccessDeniedException(XmuSubmissionAccessListener::DENIED_MESSAGE);
            }
            $liveCids = $this->registration->registeredLiveContestIds($myTeamId);
            if ($liveCids !== [] && (!in_array($cid, $liveCids, true) || ($meta !== null && !in_array($meta['cid'], $liveCids, true)))) {
                throw $this->createAccessDeniedException(XmuSubmissionAccessListener::DENIED_MESSAGE);
            }
        }
        if (!$user instanceof User || !$user->getTeam()) {
            throw $this->createNotFoundException();
        }
        $current = $dj->getCurrentContest($user->getTeamId());
        $live = $current && $current->getCid() === $cid && $current->getFreezeData()->started()
            && !$current->getFreezeData()->stopped();
        $contest = $live ? $current : $this->practice->contest($cid);
        $teamId = $this->teamId($contest, $request);
        if (!$teamId) {
            throw $this->createNotFoundException();
        }
        $data = $this->practice->submissionData($contest, $teamId, $submitId, sourceOnly: true, includeUpsolves: !$live);
        if (!$live) {
            $data += [
                'event' => $contest, 'tab' => 'records',
                'submission_languages' => $request->isXmlHttpRequest() ? []
                    : $this->practice->submissionLanguages($this->practice->problems($contest)),
            ];
        }
        return $this->render($request->isXmlHttpRequest() ? 'team/submission_modal.html.twig' : 'team/submission.html.twig', $data);
    }

    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/team/practice/{cid<\d+>}/submission/{submitId<\d+>}', name: 'xmu_after_submission', methods: ['GET'])]
    public function submission(Request $request, int $cid, int $submitId): Response
    {
        $user = $this->getUser();
        $myTeamId = $user instanceof User ? $user->getTeamId() : null;
        if (!$this->isGranted('ROLE_ADMIN') && !$this->isGranted('ROLE_JURY') && $this->practice->hasLiveContest()) {
            $meta = $this->practice->submissionMeta($submitId);
            if ($myTeamId === null || ($meta !== null && $meta['teamid'] !== $myTeamId)) {
                throw $this->createAccessDeniedException(XmuSubmissionAccessListener::DENIED_MESSAGE);
            }
            $liveCids = $this->registration->registeredLiveContestIds($myTeamId);
            if ($liveCids !== [] && (!in_array($cid, $liveCids, true) || ($meta !== null && !in_array($meta['cid'], $liveCids, true)))) {
                throw $this->createAccessDeniedException(XmuSubmissionAccessListener::DENIED_MESSAGE);
            }
        }
        $contest = $this->practice->contest($cid);
        $teamId = $this->teamId($contest, $request);
        if (!$teamId) {
            throw $this->createNotFoundException();
        }
        $data = $this->practice->submissionData($contest, $teamId, $submitId, includeUpsolves: true);
        return $this->render($request->isXmlHttpRequest() ? 'team/submission_modal.html.twig' : 'team/submission.html.twig',
            $data + [
                'event' => $contest, 'tab' => 'records',
                'submission_languages' => $request->isXmlHttpRequest() ? []
                    : $this->practice->submissionLanguages($this->practice->problems($contest)),
            ]);
    }
}
