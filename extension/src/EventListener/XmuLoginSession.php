<?php declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use App\Service\XmuSessions;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\{Cookie, Response};
use Symfony\Component\HttpKernel\Event\{RequestEvent, ResponseEvent};
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;
use Symfony\Component\Security\Http\Authenticator\FormLoginAuthenticator;
use Symfony\Component\Security\Http\Event\{LoginFailureEvent, LoginSuccessEvent};

final class XmuLoginSession
{
    private const ACCOUNT = 'xmu_web_account';
    private const KEEP = 'xmu_keep_login';
    private const LEGACY_TEAM = 'xmu_persistent_team';

    public function __construct(
        private readonly TokenStorageInterface $tokens,
        private readonly XmuSessions $sessions,
    ) {}

    #[AsEventListener]
    public function login(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if ($event->getFirewallName() !== 'main' || !$user instanceof User) {
            return;
        }
        $request = $event->getRequest();
        $token = $event->getAuthenticatedToken();
        $roles = $user->getRoleList();
        // 评测机和只供 API 使用的账号不签发长期登录。
        $webRole = array_intersect($roles, ['admin', 'super_admin', 'jury', 'clarification_rw', 'balloon'])
            || (in_array('team', $roles, true) && $user->getTeam()?->getEnabled());
        $keep = $webRole && $event->getAuthenticator() instanceof FormLoginAuthenticator
            && $request->request->get('keep_login') === '1'
            && $user->getEnabled();
        $token->setAttribute(self::ACCOUNT, $this->sessions->account($user));
        $token->setAttribute(self::KEEP, $keep);
        $request->getSession()->remove(self::KEEP);
        $request->attributes->set('_xmu_record_login', true);
    }

    // 输错密码重试时保留选择。
    #[AsEventListener]
    public function failure(LoginFailureEvent $event): void
    {
        if ($event->getAuthenticator() instanceof FormLoginAuthenticator) {
            $request = $event->getRequest();
            $request->getSession()->set(self::KEEP, $request->request->get('keep_login') === '1');
        }
    }

    // 在防火墙重新读取账号后、DOMjudge 更新角色前校验，网页和共用登录态的 API 都要检查。
    #[AsEventListener(priority: 7)]
    public function checkAccount(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $token = $this->tokens->getToken();
        $user = $token?->getUser();
        if (!$user instanceof User) {
            return;
        }
        $request = $event->getRequest();
        if ($token->hasAttribute(self::ACCOUNT)) {
            if (hash_equals($token->getAttribute(self::ACCOUNT), $this->sessions->account($user))) {
                return;
            }
        } else {
            // 升级前的选手会话只记录了参赛身份。延续原有期限，不把临时登录升级为长期登录。
            $legacy = $token->hasAttribute(self::LEGACY_TEAM);
            if (!$legacy || ($user->getRoleList() === ['team'] && $user->getTeam()?->getEnabled()
                && $token->getAttribute(self::LEGACY_TEAM) === $user->getTeamId())) {
                if ($request->attributes->get('_firewall_context') === 'security.firewall.map.context.main') {
                    $token->setAttribute(self::ACCOUNT, $this->sessions->account($user));
                    $token->setAttribute(self::KEEP, $legacy);
                    $request->attributes->set('_xmu_record_login', false);
                }
                return;
            }
        }
        $this->tokens->setToken(null);
        $request->getSession()->invalidate();
        throw new AuthenticationCredentialsNotFoundException();
    }

    private function persistent(): bool
    {
        $token = $this->tokens->getToken();
        return $token && ($token->hasAttribute(self::KEEP)
            ? $token->getAttribute(self::KEEP) : $token->hasAttribute(self::LEGACY_TEAM));
    }

    // PDO 写入和只更新时间戳时均使用相同的期限。
    public function lifetime(): int
    {
        return $this->persistent() ? XmuSessions::LIFETIME : (int)ini_get('session.gc_maxlifetime');
    }

    #[AsEventListener(priority: -1002)]
    public function renew(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->attributes->get('_firewall_context') !== 'security.firewall.map.context.main') {
            return;
        }
        $token = $this->tokens->getToken();
        if (!$token?->hasAttribute(self::ACCOUNT)) {
            return;
        }
        $session = $request->getSession();
        $account = $token->getAttribute(self::ACCOUNT);
        if ($request->attributes->has('_xmu_record_login')) {
            $did = $request->cookies->all()[XmuSessions::BROWSER_COOKIE] ?? null;
            if (!is_string($did) || preg_match('/^[0-9a-f]{32}$/D', $did) !== 1) {
                $did = bin2hex(random_bytes(16));
            }
            $this->sessions->record(
                $request, $account, $request->attributes->get('_xmu_record_login'), $this->sessions->browser($did)
            );
            $event->getResponse()->headers->setCookie(Cookie::create(
                XmuSessions::BROWSER_COOKIE, $did, time() + XmuSessions::BROWSER_LIFETIME, secure: $request->isSecure()
            ));
        }
        if ($event->getResponse()->getStatusCode() === Response::HTTP_SEE_OTHER
            && $request->attributes->has('_xmu_revoke_device')) {
            $this->sessions->revoke($account, $session->getId(), $request->attributes->get('_xmu_revoke_device'));
        }
        if ($this->persistent()) {
            $event->getResponse()->headers->setCookie(Cookie::create(
                $session->getName(), $session->getId(), time() + XmuSessions::LIFETIME, secure: $request->isSecure()
            ));
        }
    }
}
