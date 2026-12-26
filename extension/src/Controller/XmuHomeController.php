<?php declare(strict_types=1);

namespace App\Controller;

use App\Service\XmuSeasonResults;
use App\Service\XmuSeasonSummary;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class XmuHomeController extends AbstractController
{
    #[Route('/', name: 'xmu_home', methods: ['GET'])]
    public function index(): Response
    {
        $recent = array_slice(XmuSeasonResults::all(), 0, 3, true);
        return $this->render('xmu/home.html.twig', [
            'seasons' => array_map(XmuSeasonSummary::totals(...), $recent),
        ]);
    }

    #[Route('/guide', name: 'xmu_guide', defaults: ['_xmu_public' => true], methods: ['GET'])]
    public function guide(): Response
    {
        return $this->render('xmu/guide.html.twig');
    }
}
