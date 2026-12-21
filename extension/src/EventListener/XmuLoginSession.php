<?php declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\{RequestEvent, ResponseEvent};
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\FormLoginAuthenticator;
use Symfony\Component\Security\Http\Event\{LoginFailureEvent, LoginSuccessEvent};

final class XmuLoginSession
{
    private const LIFETIME = 90 * 86400;
    private const PERSISTENT_TEAM = 'xmu_persistent_team';

    public function __construct(private readonly TokenStorageInterface $tokens) {}

    private function playerTeamId(?UserInterface $user): ?int
    {
        if (!$user instanceof User || !$user->getEnabled() || $user->getRoleList() !== ['team']
            || !$user->getTeam()?->getEnabled()) {
            return null;
        }
        return $user->getTeam()->getTeamid();
    }

    #[AsEventListener]
    public function login(LoginSuccessEvent $event): void
    {
        if (!$event->getAuthenticator() instanceof FormLoginAuthenticator
            || $event->getRequest()->request->get('keep_login') !== '1') {
            return;
        }
        $team = $this->playerTeamId($event->getUser());
        if ($team !== null) {
            $event->getAuthenticatedToken()->setAttribute(self::PERSISTENT_TEAM, $team);
        }
    }

    // 公用电脑上取消勾选后，输错密码重试也要保留选择。
    #[AsEventListener]
    public function failure(LoginFailureEvent $event): void
    {
        if ($event->getAuthenticator() instanceof FormLoginAuthenticator) {
            $request = $event->getRequest();
            $request->getSession()->set('xmu_keep_login', $request->request->get('keep_login') === '1');
        }
    }

    // 在防火墙重新读取账号后、DOMjudge 更新角色前，阻止旧的长会话继承新权限或新身份。
    #[AsEventListener(priority: 7)]
    public function checkPlayer(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $token = $this->tokens->getToken();
        if ($token?->hasAttribute(self::PERSISTENT_TEAM)
            && $token->getAttribute(self::PERSISTENT_TEAM) !== $this->playerTeamId($token->getUser())) {
            $this->tokens->setToken(null);
            $event->getRequest()->getSession()->invalidate();
            throw new AuthenticationCredentialsNotFoundException();
        }
    }

    // PDO 写入和仅更新时间戳时都调用此方法，访客和其他登录沿用原有时限。
    public function lifetime(): int
    {
        return $this->tokens->getToken()?->hasAttribute(self::PERSISTENT_TEAM)
            ? self::LIFETIME : (int)ini_get('session.gc_maxlifetime');
    }

    // Symfony 只在会话 ID 变化时写 Cookie。等它保存会话后，按网页访问时间同步续期。
    #[AsEventListener(priority: -1002)]
    public function renew(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->attributes->get('_firewall_context') !== 'security.firewall.map.context.main'
            || !$this->tokens->getToken()?->hasAttribute(self::PERSISTENT_TEAM)) {
            return;
        }
        $session = $request->getSession();
        $event->getResponse()->headers->setCookie(Cookie::create(
            $session->getName(), $session->getId(), time() + self::LIFETIME, secure: $request->isSecure()
        ));
    }
}
