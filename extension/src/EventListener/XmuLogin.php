<?php declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\{ControllerEvent, ResponseEvent};
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class XmuLogin
{
    public function __construct(
        private readonly UrlGeneratorInterface $urls,
        private readonly AuthorizationCheckerInterface $auth,
    ) {}

    #[AsEventListener]
    public function people(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        if ($event->isMainRequest() && $request->attributes->get('_route') === 'jury_teams' &&
            $request->isMethod('GET') && $this->auth->isGranted('ROLE_JURY')) {
            $event->setController(fn() => new RedirectResponse(
                $this->urls->generate('jury_users', $request->query->all())
            ));
        }
    }

    // 从比赛进入登录页时，表单与已有会话使用同一条站内路径。
    // 直接访问受限页面时不给表单指定目标，保留 Symfony 保存的原始地址。
    #[AsEventListener]
    public function target(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->attributes->get('_route') !== 'login' || !$request->isMethod('GET')) {
            return;
        }

        $query = $request->query;
        $section = $query->get('section');
        if ($query->get('team') === '1') {
            $target = $this->urls->generate('xmu_register_team');
            $retry = ['team' => 1];
        } elseif (($pid = $query->getInt('problem')) > 0) {
            $target = $this->urls->generate('xmu_problemset_show', ['pid' => $pid, '_fragment' => 'submit_code']);
            $retry = ['problem' => $pid];
        } elseif (($cid = $query->getInt('resume')) > 0) {
            $tab = in_array($section, ['upsolve', 'records'], true) ? $section : 'board';
            $target = $this->urls->generate('xmu_after_view', ['cid' => $cid, 'tab' => $tab]);
            $retry = ['resume' => $cid, 'section' => $tab];
        } elseif (($cid = $query->getInt('live')) > 0) {
            $route = ['records' => 'team_index', 'board' => 'team_scoreboard'][$section] ?? 'team_problems';
            $target = $this->urls->generate($route, ['cid' => $cid]);
            $retry = ['live' => $cid, 'section' => $route === 'team_problems' ? null : $section];
        } elseif ($query->get('contests')) {
            $target = $this->urls->generate('xmu_contests');
            $retry = ['contests' => 1];
        } else {
            return;
        }
        $request->attributes->set('xmu_login_target', $target);
        // 登录失败后只恢复已识别的入口参数，不转发任意查询串。
        $request->attributes->set('xmu_login_retry', $this->urls->generate('login', $retry));
    }

    #[AsEventListener(priority: -1024)]
    public function response(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $response = $event->getResponse();
        $route = (string)$request->attributes->get('_route');
        // 仅处理登录后的默认回跳，保留题目、比赛和受限页面指定的目标。
        if ($route === 'login' && $response instanceof RedirectResponse &&
            in_array($response->getTargetUrl(), [
                $this->urls->generate('root'),
                $this->urls->generate('root', [], UrlGeneratorInterface::ABSOLUTE_URL),
            ], true)) {
            $target = match (true) {
                $this->auth->isGranted('ROLE_JURY') => $this->urls->generate('jury_index'),
                $this->auth->isGranted('ROLE_TEAM') => $request->attributes->get('xmu_login_target')
                    ?? $this->urls->generate('xmu_contests'),
                $this->auth->isGranted('ROLE_BALLOON') => $this->urls->generate('jury_balloons'),
                $this->auth->isGranted('ROLE_CLARIFICATION_RW') => $this->urls->generate('jury_clarifications'),
                default => null,
            };
            if ($target !== null) {
                $response->setTargetUrl($target);
            }
        }

        // 后退和前进会复用旧的登录表单、用户菜单及 CSRF 令牌，普通的 must-revalidate 不能阻止历史回放。
        if (in_array($route, ['login', 'logout', 'jury_users', 'jury_teams'], true) || $request->attributes->get('_xmu_login_required') === true ||
            (str_starts_with((string)$response->headers->get('Content-Type'), 'text/html') &&
            (str_starts_with($route, 'public_') || str_starts_with($route, 'team_') || str_starts_with($route, 'xmu_')))) {
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-store');
        }
    }
}
