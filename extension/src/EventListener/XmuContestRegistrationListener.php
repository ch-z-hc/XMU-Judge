<?php declare(strict_types=1);

namespace App\EventListener;

use App\Entity\{Contest, User};
use App\Service\{DOMJudgeService, XmuContestRegistration};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class XmuContestRegistrationListener
{
    public const DENIED_MESSAGE = '请先在比赛列表报名后再进入该比赛。';

    public function __construct(
        private readonly DOMJudgeService $dj,
        private readonly EntityManagerInterface $em,
        private readonly XmuContestRegistration $registration,
        private readonly AuthorizationCheckerInterface $auth,
    ) {}

    // 自助接受邀请与评委修改名单使用相同的成员锁，持有到原控制器完成事务。
    #[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, priority: -9)]
    public function checkInvitation(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->attributes->get('_route') !== 'xmu_teams'
            || !$request->isMethod('POST') || $request->request->get('action') !== 'accept') {
            return;
        }
        $identity = $request->attributes->get('xmu');
        $teamId = $request->request->getInt('teamid');
        if (!$identity || !$teamId || $identity['category'] !== 'xmu-solo') {
            return;
        }
        $uid = $identity['userId'];
        if (!$this->em->getConnection()->fetchOne(
            'SELECT 1 FROM xmu_team_invite WHERE inviteid = ? AND teamid = ? AND userid = ?',
            [$request->request->getInt('inviteid'), $teamId, $uid]
        )) {
            return;
        }
        $controller = $event->getController();
        $event->setController(function (...$args) use ($controller, $teamId, $uid) {
            try {
                return $this->em->getConnection()->transactional(function () use ($controller, $teamId, $uid, $args) {
                    $this->registration->checkJoining($teamId, [$uid]);
                    return $controller(...$args);
                });
            } catch (\DomainException $e) {
                throw new ConflictHttpException($e->getMessage());
            }
        });
    }

    // 比赛结束前，普通用户仅可进入自己已报名的比赛界面；管理员和评委不受限制。
    #[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, priority: -9)]
    public function guardContestAccess(ControllerArgumentsEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        if ($this->auth->isGranted('ROLE_ADMIN') || $this->auth->isGranted('ROLE_JURY')) {
            return;
        }

        $request = $event->getRequest();
        $route = (string)$request->attributes->get('_route');
        $isApi = str_starts_with($request->getPathInfo(), '/api/') && $request->attributes->has('cid');
        if ($isApi && ($this->auth->isGranted('ROLE_JUDGEHOST') || $this->auth->isGranted('ROLE_API_READER'))) {
            return;
        }

        $isTeamRoute = (str_starts_with($route, 'team_') && $route !== 'team_team') || $route === 'xmu_team_source';
        $isPublicRoute = str_starts_with($route, 'public_') && $route !== 'public_team';
        if (!$isTeamRoute && !$isPublicRoute && !$isApi) {
            return;
        }

        $user = $this->dj->getUser();
        $myTeamId = $user instanceof User ? $user->getTeamId() : null;

        // 赛外页面（如比赛列表、题库）也会定期轮询 team_ajax_updates；未报名时不返回未读澄清也不报 403。
        if ($route === 'team_ajax_updates') {
            $contest = $myTeamId !== null ? $this->dj->getCurrentContest($myTeamId) : null;
            if ($contest && !$contest->getFreezeData()->stopped()
                && ($myTeamId === null || !$this->registration->isRegistered($contest->getCid(), $myTeamId))) {
                $event->setArguments([]);
                $event->setController(static fn() => new JsonResponse(['unread_clarifications' => []]));
            }
            return;
        }

        $contest = $this->resolveContest($request, $route, $isPublicRoute, $isApi, $myTeamId);
        if (!$contest || $contest->getFreezeData()->stopped()) {
            return;
        }

        if ($myTeamId === null || !$this->registration->isRegistered($contest->getCid(), $myTeamId)) {
            throw new AccessDeniedException(self::DENIED_MESSAGE);
        }
    }

    private function resolveContest(
        \Symfony\Component\HttpFoundation\Request $request,
        string $route,
        bool $isPublicRoute,
        bool $isApi,
        ?int $myTeamId
    ): ?Contest {
        if ($isApi) {
            $cidAttr = (string)$request->attributes->get('cid');
            if ($cidAttr === '') {
                return null;
            }
            $contest = $this->em->getRepository(Contest::class)->findOneBy(['externalid' => $cidAttr]);
            if (!$contest && ctype_digit($cidAttr)) {
                $contest = $this->dj->getContest((int)$cidAttr);
            }
            return $contest;
        }

        if ($route === 'xmu_team_source') {
            $cid = (int)$request->attributes->get('cid');
            return $cid > 0 ? $this->dj->getContest($cid) : null;
        }

        if ($route === 'team_change_contest' || $route === 'public_change_contest') {
            $cid = (int)$request->attributes->get('contestId');
            return $cid > 0 ? $this->dj->getContest($cid) : null;
        }

        $cid = $request->query->getInt('cid');
        if ($cid > 0) {
            return $this->dj->getContest($cid);
        }

        return $this->dj->getCurrentContest($isPublicRoute ? null : $myTeamId, onlyPublic: $isPublicRoute);
    }
}
