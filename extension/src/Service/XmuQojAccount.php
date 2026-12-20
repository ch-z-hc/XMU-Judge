<?php declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;
use DomainException;

/** Web 端只用公钥封装凭据。只有后台进程能打开绑定到用户和版本的密文。 */
final class XmuQojAccount
{
    private const STATUS = [
        'queued' => '等待验证',
        'checking' => '正在登录 QOJ',
        'ready' => '已验证',
        'invalid' => '登录未通过，请核对 QOJ 用户名和密码。',
        'challenge' => 'QOJ 要求网站验证，请使用网页验证。',
        'limited' => 'QOJ 暂时限制访问，请稍后再验证。',
        'expired' => '登录已失效，请重新验证。',
        'denied' => '当前 QOJ 账号无权读取此页面，请确认题目已公开且账号有权访问。',
        'unavailable' => '暂时无法连接 QOJ 登录服务，请稍后重新验证。',
        'unsupported' => '上次服务器登录未完成。可使用网页验证。',
        'key' => '账号密钥已变化，请重新绑定。',
    ];

    public function __construct(private readonly Connection $db, private readonly XmuQojDesktop $desktop) {}

    public function selected(int $uid, ?array $password): ?array
    {
        $web = $this->desktop->view($uid);
        if (!$web) {
            return $password;
        }
        return $web + ['state' => $web['live'] ? 'ready' : 'expired', 'retry_at' => null,
            'message' => $web['live'] ? '网页已验证' : '网页会话已结束，请重新验证。'];
    }

