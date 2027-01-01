<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\{Contest, User};
use App\Service\{DOMJudgeService, XmuContestCheck, XmuContestRegistration, XmuPractice};
use App\Utils\Utils;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use DomainException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class XmuContestsController extends AbstractController
{
    #[Route('/public/contests', name: 'xmu_contests', methods: ['GET'])]
    public function index(
        Request $request,
        DOMJudgeService $dj,
        XmuContestRegistration $registration,
        Connection $db
    ): Response {
        $identity = $request->attributes->get('xmu');
        $team = $identity ? $dj->getUser()?->getTeam() : null;
        $isAdmin = $this->isGranted('ROLE_ADMIN') || $this->isGranted('ROLE_JURY');
        $registered = [];
        $active = $dj->getCurrentContests(onlyPublic: true);
        $teamId = $team?->getTeamid();
        if ($teamId !== null) {
            $active += $dj->getCurrentContests($teamId);
        }
        $current = array_filter($active, static fn(Contest $c) => !$c->getFreezeData()->stopped());
        if ($teamId !== null && !$isAdmin) {
            $registered = $registration->registeredContestIds($teamId, array_keys($current));
            $current = $registration->visibleContests($teamId, $current, $registered);
        }
        uasort($current, static fn(Contest $a, Contest $b) =>
            [$a->getStarttime(), $a->getCid()] <=> [$b->getStarttime(), $b->getCid()]);

        $events = [];
        foreach ($current as $id => $contest) {
            $categories = $contest->getTeamCategories();
            $group = $categories->count() === 1 ? $categories->first()->getExternalid() : null;
            if (in_array($group, ['xmu-solo', 'xmu-team'], true)) {
                $events[$id] = ['group' => $group, 'contest' => $contest];
            }
        }

        $accountGroup = $team?->getCategory()?->getExternalid();
        $canCreate = $isAdmin;
        $registrationConflicts = [];
        if ($current && $teamId !== null && !$isAdmin) {
            $now = Utils::now();
            $schedule = $registration->schedule($teamId);
            foreach ($current as $cid => $contest) {
                if (!isset($registered[$cid]) && $contest->getStarttimeEnabled() && $registration::overlaps(
                    $schedule, max($now, $contest->getStarttime()), $contest->getEndtime()
                )) {
                    $registrationConflicts[$cid] = XmuContestRegistration::CONFLICT;
                }
            }
        }
        $drafts = [];
        if ($canCreate) {
            $rows = $db->fetchAllAssociative(
                'SELECT c.cid, c.name, c.starttime, c.endtime, c.is_locked AS locked,
                        (' . XmuContestCheck::EDITABLE_DRAFT . ') AS is_draft,
                        (SELECT tc.externalid FROM contestteamcategory ctc
                           JOIN team_category tc ON tc.categoryid = ctc.categoryid
                          WHERE ctc.cid = c.cid LIMIT 1) AS category
                   FROM contest c
                   LEFT JOIN xmu_contest_author a ON a.cid = c.cid
                  WHERE c.enabled = 0 AND c.shortname <> \'demo\'
                  ORDER BY c.starttime DESC, c.cid DESC'
            );
            foreach ($rows as $row) {
                $cid = (int)$row['cid'];
                $cat = (string)($row['category'] ?? 'xmu-solo');
                if (in_array($cat, ['xmu-solo', 'xmu-team'], true)) {
                    $drafts[$cid] = ['group' => $cat, 'draft' => $row];
                }
            }
        }

        $response = $this->render('xmu/contests.html.twig', [
            'entries' => $events + $drafts,
            'teamView' => $team !== null,
            'accountGroup' => $accountGroup,
            'canCreate' => $canCreate,
            'isAdmin' => $isAdmin,
            'registered' => $registered,
            'registrationConflicts' => $registrationConflicts,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[IsGranted('ROLE_TEAM')]
    #[Route('/team/current-contest', name: 'xmu_current_contest', methods: ['GET'])]
    public function current(
        Request $request,
        DOMJudgeService $dj,
        XmuPractice $practice,
        XmuContestRegistration $registration
    ): JsonResponse {
        $reply = static fn(array $body, int $status = 200) =>
            new JsonResponse($body, $status, ['Cache-Control' => 'private, no-store']);
        $identity = $request->attributes->get('xmu');
        if (empty($identity['canSubmit'])) {
            return $reply(['error' => 'forbidden'], 403);
        }
        $teamId = $identity['teamId'];
        $active = $registration->running($teamId);
        if (!$active) {
            return $reply(['error' => 'no_contest'], 404);
        }
        if (count($active) !== 1) {
            return $reply(['error' => 'conflict'], 409);
        }
        ['mode' => $mode, 'cid' => $cid, 'teamid' => $owner] = $active[0];
        if ($owner !== $teamId) {
            return $reply(['error' => 'switch_account'], 403);
        }
        $contest = $dj->getContest($cid);
        if (!$contest || !$contest->getAllowSubmit() || $contest->getTeamCategories()->count() !== 1
            || $contest->getTeamCategories()->first()->getExternalid() !== $identity['category']
            || ($mode === 'vp' ? !$practice->available($contest) : !isset($dj->getCurrentContests($teamId)[$cid]))) {
            return $reply(['error' => 'unavailable'], 403);
        }
        return $reply(compact('mode', 'cid', 'teamId'));
    }

    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/team/contests/{cid<\d+>}/register', name: 'xmu_contest_register', methods: ['POST'])]
    public function register(
        Request $request,
        int $cid,
        DOMJudgeService $dj,
        XmuContestRegistration $registration
    ): Response {
        if (!$this->isCsrfTokenValid('contest-register-' . $cid, (string)$request->request->get('_token'))) {
            throw $this->createAccessDeniedException('表单已过期，请刷新比赛列表后再试。');
        }
        $user = $this->getUser();
        $identity = $request->attributes->get('xmu');
        $team = $identity && $user instanceof User ? $user->getTeam() : null;
        if (!$team || !$user->getEnabled() || !$team->getEnabled()) {
            $this->addFlash('danger', '请使用已启用的参赛账号报名。');
            return $this->redirectToRoute('xmu_contests', [], Response::HTTP_SEE_OTHER);
        }

        $contest = $dj->getContest($cid);
        $now = Utils::now();
        if (!$contest || !$contest->getEnabled()
            || $contest->getActivatetime() === null || $contest->getActivatetime() > $now
            || ($contest->getDeactivatetime() !== null && $contest->getDeactivatetime() <= $now)
            || (!$contest->getPublic() && !$registration->isTeamListed($cid, $team->getTeamid()))) {
            throw $this->createNotFoundException();
        }
        if ($contest->getFreezeData()->stopped()) {
            $this->addFlash('warning', '比赛已结束。');
            return $this->redirectToRoute('xmu_problemset', [], Response::HTTP_SEE_OTHER);
        }

        $categories = $contest->getTeamCategories();
        $group = $categories->count() === 1 ? $categories->first()->getExternalid() : null;
        $accountGroup = $team->getCategory()?->getExternalid();
        if (!in_array($group, ['xmu-solo', 'xmu-team'], true)) {
            $this->addFlash('danger', '该比赛未设置有效的参赛组别。');
            return $this->redirectToRoute('xmu_contests', [], Response::HTTP_SEE_OTHER);
        }
        if ($accountGroup !== $group) {
            $this->addFlash(
                'danger',
                $group === 'xmu-team' ? '该比赛为团队赛，请使用队伍账号报名。' : '该比赛为个人赛，请使用个人账号报名。'
            );
            return $this->redirectToRoute('xmu_contests', [], Response::HTTP_SEE_OTHER);
        }

        try {
            $registration->register($cid, $team->getTeamid());
            $this->addFlash('success', '报名成功，现在可以进入比赛界面。');
        } catch (DomainException $e) {
            $this->addFlash('danger', $e->getMessage());
        } catch (RetryableException) {
            $this->addFlash('warning', '参赛信息正在更新，请重试。');
        }
        return $this->redirectToRoute('xmu_contests', [], Response::HTTP_SEE_OTHER);
    }
}
