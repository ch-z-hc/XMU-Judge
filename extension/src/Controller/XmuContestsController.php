<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\{Contest, User};
use App\Service\{DOMJudgeService, XmuContestRegistration, XmuPractice, XmuVirtualService};
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class XmuContestsController extends AbstractController
{
    #[Route('/public/contests', name: 'xmu_contests', methods: ['GET'])]
    public function index(
        Request $request,
        DOMJudgeService $dj,
        XmuPractice $practice,
        XmuContestRegistration $registration,
        XmuVirtualService $virtual,
        Connection $db
    ): Response {
        $identity = $request->attributes->get('xmu');
        $team = $identity ? $dj->getUser()?->getTeam() : null;
        $active = $dj->getCurrentContests(onlyPublic: true);
        if ($team) {
            $active += $dj->getCurrentContests($team->getTeamid());
        }
        $archive = $practice->archive();
        $current = $ended = [];
        foreach ($archive + $active as $id => $contest) {
            if ($contest->getFreezeData()->stopped()) {
                $ended[$id] = $contest;
            } else {
                $current[$id] = $contest;
            }
        }
        $sort = static fn(Contest $a, Contest $b) => [$a->getStarttime(), $a->getCid()] <=> [$b->getStarttime(), $b->getCid()];
        uasort($current, $sort);
        uasort($ended, static fn(Contest $a, Contest $b) => $sort($b, $a));

        $events = [];
        foreach ($current + $ended as $id => $contest) {
            $categories = $contest->getTeamCategories();
            $group = $categories->count() === 1 ? $categories->first()->getExternalid() : null;
            if (in_array($group, ['xmu-solo', 'xmu-team'], true)) {
                $events[$id] = ['group' => $group, 'contest' => $contest];
            }
        }

        $accountGroup = $team?->getCategory()?->getExternalid();
        $isAdmin = $this->isGranted('ROLE_ADMIN') || $this->isGranted('ROLE_JURY');
        $canCreate = $isAdmin;
        $hasLiveContest = $practice->hasLiveContest();
        $registered = $team && !$isAdmin
            ? $registration->registeredContestIds($team->getTeamid(), array_keys($current))
            : [];
        $endedIds = array_keys($ended);
        $officialEnded = $team && !$isAdmin
            ? $virtual->officialContestIds($team->getTeamid(), $endedIds)
            : [];
        $virtualStates = $team && !$isAdmin
            ? $virtual->teamVirtualStates($team->getTeamid(), $endedIds)
            : [];
        $drafts = [];
        if ($canCreate) {
            $rows = $db->fetchAllAssociative(
                'SELECT c.cid, c.name, c.starttime, c.endtime, c.enabled, a.published_at,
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
                if (!$row['enabled'] && in_array($cat, ['xmu-solo', 'xmu-team'], true)) {
                    $drafts[$cid] = ['group' => $cat, 'draft' => $row];
                }
            }
        }

        $response = $this->render('xmu/contests.html.twig', [
            'entries' => array_intersect_key($events, $current) + $drafts + array_intersect_key($events, $ended),
            'archive' => $archive,
            'teamView' => $team !== null,
            'accountGroup' => $accountGroup,
            'canCreate' => $canCreate,
            'isAdmin' => $isAdmin,
            'hasLiveContest' => $hasLiveContest,
            'registered' => $registered,
            'officialEnded' => $officialEnded,
            'virtualStates' => $virtualStates,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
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
        if (!$contest || !$contest->getEnabled()) {
            throw $this->createNotFoundException();
        }
        if ($contest->getFreezeData()->stopped()) {
            $this->addFlash('warning', '该比赛已结束，无需报名，可直接进入查看。');
            return $this->redirectToRoute('xmu_contests', [], Response::HTTP_SEE_OTHER);
        }

        $categories = $contest->getTeamCategories();
        $group = $categories->count() === 1 ? $categories->first()->getExternalid() : null;
        $accountGroup = $team->getCategory()?->getExternalid();
        if (!in_array($group, ['xmu-solo', 'xmu-team'], true) || $accountGroup !== $group) {
            $this->addFlash(
                'danger',
                $group === 'xmu-team' ? '该比赛为团队赛，请使用队伍账号报名。' : '该比赛为个人赛，请使用个人账号报名。'
            );
            return $this->redirectToRoute('xmu_contests', [], Response::HTTP_SEE_OTHER);
        }

        $registration->register($cid, $team->getTeamid());
        $this->addFlash('success', '报名成功，现在可以进入比赛界面。');
        return $this->redirectToRoute('xmu_contests', [], Response::HTTP_SEE_OTHER);
    }
}
