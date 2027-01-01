<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\{Clarification, Contest, User};
use App\EventListener\XmuSubmissionAccessListener;
use App\Service\{ConfigurationService, DOMJudgeService, XmuContestRegistration, XmuHistory, XmuPractice, XmuScoreboardService, XmuVirtualService};
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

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
        return $this->redirectToRoute('xmu_problemset');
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

    #[Route('/public/practice/{cid<\d+>}/problem/{pid<\d+>}', name: 'xmu_after_statement', methods: ['GET'])]
    public function statement(Request $request, int $cid, int $pid): Response
    {
        $contest = $this->practice->contest($cid);
        $problems = $this->practice->problems($contest);
        $cp = $problems[$pid] ?? null;
        if (!$cp || !$cp->getProblem()->getProblemstatementType()) {
            throw $this->createNotFoundException();
        }
        if ($request->query->getBoolean('raw')) {
            return $cp->getProblem()->getProblemStatementStreamedResponse();
        }

        $view = [
            'cp' => $cp,
            'statement' => XmuProblemViewController::prepareStatement($cp->getProblem()),
            'rawUrl' => $this->generateUrl('xmu_after_statement', ['cid' => $cid, 'pid' => $pid, 'raw' => 1]),
            'listUrl' => $this->generateUrl('xmu_after_view', ['cid' => $cid]),
        ];
        if ($request->query->getBoolean('statement')) {
            return $this->render('xmu/statement.html.twig', $view);
        }
        $teamId = $this->teamId($contest, $request);
        $state = $request->attributes->get('xmu');
        $registeredLiveCid = $teamId ? ($this->registration->registeredLiveContestIds($teamId)[0] ?? null) : null;
        $canSubmit = $teamId && !$registeredLiveCid && $state['canSubmit'] && $contest->getAllowSubmit();
        return $this->render('xmu/problem_view.html.twig', $view + $this->practice->problemData($contest) + [
            'archived' => true, 'teamView' => (bool)$state, 'event' => $contest, 'contest' => $contest,
            'current_contest' => $contest, 'problems' => $problems, 'registeredLiveCid' => $registeredLiveCid,
            'problemRoute' => 'xmu_after_statement', 'attachmentRoute' => 'xmu_after_attachment',
            'samplesUrl' => $this->generateUrl('xmu_after_samples', ['cid' => $cid, 'pid' => $pid]),
            'submitUrl' => $canSubmit && $cp->getAllowJudge()
                ? $this->generateUrl('xmu_after_form', ['cid' => $cid, 'pid' => $pid]) : null,
            'submission_languages' => $canSubmit ? $this->practice->submissionLanguages($problems) : [],
        ]);
    }

    #[Route('/public/practice/{cid<\d+>}/{tab<upsolve|board|records>}', name: 'xmu_after_view', methods: ['GET'])]
    public function view(Request $request, int $cid, string $tab = 'upsolve'): Response
    {
        $contest = $this->practice->contest($cid);
        $teamId = $this->teamId($contest, $request);
        $problems = $this->practice->problems($contest);
        $pid = $request->query->getInt('pid');
        if ($pid && !isset($problems[$pid])) {
            throw $this->createNotFoundException();
        }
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
                $data += $this->practice->submissionData($contest, $teamId);
                $team = $user->getTeam();
                $data['team'] = $team;
                $data['limitToTeams'] = [$team];
                $data['historySubmissions'] = [];
                if (!$data['submissions'] && !empty($data['xmuHistory']) && $user instanceof User) {
                    $historySlot = $this->history->userSlot($contest, $user);
                    $historyTeam = $historySlot !== null
                        ? ($data['scoreboard']->getScores()[-$historySlot]->team ?? null)
                        : null;
                    if ($historyTeam) {
                        $data['limitToTeams'] = [$historyTeam];
                        $data['myTeamId'] = -$historySlot;
                        $data['historySubmissions'] = $this->history->userSubmissions($contest, $user);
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
            if ($pid && $teamId && $registeredLiveCid === null && !empty($data['state']['canSubmit'])
                && $contest->getAllowSubmit() && $problems[$pid]->getAllowJudge()) {
                return $this->redirectToRoute('xmu_after_form', ['cid' => $cid, 'pid' => $pid]);
            }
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

    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/team/practice/{cid<\d+>}/{pid<\d+>}/history/{submitId<\d+>}', name: 'xmu_after_history', methods: ['GET'])]
    public function history(int $cid, int $pid, int $submitId): Response
    {
        $contest = $this->practice->contest($cid);
        $cp = $this->practice->problems($contest)[$pid] ?? throw $this->createNotFoundException();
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
    #[Route('/team/practice/{cid<\d+>}/{pid<\d+>}/code/{submitId<\d+>}', name: 'xmu_after_code', methods: ['GET'])]
    public function code(Request $request, int $cid, int $pid, int $submitId): Response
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
        $cp = $this->practice->problems($contest)[$pid] ?? null;
        $submissions = $cp ? ($this->practice->acceptedByProblem([$cp], $teamId)[$pid] ?? []) : [];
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
        $data = $this->practice->submissionData($contest, $teamId, $submitId, sourceOnly: true);
        if (!$live) {
            $data += ['event' => $contest, 'tab' => 'records'];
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
        $data = $this->practice->submissionData($contest, $teamId, $submitId);
        return $this->render($request->isXmlHttpRequest() ? 'team/submission_modal.html.twig' : 'team/submission.html.twig',
            $data + ['event' => $contest, 'tab' => 'records']);
    }

    #[IsGranted('ROLE_TEAM')]
    #[Route('/team/practice/{cid<\d+>}/{pid<\d+>}/upsolve', name: 'xmu_after_submit', methods: ['POST'])]
    public function submit(Request $request, int $cid, int $pid): Response
    {
        $contest = $this->practice->contest($cid);
        $teamId = $this->teamId($contest, $request);
        $state = $request->attributes->get('xmu');
        $user = $this->getUser();
        $cp = $this->practice->problems($contest)[$pid] ?? null;
        $post = $request->request;
        if (!$cp || !$teamId || empty($state['canSubmit']) || !$user instanceof User ||
            !$this->isCsrfTokenValid("practice_upsolve_{$cid}_{$pid}_{$teamId}_{$state['userId']}", $post->get('_token'))) {
            throw $this->createAccessDeniedException('请确认登录账号并重新打开提交窗口。');
        }
        if (!$this->isGranted('ROLE_ADMIN') && !$this->isGranted('ROLE_JURY')
            && $this->registration->hasRegisteredLiveContest($teamId)) {
            throw $this->createAccessDeniedException(XmuContestRegistration::LIVE_PROBLEMSET_SUBMIT_DENIED);
        }
        try {
            $sid = $this->practice->withLockedContest($contest, fn() =>
                $this->practice->upsolve($cp, $user, (string)$post->get('language'),
                    $request->files->get('file'), (string)$post->get('code'), trim((string)$post->get('entry'))));
            return $this->redirectToRoute('xmu_submission', ['submitId' => $sid]);
        } catch (DomainException $e) {
            $this->addFlash('danger', $e->getMessage());
            return $this->redirectToRoute('xmu_after_form', ['cid' => $cid, 'pid' => $pid]);
        }
    }
}
