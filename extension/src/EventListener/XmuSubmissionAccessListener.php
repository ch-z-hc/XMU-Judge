<?php declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use App\Service\{DOMJudgeService, XmuPractice};
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class XmuSubmissionAccessListener
{
    public const DENIED_MESSAGE = '赛时没有访问权限。';

    public function __construct(
        private readonly DOMJudgeService $dj,
        private readonly XmuPractice $practice,
        private readonly AuthorizationCheckerInterface $auth,
    ) {}

    // 赛时禁止任何非管理员/评委账号经由 DOMjudge 原生公开、参赛端或只读 API 路由查看他人提交记录。
    #[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, priority: -8)]
    public function guardLiveSubmissions(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return;
        }
        if ($this->auth->isGranted('ROLE_ADMIN') || $this->auth->isGranted('ROLE_JURY')) {
            return;
        }

        $route = (string)$request->attributes->get('_route');
        $isPublicSub = in_array($route, ['public_submissions', 'public_submissions_data', 'public_submissions_data_cell'], true);
        $isTeamSub = in_array($route, ['team_submission', 'team_submission_download'], true);
        $isApiSub = (bool)preg_match('/^(?:v[0-9]+|current)_(?:app_api_(?:submission|judgement)_|submission_files)/', $route);
        if (!$isPublicSub && !$isTeamSub && !$isApiSub) {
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

        if ($isPublicSub) {
            if ($route === 'public_submissions_data') {
                throw new AccessDeniedException(self::DENIED_MESSAGE);
            }
            $requestedTeam = $request->attributes->get('teamId');
            if ($myTeamExt === null || !is_string($requestedTeam) || $requestedTeam !== $myTeamExt) {
                throw new AccessDeniedException(self::DENIED_MESSAGE);
            }
            return;
        }

        if ($isTeamSub) {
            $submitId = (int)$request->attributes->get('submitId');
            $owner = $this->practice->submissionTeamId($submitId);
            if ($myTeamId === null || ($owner !== null && $owner !== $myTeamId)) {
                throw new AccessDeniedException(self::DENIED_MESSAGE);
            }
            return;
        }

        // API 只读提交/评测接口：单条提交仅放行本人，其余列表与他人的记录一律拒绝。
        if ($request->attributes->has('id') && !str_contains($route, 'judgement')) {
            $id = (string)$request->attributes->get('id');
            $owner = $this->practice->submissionTeamIdByApiId($id);
            if ($myTeamId !== null && $owner !== null && $owner === $myTeamId) {
                return;
            }
        }
        throw new AccessDeniedException(self::DENIED_MESSAGE);
    }
}
