<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class XmuEmailCodes
{
    public const REGISTER = 'register';
    public const RESET = 'reset';
    public const RESEND_DELAY = 60;

    public function __construct(
        private readonly Connection $db,
        private readonly EntityManagerInterface $em,
        private readonly XmuEmailAccounts $accounts,
        private readonly XmuMail $mail,
        #[Autowire('%kernel.secret%')] private readonly string $secret,
    ) {}

    private function mac(string ...$parts): string
    {
        return hash_hmac('sha256', implode("\0", $parts), $this->secret);
    }

    // 各窗口按同一顺序加锁。任何额度不足时一起回滚，避免刷新页面消耗其他额度。
    private function charge(string $name, int $maximum, int $interval, int $now): void
    {
        $bucket = $this->mac('limit', $name);
        $this->db->executeStatement(
            'INSERT INTO xmu_email_limit (bucket, started_at, last_sent, sent) VALUES (?, ?, 0, 0)
             ON DUPLICATE KEY UPDATE bucket = bucket', [$bucket, $now]
        );
        $row = $this->db->fetchAssociative('SELECT * FROM xmu_email_limit WHERE bucket = ? FOR UPDATE', [$bucket]);
        $expired = $now - $row['started_at'] >= 3600;
        if ($now - $row['last_sent'] < $interval || (!$expired && $row['sent'] >= $maximum)) {
            throw new DomainException('发送过于频繁，请稍后再试。');
        }
        $this->db->update('xmu_email_limit', [
            'started_at' => $expired ? $now : $row['started_at'], 'last_sent' => $now,
            'sent' => $expired ? 1 : $row['sent'] + 1,
        ], ['bucket' => $bucket]);
    }

    public function issue(string $purpose, string $email, string $ip): void
    {
        $reset = $purpose === self::RESET;
        $player = $reset ? $this->accounts->player($email) : null;
        $key = $this->mac($purpose, strtolower($email));
        $code = $this->storeCode($key, $key, $email, $ip, $player);
        if ($reset && !$player) {
            return;
        }
        $action = $reset ? '重置密码' : '注册个人账号';
        // 旧账号只投递到数据库中的地址，绝不采用请求传入的替代地址。
        $this->send($player ? trim($player->getEmail()) : $email, $action, $code);
    }

    private function storeCode(string $key, string $scope, string $email, string $ip, ?User $player): string
    {
        $code = sprintf('%06d', random_int(0, 999999));
        $this->db->transactional(function () use ($ip, $key, $scope, $email, $player, $code): void {
            $now = time();
            $this->charge('site', 300, 0, $now);
            $this->charge('ip:' . $ip, 30, 0, $now);
            $this->charge('email:' . strtolower($email), 5, self::RESEND_DELAY, $now);
            $this->db->executeStatement('DELETE FROM xmu_email_code WHERE expires_at <= ? LIMIT 100', [$now]);
            $this->db->executeStatement('DELETE FROM xmu_email_limit WHERE last_sent < ? LIMIT 100', [$now - 3600]);
            // 对未绑定的找回请求做相同的写入，但不发信。重发覆盖旧码。
            $this->db->executeStatement(
                'INSERT INTO xmu_email_code (lookup_key, digest, userid, expires_at) VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE digest = VALUES(digest), userid = VALUES(userid),
                     expires_at = VALUES(expires_at), attempts = 0',
                [$key, $this->digest($scope, $code, $player), $player?->getUserid(), $now + 600]
            );
        });
        return $code;
    }

    private function send(string $email, string $action, string $code): void
    {
        $this->mail->queue($email, 'XMU Judge ' . $action . '验证码',
            "你正在 XMU Judge {$action}。\r\n\r\n验证码为 {$code}，10 分钟内有效，仅可使用一次。\r\n"
            . "请勿将验证码告诉他人。如果不是你本人操作，请忽略这封邮件。");
    }

    private function digest(string $key, string $code, ?User $user): string
    {
        return $this->mac('code', $key, $code, (string)$user?->getUserid(), (string)$user?->getPassword());
    }

    public function limitPasswordChecks(User $user): void
    {
        $this->db->transactional(function () use ($user): void {
            $this->charge('change-password:' . $user->getUserid(), 12, 0, time());
        });
    }

    private function available(string $email): void
    {
        // 登录先查同名用户名，避免绑定后仍无法使用新邮箱登录。
        if ($this->db->fetchOne('SELECT 1 FROM `user` WHERE LOWER(TRIM(email)) = LOWER(?) OR username = ? LIMIT 1',
            [$email, $email])) {
            throw new DomainException('该邮箱已被使用，请更换邮箱。');
        }
    }

    private function changeKeys(User $user, string $email, string $session): array
    {
        $key = $this->mac('change', (string)$user->getUserid(), $session);
        return [$key, $this->mac($key, trim((string)$user->getEmail()), strtolower($email))];
    }

    public function issueChange(User $user, string $email, string $ip, string $session): void
    {
        $this->available($email);
        [$key, $scope] = $this->changeKeys($user, $email, $session);
        $this->send($email, '修改邮箱', $this->storeCode($key, $scope, $email, $ip, $user));
    }

    // 仅在注册验证的有效期内保留换绑标记，防止地址再次空闲后沿用旧浏览器的验证。
    public function binding(string $email): ?string
    {
        return $this->db->fetchOne('SELECT digest FROM xmu_email_code WHERE lookup_key = ? AND expires_at > ?',
            [$this->mac('binding', strtolower($email)), time()]) ?: null;
    }

    public function change(User $user, string $email, string $code, string $session): void
    {
        [$key, $scope] = $this->changeKeys($user, $email, $session);
        $ok = $this->db->transactional(function () use ($user, $email, $code, $key, $scope): bool {
            // 与个人注册使用同一行锁。确认时重新核对账号，不能只依赖请求开始时的实体。
            $category = $this->db->fetchOne("SELECT categoryid FROM team_category WHERE externalid = 'xmu-solo' FOR UPDATE");
            $id = $user->getUserid();
            $account = $this->db->fetchAssociative(
                'SELECT u.username, u.email, u.password FROM `user` u JOIN team t ON t.teamid = u.teamid
                 WHERE u.userid = ? AND t.teamid = ? AND t.categoryid = ? AND u.enabled = 1 AND t.enabled = 1 FOR UPDATE',
                [$id, $user->getTeamId(), $category]
            );
            $roles = $this->db->fetchFirstColumn(
                'SELECT r.`role` FROM userrole ur JOIN `role` r ON r.roleid = ur.roleid WHERE ur.userid = ? FOR UPDATE',
                [$id]
            );
            if (!$category || !$account || $roles !== ['team'] || $account['username'] !== $user->getUsername()
                || $account['email'] !== $user->getEmail() || $account['password'] !== $user->getPassword()) {
                return false;
            }
            $row = $this->db->fetchAssociative('SELECT * FROM xmu_email_code WHERE lookup_key = ? FOR UPDATE', [$key]);
            if (!$row || (int)$row['userid'] !== $id || $row['expires_at'] <= time() || $row['attempts'] >= 5) {
                return false;
            }
            if (!preg_match('/^[0-9]{6}$/D', $code) || !hash_equals($row['digest'], $this->digest($scope, $code, $user))) {
                $this->db->executeStatement('UPDATE xmu_email_code SET attempts = attempts + 1 WHERE lookup_key = ?', [$key]);
                return false;
            }
            $this->available($email);
            $this->db->update('user', ['email' => $email], ['userid' => $id]);
            // 同时撤销该账号的找回码和其他设备的换绑码，保留其他账号的验证码。
            $this->db->delete('xmu_email_code', ['userid' => $id]);
            foreach (array_filter([trim((string)$account['email']), $email]) as $address) {
                $this->db->delete('xmu_email_code', ['lookup_key' => $this->mac(self::REGISTER, strtolower($address))]);
                $this->db->executeStatement(
                    'INSERT INTO xmu_email_code (lookup_key, digest, expires_at) VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE digest = VALUES(digest), expires_at = VALUES(expires_at)',
                    [$this->mac('binding', strtolower($address)), bin2hex(random_bytes(32)), time() + 1800]
                );
            }
            return true;
        });
        if (!$ok) {
            throw new DomainException('验证码错误或已失效，请核对新邮箱和最新验证码。');
        }
    }

    // 错码次数必须提交。正确时在同一事务里消费验证码并更新密码。
    public function consume(string $purpose, string $email, string $code, ?string $password = null): void
    {
        $key = $this->mac($purpose, strtolower($email));
        $recipient = $this->db->transactional(function () use ($purpose, $email, $key, $code, $password): ?string {
            $row = $this->db->fetchAssociative(
                'SELECT * FROM xmu_email_code WHERE lookup_key = ? FOR UPDATE', [$key]
            );
            if (!$row || $row['expires_at'] <= time() || $row['attempts'] >= 5) {
                return null;
            }
            $player = null;
            if ($purpose === self::RESET && $row['userid']) {
                // 绑定发码时的账号和密码。换绑、停用、改密或新增管理权限后必须重新申请。
                $this->db->fetchOne('SELECT userid FROM `user` WHERE userid = ? FOR UPDATE', [$row['userid']]);
                $this->db->fetchFirstColumn('SELECT roleid FROM userrole WHERE userid = ? FOR UPDATE', [$row['userid']]);
                $player = $this->accounts->player($email);
            }
            if (!preg_match('/^[0-9]{6}$/D', $code)
                || !hash_equals($row['digest'], $this->digest($key, $code, $player))
                || ($purpose === self::RESET && (!$player || $password === null))) {
                $this->db->executeStatement('UPDATE xmu_email_code SET attempts = attempts + 1 WHERE lookup_key = ?', [$key]);
                return null;
            }
            if ($player) {
                // 与后台改密共用 Doctrine 监听器，DOMjudge 会在下次请求时注销旧会话。
                $player->setPlainPassword($password);
                $this->em->flush();
                $player->eraseCredentials();
            }
            $this->db->delete('xmu_email_code', ['lookup_key' => $key]);
            return $player ? trim($player->getEmail()) : $email;
        });
        if ($recipient === null) {
            throw new DomainException('验证码错误或已失效，请核对邮箱和最新验证码。');
        }
        if ($purpose === self::RESET) {
            $this->mail->queue($recipient, 'XMU Judge 密码已重置',
                '你的 XMU Judge 登录密码已重置。如果不是你本人操作，请立即联系管理员。');
        }
    }
}
