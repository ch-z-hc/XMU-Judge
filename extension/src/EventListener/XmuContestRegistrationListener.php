<?php declare(strict_types=1);

namespace App\EventListener;

use App\Entity\{Contest, User};
use App\Service\{DOMJudgeService, XmuContestRegistration};
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\{InputBag, JsonResponse, RedirectResponse, Response};
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};

final class XmuContestRegistrationListener
{
    public const DENIED_MESSAGE = '请先在比赛列表报名后再进入该比赛。';

    public function __construct(
        private readonly DOMJudgeService $dj,
        private readonly EntityManagerInterface $em,
        private readonly XmuContestRegistration $registration,
        private readonly AuthorizationCheckerInterface $auth,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {}

    // 先锁定队伍，授权检查和原控制器的名单变更在同一个事务内完成。
    #[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, priority: -9)]
    public function guardRosterUpdate(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->attributes->get('_route') !== 'xmu_teams'
            || !$request->isMethod('POST')) {
            return;
        }
        $form = $request->request;
        $action = $form->get('action');
        $identity = $request->attributes->get('xmu');
        if (!in_array($action, ['accept', 'leave', 'remove'], true)
            || ($identity['category'] ?? null) !== 'xmu-solo' || $this->dj->getUser()?->getRoleList() !== ['team']) {
            return;
        }
        $uid = $identity['userId'];
        if (!$this->csrf->isTokenValid(new CsrfToken('xmu_teams_' . $uid, $form->getString('_token')))) {
            throw new AccessDeniedException();
        }
        $controller = $event->getController();
        $event->setController(function (...$args) use ($controller, $request, $uid) {
            $db = $this->em->getConnection();
            $level = $db->getTransactionNestingLevel();
            $db->beginTransaction();
            try {
                $this->checkRosterChange($db, $request->request, $uid);
                $response = $controller(...$args);
                // 原控制器已捕获名单失效等错误并给出提示，内层回滚时不能再提交。
                if (!$db->isRollbackOnly()) {
                    $db->commit();
                }
                return $response;
            } catch (\DomainException|RetryableException $e) {
                $request->getSession()->getFlashBag()->add('danger',
                    $e instanceof \DomainException ? $e->getMessage() : '参赛信息正在更新，请重试。'
                );
                return new RedirectResponse($request->getBaseUrl() . $request->getPathInfo(), Response::HTTP_SEE_OTHER);
            } finally {
                if ($db->getTransactionNestingLevel() > $level) {
                    $db->rollBack();
                }
            }
        });
    }

    private function checkRosterChange(Connection $db, InputBag $form, int $uid): void
    {
        $teamId = $form->getInt('teamid');
        $action = $form->getString('action');
        $db->fetchOne('SELECT teamid FROM team WHERE teamid = ? FOR UPDATE', [$teamId]);
        if ($action === 'accept') {
            if ($db->fetchOne(
                'SELECT 1 FROM xmu_team_invite WHERE inviteid = ? AND teamid = ? AND userid = ? FOR UPDATE',
                [$form->getInt('inviteid'), $teamId, $uid]
            )) {
                $this->registration->checkJoining($teamId, [$uid]);
            }
            return;
        }

        $seats = array_map('intval', $db->fetchAllKeyValue(
            'SELECT seat, userid FROM xmu_roster WHERE teamid = ? LOCK IN SHARE MODE', [$teamId]
        ));
        $captain = $seats[1] ?? null;
        $member = $action === 'leave' ? $uid : $form->getInt('userid');
        if (($action === 'leave' || $uid === $captain) && $member !== $captain && in_array($member, $seats, true)) {
            $this->registration->checkLeaving($teamId);
        }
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
        $isProblemView = in_array($route, ['xmu_team_problem', 'xmu_public_problem'], true);
        if (!$isTeamRoute && !$isPublicRoute && !$isProblemView && !$isApi) {
            return;
        }

        $user = $this->dj->getUser();
        $myTeamId = $user instanceof User ? $user->getTeamId() : null;
        $accountGroup = $request->attributes->get('xmu')['category'] ?? null;

        // 赛外页面（如比赛列表、题库）也会定期轮询 team_ajax_updates；未报名时不返回未读澄清也不报 403。
        if ($route === 'team_ajax_updates') {
            $contest = $myTeamId !== null ? $this->dj->getCurrentContest($myTeamId) : null;
            if ($contest && !$contest->getFreezeData()->stopped()
                && ($myTeamId === null || !$this->registration->isRegistered($contest->getCid(), $myTeamId)
                    || self::mismatched($contest, $accountGroup))) {
                $event->setArguments([]);
                $event->setController(static fn() => new JsonResponse(['unread_clarifications' => []]));
            }
            return;
        }

        $contest = $this->resolveContest($request, $route, $isPublicRoute, $isApi, $myTeamId);
        if (!$contest || $contest->getFreezeData()->stopped()) {
            return;
        }

        // 自定义题面沿用同场题单的报名要求，其他赛制的浏览方式不变。
        if ($isProblemView && self::division($contest) === null) {
            return;
        }
        if ($myTeamId === null || !$this->registration->isRegistered($contest->getCid(), $myTeamId)) {
            throw new AccessDeniedException(self::DENIED_MESSAGE);
        }

        // 报名后组别可能被调整。保留报名和赛程，只限制参赛入口与赛题，不影响公开榜单。
        if (($isTeamRoute || $isProblemView || str_starts_with($route, 'public_problem')
                || $route === 'public_contest_problemset' || ($isApi && str_contains($route, '_problem')))
            && self::mismatched($contest, $accountGroup)) {
            throw new AccessDeniedException('账号与比赛组别不符。');
        }
    }

    private static function division(Contest $contest): ?string
    {
        $groups = $contest->getTeamCategories();
        $group = $groups->count() === 1 ? $groups->first()->getExternalid() : null;
        return in_array($group, ['xmu-solo', 'xmu-team'], true) ? $group : null;
    }

    private static function mismatched(Contest $contest, ?string $accountGroup): bool
    {
        $group = self::division($contest);
        return $group !== null && in_array($accountGroup, ['xmu-solo', 'xmu-team'], true) && $accountGroup !== $group;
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

        if (in_array($route, ['xmu_team_source', 'xmu_team_problem', 'xmu_public_problem'], true)) {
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
