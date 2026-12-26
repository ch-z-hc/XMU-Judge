<?php declare(strict_types=1);

namespace App\Controller;

use App\Service\DOMJudgeService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_JURY')]
final class XmuJuryToolsController extends AbstractController
{
    // 原生切换器会返回来源页，比赛列表的行内入口要直接进入所选比赛的榜单。
    #[Route('/jury/contests/{contestId<\d+>}/scoreboard', name: 'jury_xmu_contest_scoreboard', methods: ['GET'])]
    public function scoreboard(int $contestId, DOMJudgeService $dj): Response
    {
        if (!isset($dj->getCurrentContests()[$contestId])) {
            throw $this->createNotFoundException('该场比赛已不在可选范围内。');
        }

        $response = $this->redirectToRoute('jury_scoreboard');
        return $dj->setCookie('domjudge_cid', (string)$contestId, response: $response);
    }

    #[Route('/jury/tools', name: 'jury_xmu_tools', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('xmu/jury/tools.html.twig');
    }
}
