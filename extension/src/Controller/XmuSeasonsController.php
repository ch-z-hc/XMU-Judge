<?php declare(strict_types=1);

namespace App\Controller;

use App\Service\XmuSeasonResults;
use App\Service\XmuSeasonSummary;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;

final class XmuSeasonsController extends AbstractController
{
    #[Route('/public/seasons', name: 'xmu_seasons', methods: ['GET'])]
    public function index(Request $request, XmuSeasonResults $results): Response
    {
        $seasons = XmuSeasonResults::all();
        $member = $request->query->getString('member');
        if (!$request->query->has('year') && $member === '') {
            return $this->render('public/xmu_season_index.html.twig', [
                'seasons' => array_map(XmuSeasonSummary::totals(...), $seasons),
            ]);
        }

        $year = $request->query->getInt('year', array_key_first($seasons) ?? 0);
        if (!isset($seasons[$year])) {
            throw $this->createNotFoundException('找不到该赛季。');
        }

        $events = $member === '' ? $seasons[$year] : XmuSeasonResults::byName($seasons, $member);
        if ($member !== '' && !$events) {
            throw $this->createNotFoundException('找不到该队员的参赛记录。');
        }
        return $this->render('public/xmu_seasons.html.twig', [
            'year' => $year,
            'hasExplicitYear' => $request->query->has('year'),
            'member' => $member,
            'profiles' => $results->awardProfiles(XmuSeasonSummary::profileEntries($seasons, fullHistory: true)),
            ...XmuSeasonSummary::table($events, history: $member !== ''),
        ]);
    }
}
