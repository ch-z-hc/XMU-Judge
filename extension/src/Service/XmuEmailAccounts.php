<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Authenticator\FormLoginAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

final class XmuEmailAccounts
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public static function valid(string $email): bool
    {
        return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    // 登录先查用户名，注册和换绑都须排除同名账号。
    public static function inUse(Connection $db, string $email): bool
    {
        return (bool)$db->fetchOne(
            'SELECT 1 FROM `user` WHERE LOWER(TRIM(email)) = LOWER(?) OR LOWER(username) = LOWER(?) LIMIT 1',
            [$email, $email]
        );
    }

    // 全表判重，包括停用和管理账号。仅开放唯一且启用的普通选手账号。
    public function player(string $email): ?User
    {
        $ids = $this->em->getConnection()->fetchFirstColumn(
            'SELECT userid FROM `user` WHERE LOWER(TRIM(email)) = LOWER(?) LIMIT 2', [$email]
        );
        if (count($ids) !== 1) {
            return null;
        }
        $user = $this->em->find(User::class, (int)$ids[0]);
        if (!$user?->getEnabled() || !$user->getTeam()?->getEnabled() || $user->getRoleList() !== ['team']
            || strcasecmp(trim((string)$user->getEmail()), $email) !== 0) {
            return null;
        }
        return $user;
    }

    // 只扩展网页登录的账号查找。保留原用户名的优先级、CSRF、密码校验及登录回跳。
    #[AsEventListener(priority: 384)]
    public function login(CheckPassportEvent $event): void
    {
        if (!$event->getAuthenticator() instanceof FormLoginAuthenticator) {
            return;
        }
        $badge = $event->getPassport()->getBadge(UserBadge::class);
        if (!$badge instanceof UserBadge || !self::valid($badge->getUserIdentifier())) {
            return;
        }
        $loader = $badge->getUserLoader();
        $badge->setUserLoader(function (string $identifier) use ($loader) {
            if ($this->em->getConnection()->fetchOne('SELECT 1 FROM `user` WHERE username = ?', [$identifier])) {
                return $loader($identifier);
            }
            return $this->player($identifier);
        });
    }
}
