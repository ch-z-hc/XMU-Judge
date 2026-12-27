<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\{Contest, ContestProblem, Problem};
use App\Service\{DOMJudgeService, XmuPractice, XmuStatementHtml};
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class XmuProblemViewController extends AbstractController
{
    public function __construct(
        private readonly DOMJudgeService $dj,
        private readonly XmuPractice $practice,
    ) {}

    /** @return array{mode: string, html?: string, srcdoc?: string, text?: string} */
    public static function prepareStatement(Problem $problem): array
    {
        return match (strtolower((string)$problem->getProblemstatementType())) {
            'pdf' => ['mode' => 'pdf'],
            'txt' => ['mode' => 'txt', 'text' => (string)$problem->getProblemstatement()],
            'html' => XmuStatementHtml::prepare((string)$problem->getProblemstatement()),
            default => ['mode' => 'empty'],
        };
    }

    #[IsGranted('ROLE_TEAM')]
    #[Route('/team/contest/{cid<\d+>}/problem/{pid<\d+>}', name: 'xmu_team_problem', methods: ['GET'])]
    public function teamProblem(Request $request, int $cid, int $pid): Response
    {
        $team = $this->dj->getUser()?->getTeam();
        $contest = $this->dj->getCurrentContest($team?->getTeamid());
        if (!$contest || $contest->getCid() !== $cid) {
            throw $this->createNotFoundException();
        }
        return $this->renderLive($request, $contest, $pid, true);
    }

    #[Route('/public/contest/{cid<\d+>}/problem/{pid<\d+>}', name: 'xmu_public_problem', methods: ['GET'])]
    public function publicProblem(Request $request, int $cid, int $pid): Response
    {
        $contest = $this->dj->getCurrentContest(onlyPublic: true);
        if (!$contest || $contest->getCid() !== $cid) {
            throw $this->createNotFoundException();
        }
        return $this->renderLive($request, $contest, $pid, false);
    }

    private function renderLive(Request $request, Contest $contest, int $pid, bool $teamView): Response
    {
        if (!$contest->getFreezeData()->started() && !$this->isGranted('ROLE_JURY')) {
            throw $this->createNotFoundException();
        }
        $problems = $this->practice->problems($contest);
        $cp = $problems[$pid] ?? throw $this->createNotFoundException();
        $problem = $cp->getProblem();
        if (!$problem->getProblemstatementType()) {
            throw $this->createNotFoundException();
        }

        $view = [
            'cp' => $cp,
            'statement' => self::prepareStatement($problem),
            'rawUrl' => $this->generateUrl($teamView ? 'team_problem_statement' : 'public_problem_statement',
                ['probId' => $pid, 'cid' => $contest->getCid()]),
            'listUrl' => $this->generateUrl($teamView ? 'team_problems' : 'public_problems', ['cid' => $contest->getCid()]),
        ];
        if ($request->query->getBoolean('statement')) {
            return $this->render('xmu/statement.html.twig', $view);
        }

        $identity = $request->attributes->get('xmu');
        $canSubmit = $teamView && (
            $this->isGranted('ROLE_JURY')
            || (!$contest->getFreezeData()->stopped() && !empty($identity['canSubmit']) && $contest->getAllowSubmit())
        );

        return $this->render('xmu/problem_view.html.twig', $view + [
            'archived' => false,
            'teamView' => $teamView,
            'contest' => $contest,
            'current_contest' => $contest,
            'problems' => $problems,
            'samplesUrl' => $this->generateUrl($teamView ? 'team_problem_sample_zip' : 'public_problem_sample_zip', ['probId' => $pid]),
            'attachmentRoute' => $teamView ? 'team_problem_attachment' : 'public_problem_attachment',
            'problemRoute' => $teamView ? 'xmu_team_problem' : 'xmu_public_problem',
            'submitUrl' => $canSubmit
                ? $this->generateUrl('team_submit', [
                    'problem' => $pid,
                    'cid' => $contest->getCid(),
                    'teamId' => $this->dj->getUser()?->getTeam()?->getTeamid() ?? 0,
                ])
                : null,
        ] + $this->practice->problemData($contest));
    }
}
