<?php declare(strict_types=1);

namespace App\EventListener;

use App\Controller\API\{ClarificationController, ProblemController, ScoreboardController, SubmissionController};
use App\DataTransferObject\{AddSubmission, ClarificationPost};
use App\DataTransferObject\Scoreboard\Problem as ScoreboardProblem;
use App\Entity\{Clarification, Submission};
use Doctrine\DBAL\Connection;
use JMS\Serializer\EventDispatcher\{Events, EventSubscriberInterface, ObjectEvent};
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\{ControllerArgumentsEvent, ResponseEvent};
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

// 只适配选手的 API。评测机、评委、内部事件和导入导出仍用 DOMjudge 的标识。
final class XmuContestProblemApi implements EventSubscriberInterface
{
    public function __construct(
        private readonly Connection $db,
        private readonly RequestStack $requests,
        private readonly AuthorizationCheckerInterface $auth,
    ) {}

    #[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, priority: -12)]
    public function resolve(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();
        $controller = $event->getController();
        if (!$event->isMainRequest() || !$request->attributes->has('xmu') || !is_array($controller) || !is_object($controller[0])
            || !in_array($controller[0]::class, [
                ProblemController::class, SubmissionController::class, ClarificationController::class, ScoreboardController::class,
            ], true) || $this->auth->isGranted('ROLE_API_READER')) {
            return;
        }
        [$api, $action] = $controller;
        $request->attributes->set('_xmu_contest_api', true);
        $args = $event->getArguments();
        $problems = null;
        $resolve = function (mixed $label) use ($request, &$problems): array {
            if (!is_string($label) || $label === '') {
                throw new NotFoundHttpException('本场比赛没有这道题。');
            }
            $problems ??= $this->db->fetchAllAssociativeIndexed(
                'SELECT cp.shortname, p.externalid, cp.probid FROM contestproblem cp
                   JOIN contest c ON c.cid = cp.cid JOIN problem p ON p.probid = cp.probid
                  WHERE c.externalid = ? AND cp.allow_submit = 1', [$request->attributes->get('cid')]
            );
            return $problems[$label] ?? throw new NotFoundHttpException('本场比赛没有这道题。');
        };
        if ($api instanceof ProblemController && $request->isMethodSafe()) {
            $request->attributes->set('_xmu_problem_json', in_array($action, ['listAction', 'singleAction'], true));
            if ($request->attributes->has('id')) {
                $args[1] = $resolve($request->attributes->getString('id'))['externalid'];
            }
            if ($request->query->has('ids')) {
                $ids = array_map(static fn($id) => $resolve($id)['externalid'], $request->query->all('ids'));
                $request->query->set('ids', $ids);
            }
        } elseif (($args[0] ?? null) instanceof AddSubmission || ($args[0] ?? null) instanceof ClarificationPost) {
            $data = get_object_vars($args[0]);
            $label = $data['problem'] ?? $data['problemId'];
            if ($label !== null) {
                $data['problemId'] = $resolve($label)['externalid'];
                if ($args[0] instanceof AddSubmission) {
                    $data['problem'] = null;
                    $args[0] = new AddSubmission(...$data);
                } else {
                    $args[0] = new ClarificationPost(...$data);
                }
            }
        } elseif ($api instanceof ClarificationController && $request->query->has('problem')) {
            $request->query->set('problem', $resolve($request->query->getString('problem'))['probid']);
        }
        $event->setArguments($args);
    }

    // 题单的非严格格式还含有数字主键，文件链接也由上游按外部标识生成。
    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function problems(ResponseEvent $event): void
    {
        $response = $event->getResponse();
        if (!$event->getRequest()->attributes->get('_xmu_problem_json') || !$response->isOk()
            || !$response->getContent() || !str_contains((string)$response->headers->get('Content-Type'), 'json')) {
            return;
        }
        $data = json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR);
        foreach (is_array($data) ? $data : [$data] as $item) {
            unset($item->probid);
            $item->id = $item->label;
            foreach ([...($item->statement ?? []), ...($item->attachments ?? [])] as $file) {
                $file->href = preg_replace('~/problems/[^/]+/~', '/problems/' . rawurlencode($item->label) . '/', $file->href, 1);
            }
        }
        $response->setContent(json_encode($data, JSON_THROW_ON_ERROR));
    }

    public static function getSubscribedEvents(): array
    {
        return array_map(static fn(string $class) => [
            'event' => Events::POST_SERIALIZE, 'class' => $class, 'format' => 'json', 'method' => 'label',
        ], [Submission::class, Clarification::class, ScoreboardProblem::class]);
    }

    public function label(ObjectEvent $event): void
    {
        if (!$this->requests->getCurrentRequest()?->attributes->get('_xmu_contest_api')) {
            return;
        }
        $item = $event->getObject();
        $label = $item instanceof ScoreboardProblem ? $item->label : $item->getContestProblem()?->getShortname();
        if ($label !== null) {
            $event->getVisitor()->setData('problem_id', $label);
        }
    }
}
