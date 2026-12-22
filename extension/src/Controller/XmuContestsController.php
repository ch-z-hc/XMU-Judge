<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\Contest;
use App\Service\{DOMJudgeService, XmuPractice};
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;

final class XmuContestsController extends AbstractController
{
    #[Route('/public/contests', name: 'xmu_contests', methods: ['GET'])]
    public function index(Request $request, DOMJudgeService $dj, XmuPractice $practice, Connection $db): Response
    {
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

        return $this->render('xmu/contests.html.twig', [
            'entries' => array_intersect_key($events, $current) + $drafts + array_intersect_key($events, $ended),
            'archive' => $archive,
            'teamView' => $team !== null,
            'accountGroup' => $accountGroup,
            'canCreate' => $canCreate,
        ]);
    }
}
