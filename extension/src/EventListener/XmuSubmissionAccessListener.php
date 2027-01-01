<?php declare(strict_types=1);

namespace App\EventListener;

use App\Controller\{Team\SubmissionController, XmuPracticeController, XmuVirtualController};
use App\Entity\User;
use App\Service\{DOMJudgeService, XmuContestRegistration, XmuPractice};
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\{ControllerArgumentsEvent, RequestEvent};
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class XmuSubmissionAccessListener
{
    public const DENIED_MESSAGE = '赛时没有访问权限。';

    public function __construct(
        private readonly DOMJudgeService $dj,
        private readonly XmuPractice $practice,
        private readonly XmuContestRegistration $registration,
        private readonly AuthorizationCheckerInterface $auth,
    ) {}

    // 在主请求解析控制器前恢复原路由，角色校验、赛时限制与原生弹窗继续由原入口处理。
    #[AsEventListener(event: KernelEvents::REQUEST, priority: -8)]
    public function selectSubmissionView(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->attributes->get('_route') !== 'xmu_submission'
            || !$this->auth->isGranted('IS_AUTHENTICATED_FULLY') || !$this->auth->isGranted('ROLE_TEAM')
            || $this->auth->isGranted('ROLE_JURY') || $this->auth->isGranted('ROLE_ADMIN')
            || $request->query->has('history') || $request->query->getBoolean('status_only')) {
            return;
        }
        $teamId = $this->dj->getUser()?->getTeamId();
        $id = $request->attributes->getInt('submitId');
        $record = $teamId ? $this->practice->teamSubmissionContext($id, $teamId) : null;
        if (!$record) {
            return;
        }
        $cid = (int)$record['cid'];
        if ($record['vpid'] !== null) {
            $route = 'xmu_virtual_submission';
            $controller = XmuVirtualController::class . '::submission';
        } elseif ($record['upsolve'] !== null) {
            if (!$request->isXmlHttpRequest()) {
                return;
            }
            $route = 'xmu_after_submission';
            $controller = XmuPracticeController::class . '::submission';
        } elseif (isset($this->dj->getCurrentContests($teamId)[$cid])) {
            // 原生控制器从请求读取场次，仅本次覆盖选择，不写回浏览器。
            $request->cookies->set('domjudge_cid', (string)$cid);
            $route = 'team_submission';
            $controller = SubmissionController::class . '::viewAction';
        } elseif ($request->isXmlHttpRequest()) {
            $route = 'xmu_after_submission';
            $controller = XmuPracticeController::class . '::submission';
        } else {
            return;
        }
        $request->attributes->add([
            '_controller' => $controller, '_route' => $route, 'cid' => $cid,
            '_route_params' => ['cid' => $cid, 'submitId' => $id],
        ]);
    }

    // 赛时禁止任何非管理员/评委账号经由 DOMjudge 原生公开、参赛端或只读 API 路由查看他人提交记录。
    #[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, priority: -8)]
    public function guardLiveSubmissions(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();
        $route = (string)$request->attributes->get('_route');
        $isPublicSub = in_array($route, ['public_submissions', 'public_submissions_data', 'public_submissions_data_cell'], true);
        $isTeamSub = in_array($route, ['team_submission', 'team_submission_download', 'xmu_virtual_submission'], true);
        // 公开与队伍提交详情/下载路由不限制 HTTP 方法，POST 也会读取同一份数据。
        if (!$event->isMainRequest() || (!$isPublicSub && !$isTeamSub && !in_array($request->getMethod(), ['GET', 'HEAD'], true))) {
            return;
        }
        if ($this->auth->isGranted('ROLE_ADMIN') || $this->auth->isGranted('ROLE_JURY')) {
            return;
        }

        $isVirtualHome = $route === 'xmu_virtual_view' && $request->attributes->get('tab') === 'records';
        $isApiSub = (bool)preg_match('/^(?:v[0-9]+|current)_(?:app_api_(?:submission|judgement)_|submission_files)/', $route);
        if (!$isPublicSub && !$isTeamSub && !$isVirtualHome && !$isApiSub) {
            return;
        }
        if ($isApiSub && ($this->auth->isGranted('ROLE_JUDGEHOST') || $this->auth->isGranted('ROLE_API_READER'))) {
            return;
        }
        if (!$this->practice->hasLiveContest()) {
            return;
        }

        $user = $this->dj->getUser();
        $team = $user instanceof User ? $user->getTeam() : null;
        $myTeamId = $team?->getTeamid();
        $myTeamExt = $team?->getExternalid();
        $liveCids = $myTeamId !== null ? $this->registration->registeredLiveContestIds($myTeamId) : [];

        if ($isVirtualHome) {
            if ($liveCids !== []) {
                throw new AccessDeniedException(self::DENIED_MESSAGE);
            }
            return;
        }

        if ($isPublicSub) {
            if ($route === 'public_submissions_data') {
                throw new AccessDeniedException(self::DENIED_MESSAGE);
            }
            $requestedTeam = $request->attributes->get('teamId');
            if ($myTeamExt === null || !is_string($requestedTeam) || $requestedTeam !== $myTeamExt) {
                throw new AccessDeniedException(self::DENIED_MESSAGE);
            }
            $actualCid = $this->dj->getCurrentContest(onlyPublic: true)?->getCid();
            if ($actualCid === null || !in_array($actualCid, $liveCids, true)) {
                throw new AccessDeniedException(self::DENIED_MESSAGE);
            }
            return;
        }

        if ($isTeamSub) {
            $submitId = (int)$request->attributes->get('submitId');
            $meta = $this->practice->submissionMeta($submitId);
            if ($myTeamId === null || ($meta !== null && $meta['teamid'] !== $myTeamId)) {
                throw new AccessDeniedException(self::DENIED_MESSAGE);
            }
            if ($liveCids !== [] && $meta !== null && !in_array($meta['cid'], $liveCids, true)) {
                throw new AccessDeniedException(self::DENIED_MESSAGE);
            }
            return;
        }

        // API 只读提交/评测接口：单条提交仅放行本人（已报名赛时仅限当场比赛），其余列表与记录一律拒绝。
        if ($request->attributes->has('id') && !str_contains($route, 'judgement')) {
            $id = (string)$request->attributes->get('id');
            $meta = $this->practice->submissionMetaByApiId($id);
            if ($myTeamId !== null && $meta !== null && $meta['teamid'] === $myTeamId
                && ($liveCids === [] || in_array($meta['cid'], $liveCids, true))) {
                return;
            }
        }
        throw new AccessDeniedException(self::DENIED_MESSAGE);
    }
}
