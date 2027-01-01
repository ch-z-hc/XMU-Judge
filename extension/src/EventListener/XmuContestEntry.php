<?php declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use App\Service\{DOMJudgeService, XmuPractice};
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\{JsonResponse, RedirectResponse};
use Symfony\Component\HttpKernel\Event\{ControllerArgumentsEvent, ControllerEvent, ResponseEvent};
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

    public const PAGES = [
        'team_index' => 'records', 'team_problems' => 'upsolve', 'team_scoreboard' => 'board',
        'public_index' => 'board', 'public_problems' => 'upsolve',
    ];

    public const PROBLEM_FILES = [
        'team_problem_statement', 'public_problem_statement', 'team_problem_sample_zip',
        'public_problem_sample_zip', 'team_problem_attachment', 'public_problem_attachment', 'team_clarification_by_prob',
    ];

    // 在原生参数解析之前限定当前比赛，再将场内题号交给 DOMjudge 的原控制器。
    #[AsEventListener(event: KernelEvents::CONTROLLER)]
    public function resolveProblem(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        $submit = $route === 'team_submit';
        $cell = in_array($route, ['public_submissions', 'public_submissions_data_cell'], true);
        if (!$submit && !$cell && !in_array($route, self::PROBLEM_FILES, true)) {
            return;
        }
        $field = $submit ? 'problem' : ($cell ? 'problemId' : 'probId');
        $label = $request->attributes->get($field);
        if ($label === null) {
            return;
        }
        $public = str_starts_with($route, 'public_');
        $contest = $this->dj->getCurrentContest($public ? null : $this->dj->getUser()?->getTeamId(), onlyPublic: $public);
        if (!$contest || (!$contest->getFreezeData()->started() && !$this->auth->isGranted('ROLE_JURY'))) {
            throw new NotFoundHttpException();
        }
        if ($request->query->has('cid') && $request->query->getInt('cid') !== $contest->getCid()) {
            throw new ConflictHttpException('比赛已切换，请重新打开题目。');
        }
        $cp = XmuPractice::byLabel($this->practice->problems($contest), (string)$label, $submit ? $request : null);
        $request->attributes->set($field, match (true) {
            $submit => $cp->getProblem(),
            $cell => $cp->getExternalId(),
            default => $cp->getProbid(),
        });
    }

    // 公开榜单的单格详情和静态榜单导出共用按场内题号索引的提交记录。
    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function labelScoreboard(ResponseEvent $event): void
    {
        $route = $event->getRequest()->attributes->get('_route');
        $response = $event->getResponse();
        if (!in_array($route, ['public_submissions_data_cell', 'public_submissions_data'], true)
            || !$response instanceof JsonResponse || !$response->isOk() || !$response->getContent()) {
            return;
        }
        $contest = $this->dj->getCurrentContest(onlyPublic: true);
        $labels = [];
        foreach ($contest ? $this->practice->problems($contest) : [] as $cp) {
            $labels['problem-' . $cp->getExternalId()] = 'problem-' . $cp->getShortname();
        }
        $data = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        foreach ($data['submissions'] as $team => $cells) {
            $data['submissions'][$team] = [];
            foreach ($cells as $key => $attempts) {
                if (isset($labels[$key])) {
                    $data['submissions'][$team][$labels[$key]] = $attempts;
                }
            }
        }
        $response->setData($data);
    }

    // 原生表单 POST 始终留在原提交路径。
    #[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, priority: -10)]
    public function selectContest(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();
        $route = (string)$request->attributes->get('_route');
        if (!$event->isMainRequest() || !$request->isMethod('GET') ||
            (!str_starts_with($route, 'public_') && !str_starts_with($route, 'team_')) ||
            $this->auth->isGranted('ROLE_JURY')) {
            return;
        }
        $user = $this->dj->getUser();
        $page = self::PAGES[$route] ?? null;
        $public = str_starts_with($route, 'public_');
        $submit = $route === 'team_submit';
        $choose = $this->urls->generate('xmu_contests');
        if ($page && !$request->isXmlHttpRequest() && $request->query->get('contests') === '1') {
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
            ? $this->urls->generate('xmu_after_form', $params + ['label' => $pid ? $this->practice->problems($contest)[$pid]->getShortname() : null])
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
