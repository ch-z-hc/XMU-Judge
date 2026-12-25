<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;

final class XmuSessions
{
    public const LIFETIME = 90 * 86400;
    public const BROWSER_COOKIE = 'xmu_did';
    public const BROWSER_LIFETIME = 365 * 86400;

    public function __construct(
        private readonly Connection $db,
        #[Autowire('%kernel.secret%')] private readonly string $secret,
    ) {}

    // 改密、改名、变更权限或参赛身份后，原来的会话不再属于当前登录列表。
    public function account(User $user): string
    {
        $roles = $user->getRoleList();
        sort($roles);
        $team = $user->getTeam();
        return hash_hmac('sha256', serialize([
            'web-login', $user->getUserid(), $user->getUsername(), $user->getPassword(),
            $user->getEnabled(), $roles, $team?->getTeamid(), $team?->getEnabled(),
        ]), $this->secret);
    }

    // 浏览器实例标识只保存摘要，用于替换同一浏览器下同一账号的旧会话，不影响其他设备或同 IP 队友。
    public function browser(string $did): string
    {
        return hash_hmac('sha256', serialize(['web-browser', $did]), $this->secret);
    }

    // 只保存识别出的设备信息，不存原始 User-Agent。
    private static function client(Request $request): string
    {
        $agent = $request->headers->get('User-Agent', '');
        $os = match (true) {
            str_contains($agent, 'iPhone') => 'iPhone',
            str_contains($agent, 'iPad'), str_contains($agent, 'Macintosh') && str_contains($agent, 'Mobile/') => 'iPad',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Macintosh') => 'macOS',
            str_contains($agent, 'CrOS') => 'ChromeOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => '未知系统',
        };
        $browser = match (true) {
            str_contains($agent, 'MicroMessenger/') => '微信',
            preg_match('~Edg(e|A|iOS)?/~', $agent) === 1 => 'Edge',
            str_contains($agent, 'OPR/') => 'Opera',
            str_contains($agent, 'Firefox/'), str_contains($agent, 'FxiOS/') => 'Firefox',
            str_contains($agent, 'Chrome/'), str_contains($agent, 'CriOS/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => '其他浏览器',
        };
        return "$os / $browser";
    }

    public function record(Request $request, string $account, bool $newLogin, ?string $browser = null): void
    {
        $sessionId = $request->getSession()->getId();
        $this->db->executeStatement(
            'UPDATE sessions SET xmu_account = UNHEX(?), xmu_device = ?, xmu_browser = UNHEX(?), xmu_client = ?,
                    xmu_ip = INET6_ATON(?), xmu_login_at = ? WHERE sess_id = ?',
            [$account, random_bytes(16), $browser, self::client($request), $request->getClientIp(),
             $newLogin ? time() : null, $sessionId]
        );
        if ($newLogin && $browser !== null) {
            $this->db->executeStatement(
                'DELETE FROM sessions WHERE xmu_account = UNHEX(?) AND xmu_browser = UNHEX(?) AND sess_id <> ?',
                [$account, $browser, $sessionId]
            );
        }
    }

    public function active(Request $request, User $user): array
    {
        $current = $request->getSession()->getId();
        // Symfony 的 sess_lifetime 是绝对过期时间。旧会话首次访问时还没有设备信息。
        $rows = $this->db->fetchAllAssociative(
            'SELECT LOWER(HEX(xmu_device)) AS device, xmu_client AS client, INET6_NTOA(xmu_ip) AS ip,
                    xmu_login_at AS started, sess_time AS last_used, sess_id = ? AS is_current,
                    sess_lifetime - sess_time >= ? AS persistent
             FROM sessions WHERE (xmu_account = UNHEX(?) OR sess_id = ?) AND sess_lifetime >= UNIX_TIMESTAMP()
             ORDER BY is_current DESC, sess_time DESC, xmu_login_at DESC',
            [$current, self::LIFETIME - 1, $this->account($user), $current]
        );
        foreach ($rows as &$row) {
            if ($row['is_current']) {
                $row['client'] ??= self::client($request);
                $row['ip'] ??= $request->getClientIp();
                $row['last_used'] = time();
            }
        }
        return $rows;
    }

    public function revoke(string $account, string $current, string $target): void
    {
        $sql = 'DELETE FROM sessions WHERE xmu_account = UNHEX(?) AND sess_id <> ?';
        $params = [$account, $current];
        if ($target !== 'others') {
            $sql .= ' AND xmu_device = UNHEX(?)';
            $params[] = $target;
        }
        $this->db->executeStatement($sql, $params);
    }
}
