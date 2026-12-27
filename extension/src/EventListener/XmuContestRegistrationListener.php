<?php declare(strict_types=1);

namespace App\EventListener;

use App\Entity\{Contest, User};
use App\Service\{DOMJudgeService, XmuContestRegistration};
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\{InputBag, JsonResponse, RedirectResponse, Request, Response};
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

        foreach ($this->resolveContests($request, $route, $isPublicRoute, $isApi, $myTeamId) as $contest) {
            if (!$contest || $contest->getFreezeData()->stopped()) {
                continue;
            }
            // 自定义题面沿用同场题单的报名要求，其他赛制的浏览方式不变。
            if ($isProblemView && self::division($contest) === null) {
                continue;
            }
            if ($myTeamId === null || !$this->registration->isRegistered($contest->getCid(), $myTeamId)) {
                throw new AccessDeniedException(self::DENIED_MESSAGE);
            }

            if ((!$isApi || str_contains($route, '_problem')) && self::mismatched($contest, $accountGroup)) {
                throw new AccessDeniedException('账号与比赛组别不符。');
            }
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

    /** @return array<int, ?Contest> */
    private function resolveContests(
        Request $request,
        string $route,
        bool $isPublicRoute,
        bool $isApi,
        ?int $myTeamId
    ): array {
        if ($isApi) {
            $cidAttr = (string)$request->attributes->get('cid');
            if ($cidAttr === '') {
                return [];
            }
            $contest = $this->em->getRepository(Contest::class)->findOneBy(['externalid' => $cidAttr]);
            if (!$contest && ctype_digit($cidAttr)) {
                $contest = $this->dj->getContest((int)$cidAttr);
            }
            return [$contest];
        }

        if (in_array($route, ['xmu_team_source', 'xmu_team_problem', 'xmu_public_problem'], true)) {
            $cid = (int)$request->attributes->get('cid');
            return $cid > 0 ? [$this->dj->getContest($cid)] : [];
        }

        if ($route === 'team_change_contest' || $route === 'public_change_contest') {
            $cid = (int)$request->attributes->get('contestId');
            return $cid > 0 ? [$this->dj->getContest($cid)] : [];
        }

        $zip = $route === 'public_scoreboard_data_zip';
        if ($zip || ($route === 'public_index' && $request->query->has('static'))) {
            return $this->scoreboardContests($request, $zip);
        }

        // 只有 XmuContestEntry 会重定向切换场次，其他原生入口不读取查询串中的 cid。
        if ($request->isMethod('GET') && isset(XmuContestEntry::PAGES[$route])
            && ($isPublicRoute || ($myTeamId !== null && $request->attributes->get('xmu')))
            && ($cid = $request->query->getInt('cid')) > 0) {
            return [$this->dj->getContest($cid)];
        }
        return [$this->dj->getCurrentContest($isPublicRoute ? null : $myTeamId, onlyPublic: $isPublicRoute)];
    }

    /** @return array<int, Contest> */
    private function scoreboardContests(Request $request, bool $zip): array
    {
        // 按 PublicController::getContestFromRequest 的顺序匹配，数字外部 ID 也可能与 cid 重名。
        $id = $request->query->getString('contest');
        $options = ($id || $zip) ? $this->dj->getCurrentContests(onlyPublic: true) : [];
        $selected = null;
        if ($id) {
            foreach ($options as $contest) {
                if ($id === 'auto') {
                    if ($contest->getPublic() && $contest->getEnabled()
                        && (!$selected || $contest->getActivatetime() > $selected->getActivatetime())) {
                        $selected = $contest;
                    }
                } elseif ($contest->getCid() == $id || $contest->getExternalid() == $id) {
                    $selected = $contest;
                    break;
                }
            }
        }
        $targets = [];
        if ($selected) {
            $targets[$selected->getCid()] = $selected;
        }
        // static=0 等值会跳过切换，但控制器仍渲染当前公开场次。
        if (!$selected || (!$zip && !$request->query->getBoolean('static'))) {
            $current = $this->dj->getCurrentContest(onlyPublic: true);
            if ($current) {
                $targets[$current->getCid()] = $current;
            }
        }
        // getScoreboardZip 另发不带 Cookie 的提交数据子请求，默认选择第一场公开比赛。
        if ($zip && $options) {
            $first = reset($options);
            $targets[$first->getCid()] = $first;
        }
        return $targets;
    }
}
