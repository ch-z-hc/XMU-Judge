<?php declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use App\Service\{DOMJudgeService, XmuPractice};
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\{ConflictHttpException, NotFoundHttpException};
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class XmuContestEntry
{
    public function __construct(
        private readonly DOMJudgeService $dj,
        private readonly XmuPractice $practice,
        private readonly UrlGeneratorInterface $urls,
        private readonly AuthorizationCheckerInterface $auth,
    ) {}

    private const PAGES = [
        'team_index' => 'records', 'team_problems' => 'upsolve', 'team_scoreboard' => 'board',
        'public_index' => 'board', 'public_problems' => 'upsolve',
    ];

    // 原生表单 POST 始终留在原提交路径。
    #[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, priority: -10)]
    public function selectContest(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();
        $route = (string)$request->attributes->get('_route');
        if (!$event->isMainRequest() || !$request->isMethod('GET') ||
            ($route !== 'root' && !str_starts_with($route, 'public_') && !str_starts_with($route, 'team_')) ||
            $this->auth->isGranted('ROLE_JURY')) {
            return;
        }
        $user = $this->dj->getUser();
        $page = self::PAGES[$route] ?? null;
        $public = str_starts_with($route, 'public_');
        $submit = $route === 'team_submit';
        $choose = $this->urls->generate('xmu_contests');
        if (($route === 'root' && (!$user || $this->auth->isGranted('ROLE_TEAM'))) ||
            ($page && !$request->isXmlHttpRequest() && $request->query->get('contests') === '1')) {
            $this->redirect($event, $choose);
            return;
        }
        if ((!$page && !$submit && !str_starts_with($route, 'team_problem') &&
             !str_starts_with($route, 'public_problem') && !in_array($route,
                ['team_contest_problemset', 'public_contest_problemset', 'team_clarification_by_prob'], true))
            || (!$public && (!$user instanceof User || !$request->attributes->get('xmu')))
            || ($route === 'public_index' && $request->query->has('static'))) {
            return;
        }

        $teamId = $public ? null : $user->getTeamId();
        $contest = $this->dj->getCurrentContest($teamId, onlyPublic: $public);
        $cid = $request->query->getInt('cid');
        if ($cid && $cid !== $contest?->getCid()) {
            if (!$page) {
                throw new ConflictHttpException('比赛已切换，请重新打开题目。');
            }
            $options = $this->dj->getCurrentContests($teamId, onlyPublic: $public);
            if (!isset($options[$cid])) {
                $archived = $this->dj->getContest($cid);
                if ($archived && $this->practice->available($archived) &&
                    ($public || $this->practice->matchesCategory($archived, $user->getTeam()))) {
                    $this->redirect($event, $this->urls->generate('xmu_after_view', ['cid' => $cid, 'tab' => $page]));
                    return;
                }
                $this->redirect($event, $choose);
                return;
            }
            $url = $this->urls->generate($route, ['cid' => $cid]);
            $this->redirect($event, $url, $cid);
            return;
        }
        if (!$contest) {
            if ($page && !$request->isXmlHttpRequest()) {
                $this->redirect($event, $choose);
            }
            return;
        }
        if ($submit) {
            $problem = $request->attributes->get('problem');
            $pid = is_object($problem) ? $problem->getProbid() : $problem;
            if (($request->query->has('teamId') && $request->query->getInt('teamId') !== $teamId)
                || !$contest->getFreezeData()->started()
                || ($pid && !$contest->getProblems()->exists(static fn($k, $cp) =>
                    $cp->getAllowSubmit() && $cp->getProbid() === (int)$pid))) {
                throw new NotFoundHttpException('请重新选择比赛和题目。');
            }
        }
        if ((!$page && !$submit) || !$this->practice->available($contest)) {
            return;
        }
        $params = ['cid' => $contest->getCid()];
        $url = $submit
            ? $this->urls->generate('xmu_after_form', $params + ['pid' => $pid])
            : $this->urls->generate('xmu_after_view', $params + ['tab' => $page]);
        $this->redirect($event, $url);
    }

    private function redirect(ControllerArgumentsEvent $event, string $url, ?int $cid = null): void
    {
        $response = new RedirectResponse($url);
        if ($cid !== null) {
            $this->dj->setCookie('domjudge_cid', (string)$cid, response: $response);
        }
        $event->setArguments([]);
        $event->setController(static fn() => $response);
    }
}