    public function view(int $uid): ?array
    {
        $account = $this->db->fetchAssociative('SELECT hint,state,checked_at,version,
            IF(retry_at>NOW(),retry_at,NULL) AS retry_at FROM xmu_qoj_account WHERE userid=?', [$uid]);
        if (!$account) {
            return null;
        }
        $account['message'] = self::STATUS[$account['state']] ?? self::STATUS['unavailable'];
        return $account;
    }

    public function change(int $uid, string $action, string $username, #[\SensitiveParameter] string $password): void
    {
        $this->db->transactional(function () use ($uid, $action, $username, $password) {
            $this->db->fetchOne('SELECT userid FROM user WHERE userid=? FOR UPDATE', [$uid]);
            $old = $this->view($uid);
            if ($action !== 'unlink' && $old && ($old['retry_at'] || in_array($old['state'], ['queued', 'checking'], true))) {
                throw new DomainException('请等待当前验证或冷却结束。');
            }
            if ($action === 'check') {
                if (!$old || $old['state'] === 'key') {
                    throw new DomainException('请先绑定 QOJ 账号。');
                }
                $this->db->executeStatement("UPDATE xmu_qoj_account SET state='queued',requested_at=NOW() WHERE userid=?", [$uid]);
                return;
            }
            if (!in_array($action, ['bind', 'unlink'], true)) {
                throw new DomainException('未知的账号操作。');
            }
            if ($old) {
                $this->db->executeStatement("UPDATE xmu_qoj_job SET state='cancelled', stage='账号已解绑',
                    detail='',updated_at=NOW() WHERE userid=? AND account_version=? AND state IN ('queued','running','waiting')", [$uid, $old['version']]);
                $this->db->delete('xmu_qoj_account', ['userid' => $uid]);
            }
            if ($action === 'unlink') {
                return;
            }
            $name = trim($username);
            if (!preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/D', $name) || $password === '' || strlen($password) > 512
                || !mb_check_encoding($password, 'UTF-8') || preg_match('/[\x00\r\n]/', $password)) {
                throw new DomainException('请填写有效的 QOJ 用户名和密码。');
            }
            $public = $this->db->fetchOne('SELECT public_key FROM xmu_qoj_worker WHERE id=1');
            if (!$public || !function_exists('sodium_crypto_box_seal')) {
                throw new DomainException('账号服务尚未初始化，请联系管理员。');
            }
            $version = bin2hex(random_bytes(16));
            $secret = json_encode(compact('uid', 'version', 'name', 'password'), JSON_THROW_ON_ERROR);
            $this->db->insert('xmu_qoj_account', [
                'userid' => $uid, 'version' => $version, 'sealed' => sodium_crypto_box_seal($secret, $public),
                'hint' => $name[0] . '***' . (strlen($name) > 3 ? substr($name, -1) : ''), 'state' => 'queued',
            ]);
        });
    }

    public function requireReady(int $uid, string $version): void
    {
        if (str_starts_with($version, 'w')) {
            $web = $this->desktop->view($uid);
            if (!$web || !$web['live'] || $web['version'] !== $version) {
                throw new DomainException('网页验证已失效，请用原账号重新验证。');
            }
            return;
        }
        if (!$this->db->fetchOne("SELECT 1 FROM xmu_qoj_account WHERE userid=? AND version=? AND state='ready'", [$uid, $version])) {
            throw new DomainException('绑定已变化或未验证，请检查 QOJ 账号后重新提交。');
        }
    }

    private function keys(): string
    {
        $store = getenv('XMU_QOJ_STORE');
        if (PHP_SAPI !== 'cli' || !$store || !is_dir($store) || (fileperms($store) & 0077) !== 0) {
            throw new DomainException('造题私有目录不可用。');
        }
        $path = $store . '/.account-key';
        if (!is_file($path)) {
            $tmp = tempnam($store, '.key-');
            if (!$tmp || file_put_contents($tmp, sodium_crypto_box_keypair()) !== SODIUM_CRYPTO_BOX_KEYPAIRBYTES
                || !chmod($tmp, 0600) || !rename($tmp, $path)) {
                throw new DomainException('账号密钥初始化失败。');
            }
        }
        $keys = file_get_contents($path);
        if (!$keys || strlen($keys) !== SODIUM_CRYPTO_BOX_KEYPAIRBYTES) {
            throw new DomainException('账号密钥不可用。');
        }
        return $keys;
    }

    public function initialize(): void
    {
        $public = sodium_crypto_box_publickey($this->keys());
        $this->db->executeStatement("UPDATE xmu_qoj_account SET state='key',retry_at=NULL
            WHERE EXISTS (SELECT 1 FROM xmu_qoj_worker WHERE id=1 AND public_key<>?)", [$public]);
        $this->db->executeStatement("INSERT INTO xmu_qoj_worker (id,heartbeat,status,public_key) VALUES (1,NOW(),'正在启动',?)
            ON DUPLICATE KEY UPDATE public_key=VALUES(public_key)", [$public]);
        $this->db->executeStatement("UPDATE xmu_qoj_account SET state='queued' WHERE state='checking'");
    }

    public function verifyNext(XmuQojJobs $jobs): bool
    {
        $row = $this->db->fetchAssociative("SELECT userid,version FROM xmu_qoj_account WHERE state='queued' ORDER BY requested_at LIMIT 1");
        if (!$row) {
            return false;
        }
        $uid = (int)$row['userid'];
        if (!$jobs->authorized($uid)) {
            $this->db->delete('xmu_qoj_account', $row);
        } elseif ($this->db->executeStatement("UPDATE xmu_qoj_account SET state='checking'
            WHERE userid=? AND version=? AND state='queued'", [$uid, $row['version']])) {
            try {
                $this->access($uid, $row['version'], null);
            } catch (DomainException) {
                // 验证结果已写回账号状态。登录失败不阻塞其他人的造题任务。
            }
        }
        return true;
    }

    public function page(int $uid, string $version, string $source): array
    {
        $this->requireReady($uid, $version);
        if (!preg_match('~\A(?:contest|problem)/[1-9][0-9]{0,7}\z~', $source)) {
            throw new DomainException('无效的 QOJ 来源。');
        }
        if (str_starts_with($version, 'w')) {
            return $this->desktop->page($uid, $version, $source);
        }
        return $this->access($uid, $version, $source);
    }

    private function access(int $uid, string $version, ?string $source): array
    {
        $state = $source === null ? 'checking' : 'ready';
        $sealed = $this->db->fetchOne('SELECT sealed FROM xmu_qoj_account WHERE userid=? AND version=? AND state=?', [$uid, $version, $state]);
        if (!$sealed) {
            throw new DomainException('账号已切换或解绑。');
        }
        $status = 'key';
        $page = [];
        $cooldown = 0;
        try {
            $keys = $this->keys();
            $secret = sodium_crypto_box_seal_open($sealed, $keys);
            $data = $secret ? json_decode($secret, true, flags: JSON_THROW_ON_ERROR) : [];
            if (($data['uid'] ?? null) === $uid && ($data['version'] ?? null) === $version) {
                $status = 'unavailable';
                $reply = $this->request([
                    'name' => $data['name'], 'password' => $data['password'],
                    'cookies' => $data['cookies'] ?? [], 'source' => $source,
                ]);
                $code = $reply['status'] ?? '';
                if ($code === 'ready' && !empty($reply['cookies']) && ($source === null || !empty($reply['page']))) {
                    $data['cookies'] = $reply['cookies'];
                    $sealed = sodium_crypto_box_seal(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), sodium_crypto_box_publickey($keys));
                    $page = ['account_page' => $reply['page'] ?? '', 'account_pdf' => $reply['pdf'] ?? ''];
                    $status = 'ready';
                } elseif (in_array($code, ['invalid', 'challenge', 'limited', 'expired', 'denied', 'unsupported'], true)) {
                    $status = $code;
                }
                $cooldown = match ($status) {
                    'challenge', 'limited' => min(604800, max(900, (int)($reply['retry'] ?? 0))),
                    'invalid', 'expired', 'unsupported' => 60,
                    default => 0,
                };
            }
        } catch (\Throwable) {
            // 仅回传固定状态，禁止记录请求、会话或网站返回的错误正文。
        }
        if ($status === 'denied' && $source !== null) {
            throw new DomainException(self::STATUS['denied']);
        }
        $this->db->executeStatement("UPDATE xmu_qoj_account SET state=?,sealed=?,checked_at=NOW(),
            retry_at=TIMESTAMPADD(SECOND,?,NOW()) WHERE userid=? AND version=? AND state=?", [
                $status, $sealed, $cooldown, $uid, $version, $state,
            ]);
        if ($status !== 'ready') {
            throw new DomainException(self::STATUS[$status]);
        }
        $this->requireReady($uid, $version);
        return $page;
    }

    private function request(#[\SensitiveParameter] array $data): array
    {
        $socket = getenv('XMU_QOJ_BROWSER_SOCKET') ?: '/run/xmu-judge-qoj-browser.sock';
        $stream = @stream_socket_client('unix://' . $socket, $errno, $reason, 3);
        if (!$stream) {
            return [];
        }
        try {
            stream_set_timeout($stream, 45);
            $line = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
            if (@fwrite($stream, $line) !== strlen($line)) {
                return [];
            }
            $buffer = '';
            $deadline = time() + 45;
            while (!feof($stream) && time() < $deadline && strlen($buffer) < 16000000) {
                $read = [$stream];
                $write = $except = null;
                $ready = @stream_select($read, $write, $except, 6);
                if ($ready === false) {
                    return [];
                }
                if (!$ready) {
                    $this->db->executeStatement('UPDATE xmu_qoj_worker SET heartbeat=NOW() WHERE id=1');
                    continue;
                }
                $buffer .= fread($stream, 65536);
                if (str_ends_with($buffer, "\n")) {
                    return json_decode($buffer, true, flags: JSON_THROW_ON_ERROR);
                }
            }
            return [];
        } finally {
            fclose($stream);
        }
    }
}
