<?php declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use DomainException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** 每位用户自行配置 AI 验题接口，仅指定账号可使用本机 Codex。 */
final class XmuAssistConfig
{
    public const DEFAULT_CODEX_USERS = ['admin', 'chzhc'];

    public const PROTOCOLS = [
        'openai' => 'OpenAI 兼容',
        'anthropic' => 'Anthropic',
        'gemini' => 'Gemini',
    ];

    /** @var array<string, array{label: string, protocol: string, baseUrl: string, defaultModel: string, models: list<string>, placeholder: string}> */
    public const PROVIDERS = [
        'openai' => [
            'label' => 'OpenAI',
            'protocol' => 'openai',
            'baseUrl' => 'https://api.openai.com/v1',
            'defaultModel' => 'gpt-6.3-astra',
            'models' => ['gpt-6.3-astra', 'gpt-6.2-sol', 'gpt-6.1-sol', 'gpt-6.1-terra', 'gpt-6-luna'],
            'placeholder' => '如 gpt-6.3-astra',
        ],
        'anthropic' => [
            'label' => 'Anthropic',
            'protocol' => 'anthropic',
            'baseUrl' => 'https://api.anthropic.com/v1',
            'defaultModel' => 'claude-opus-5-6',
            'models' => ['claude-opus-5-6', 'claude-sonnet-5-6', 'claude-fable-5-2', 'claude-haiku-5-5'],
            'placeholder' => '如 claude-opus-5-6',
        ],
        'gemini' => [
            'label' => 'Gemini',
            'protocol' => 'gemini',
            'baseUrl' => 'https://generativelanguage.googleapis.com/v1beta',
            'defaultModel' => 'gemini-4-carbon',
            'models' => ['gemini-4-carbon', 'gemini-4-neon', 'gemini-4-hydrogen', 'gemini-3.8-flash', 'gemini-3.5-flash-lite'],
            'placeholder' => '如 gemini-4-carbon',
        ],
        'deepseek' => [
            'label' => 'DeepSeek',
            'protocol' => 'openai',
            'baseUrl' => 'https://api.deepseek.com/v1',
            'defaultModel' => 'deepseek-v4-pro',
            'models' => ['deepseek-v4-pro', 'deepseek-flash', 'deepseek-reasoner', 'deepseek-chat'],
            'placeholder' => '如 deepseek-v4-pro',
        ],
        'moonshot' => [
            'label' => 'Kimi',
            'protocol' => 'openai',
            'baseUrl' => 'https://api.moonshot.cn/v1',
            'defaultModel' => 'kimi-k3.1-pro',
            'models' => ['kimi-k3.1-pro', 'kimi-k3.1-pro-highspeed', 'kimi-k3.2-flash', 'kimi-k3'],
            'placeholder' => '如 kimi-k3.1-pro',
        ],
        'dashscope' => [
            'label' => '阿里云百炼',
            'protocol' => 'openai',
            'baseUrl' => 'https://dashscope.aliyuncs.com/compatible-mode/v1',
            'defaultModel' => 'qwen-max',
            'models' => ['qwen-max', 'qwen-plus', 'qwen3-max-2026-01-23', 'qwen-turbo'],
            'placeholder' => '如 qwen-max',
        ],
        'zhipu' => [
            'label' => '智谱 GLM',
            'protocol' => 'openai',
            'baseUrl' => 'https://open.bigmodel.cn/api/paas/v4',
            'defaultModel' => 'glm-5.4',
            'models' => ['glm-5.4', 'glm-5.3', 'glm-5.3-flash', 'glm-4.7'],
            'placeholder' => '如 glm-5.4',
        ],
        'ark' => [
            'label' => '火山方舟',
            'protocol' => 'openai',
            'baseUrl' => 'https://ark.cn-beijing.volces.com/api/v3',
            'defaultModel' => 'doubao-seed-2-1-pro-260915',
            'models' => ['doubao-seed-2-1-pro-260915', 'doubao-seed-2-1-turbo-260628', 'doubao-seed-code', 'doubao-seed-evolving'],
            'placeholder' => '模型名或接入点 ID，如 ep-...',
        ],
        'siliconflow' => [
            'label' => '硅基流动',
            'protocol' => 'openai',
            'baseUrl' => 'https://api.siliconflow.cn/v1',
            'defaultModel' => 'deepseek-ai/DeepSeek-R1',
            'models' => ['deepseek-ai/DeepSeek-R1', 'deepseek-ai/DeepSeek-V3', 'Qwen/Qwen3-235B-A22B'],
            'placeholder' => '如 deepseek-ai/DeepSeek-R1',
        ],
        'openrouter' => [
            'label' => 'OpenRouter',
            'protocol' => 'openai',
            'baseUrl' => 'https://openrouter.ai/api/v1',
            'defaultModel' => 'openai/gpt-6.3-astra',
            'models' => ['openai/gpt-6.3-astra', 'anthropic/claude-opus-5-6', 'google/gemini-4-carbon', 'deepseek/deepseek-v4-pro'],
            'placeholder' => '如 openai/gpt-6.3-astra',
        ],
        'custom' => [
            'label' => '自定义接口',
            'protocol' => 'openai',
            'baseUrl' => '',
            'defaultModel' => '',
            'models' => [],
            'placeholder' => '输入模型 ID',
        ],
    ];

    public function __construct(
        private readonly Connection $db,
        #[Autowire('%kernel.secret%')] private readonly string $secret,
    ) {}

    /** @return list<string> */
    public static function codexUsers(): array
    {
        $configured = getenv('XMU_ASSIST_CODEX_USERS');
        if ($configured === false || trim($configured) === '') {
            return self::DEFAULT_CODEX_USERS;
        }
        $names = array_map(static fn(string $item) => strtolower(trim($item)), explode(',', $configured));
        return array_values(array_unique(array_filter($names, static fn(string $item) => $item !== '')));
    }

    public function canUseCodex(int $uid): bool
    {
        $username = $this->db->fetchOne('SELECT username FROM user WHERE userid = ? AND enabled = 1', [$uid]);
        return is_string($username) && in_array(strtolower($username), self::codexUsers(), true);
    }

    /** 前端展示所需的安全配置，不包含明文密钥。 */
    public function view(int $uid): array
    {
        $canCodex = $this->canUseCodex($uid);
        $row = $this->row($uid);
        $providers = [];
        if ($canCodex) {
            $providers[] = [
                'id' => 'codex',
                'label' => '本机 Codex',
                'protocol' => 'codex',
                'defaultBaseUrl' => '',
                'defaultModel' => '',
                'models' => [],
                'placeholder' => '',
            ];
        }
        foreach (self::PROVIDERS as $id => $meta) {
            $providers[] = [
                'id' => $id,
                'label' => $meta['label'],
                'protocol' => $meta['protocol'],
                'defaultBaseUrl' => $meta['baseUrl'],
                'defaultModel' => $meta['defaultModel'],
                'models' => $meta['models'],
                'placeholder' => $meta['placeholder'],
            ];
        }

        $base = [
            'canCodex' => $canCodex,
            'configured' => false,
            'provider' => '',
            'providerLabel' => '',
            'protocol' => '',
            'baseUrl' => '',
            'model' => '',
            'hasKey' => false,
            'keyHint' => '',
            'providers' => $providers,
            'protocols' => self::PROTOCOLS,
        ];

        if (!$row || $row['provider'] === 'codex') {
            if ($canCodex) {
                return [
                    'configured' => true,
                    'provider' => 'codex',
                    'providerLabel' => '本机 Codex',
                    'protocol' => 'codex',
                ] + $base;
            }
            return $base;
        }

        $provider = $row['provider'];
        if (!isset(self::PROVIDERS[$provider])) {
            return $base;
        }
        $meta = self::PROVIDERS[$provider];
        $protocol = $provider === 'custom'
            ? (isset(self::PROTOCOLS[$row['protocol']]) ? $row['protocol'] : 'openai')
            : $meta['protocol'];
        $baseUrl = (string)$row['base_url'];
        $model = (string)$row['model'];
        $hasKey = is_string($row['api_key_enc']) && $row['api_key_enc'] !== '';
        $configured = $hasKey && $model !== '' && ($provider !== 'custom' || $baseUrl !== '');

        return [
            'configured' => $configured,
            'provider' => $provider,
            'providerLabel' => $meta['label'],
            'protocol' => $protocol,
            'baseUrl' => $baseUrl,
            'model' => $model,
            'hasKey' => $hasKey,
            'keyHint' => $hasKey ? ((string)$row['key_hint'] ?: '已保存') : '',
        ] + $base;
    }

    public function save(int $uid, array $input): array
    {
        $canCodex = $this->canUseCodex($uid);
        $provider = trim((string)($input['provider'] ?? ''));

        if ($provider === 'codex') {
            if (!$canCodex) {
                throw new DomainException('当前账号未授权使用本机 Codex，请配置自己的 API 接口。');
            }
            $this->upsert($uid, [
                'provider' => 'codex',
                'protocol' => 'codex',
                'base_url' => '',
                'model' => '',
                'api_key_enc' => null,
                'key_hint' => '',
            ]);
            return $this->view($uid);
        }

        [$protocol, $storedBaseUrl, $effectiveBaseUrl] = $this->validateTarget($provider, $input);

        $model = trim((string)($input['model'] ?? ''));
        if ($model === '' || strlen($model) > 128 || !preg_match('/^[\x21-\x7e]+$/D', $model)) {
            throw new DomainException('请选择或填写有效的模型名称（仅限可见 ASCII 字符，最多 128 字符）。');
        }

        $rawKey = trim((string)($input['api_key'] ?? ''));
        $existing = $this->row($uid);
        if ($rawKey !== '') {
            if (strlen($rawKey) > 512 || !preg_match('/^[\x21-\x7e]+$/D', $rawKey)) {
                throw new DomainException('API Key 格式无效，请检查是否包含多余空格或换行。');
            }
            $encrypted = $this->encryptKey($uid, $rawKey);
            $hint = self::maskKey($rawKey);
        } else {
            // 仅在同一服务商且接口地址完全一致时复用已保存密钥，避免把密钥误发给其他接口。
            if (!$this->canReuseSavedKey($existing, $provider, $effectiveBaseUrl)) {
                throw new DomainException('请填写 API Key。');
            }
            $encrypted = $existing['api_key_enc'];
            $hint = (string)$existing['key_hint'];
        }

        $this->upsert($uid, [
            'provider' => $provider,
            'protocol' => $protocol,
            'base_url' => $storedBaseUrl,
            'model' => $model,
            'api_key_enc' => $encrypted,
            'key_hint' => $hint,
        ]);
        return $this->view($uid);
    }

    public function clear(int $uid): array
    {
        try {
            $this->db->delete('xmu_assist_config', ['userid' => $uid]);
        } catch (TableNotFoundException) {
            // 尚未建表时视作已清除。
        }
        return $this->view($uid);
    }

    /** 实时向服务商 /models 拉取可用模型列表，仅通过不含 Codex 凭据的独立套接字执行。 */
    public function fetchModels(int $uid, array $input): array
    {
        $provider = trim((string)($input['provider'] ?? ''));
        if ($provider === 'codex') {
            throw new DomainException('本机 Codex 无需获取模型列表。');
        }
        [$protocol, , $effectiveBaseUrl] = $this->validateTarget($provider, $input);

        $rawKey = trim((string)($input['api_key'] ?? ''));
        if ($rawKey !== '') {
            if (strlen($rawKey) > 512 || !preg_match('/^[\x21-\x7e]+$/D', $rawKey)) {
                throw new DomainException('API Key 格式无效，请检查是否包含多余空格或换行。');
            }
            $apiKey = $rawKey;
        } else {
            $existing = $this->row($uid);
            if (!$this->canReuseSavedKey($existing, $provider, $effectiveBaseUrl)) {
                throw new DomainException('请先填写 API Key 再获取模型列表。');
            }
            $apiKey = $this->decryptKey($uid, (string)$existing['api_key_enc']);
        }

        $payload = json_encode([
            'provider' => $provider,
            'protocol' => $protocol,
            'baseUrl' => $effectiveBaseUrl,
            'apiKey' => $apiKey,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

        $socketPath = getenv('XMU_ASSIST_MODELS_SOCKET') ?: '/run/xmu-judge-assist-models.sock';
        $socket = @stream_socket_client('unix://' . $socketPath, $errno, $error, 3);
        if (!$socket) {
            throw new DomainException('模型列表查询服务暂时不可用，可直接选择预设模型或手动输入模型名。');
        }
        try {
            stream_set_timeout($socket, 18);
            for ($at = 0; $at < strlen($payload); $at += $written) {
                $written = @fwrite($socket, substr($payload, $at, 16384));
                if (!$written) {
                    throw new DomainException('无法发送模型列表查询请求，请稍后重试。');
                }
            }
            $line = '';
            while (!feof($socket) && strlen($line) <= 128 * 1024) {
                $chunk = @fread($socket, 16384);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $line .= $chunk;
                if (str_ends_with($line, "\n")) {
                    break;
                }
            }
        } finally {
            fclose($socket);
        }

        $reply = json_decode($line, true);
        if (!is_array($reply)) {
            throw new DomainException('未获取到有效的模型列表，可手动输入模型名称。');
        }
        if (isset($reply['error'])) {
            throw new DomainException(match ($reply['error']) {
                'auth' => 'API Key 认证失败，请检查密钥、权限或余额。',
                'rate_limit' => '请求过于频繁或额度不足，请稍后重试。',
                'model_not_found' => '该接口未提供 /models 列表端点，可直接手动输入模型名称。',
                'blocked_url' => '接口地址不受支持，仅允许公网 HTTPS 地址。',
                'timeout' => '获取模型列表超时，请检查接口地址或稍后重试。',
                'network' => '无法连接到该接口地址，请检查域名和网络。',
                default => '获取模型列表失败，可直接使用预设或手动输入模型名称。',
            });
        }
        $models = $reply['models'] ?? null;
        if (!is_array($models) || !$models) {
            throw new DomainException('接口返回了空的模型列表，可手动输入模型名称。');
        }
        return ['models' => array_values(array_filter($models, 'is_string'))];
    }

    /** 提交检查任务前校验账号已有可用的模型接口。 */
    public function requireReady(int $uid): void
    {
        $this->resolveForWorker($uid);
    }

    /** 仅在后台检查进程中解析后端配置与明文密钥。 */
    public function resolveForWorker(int $uid): array
    {
        $canCodex = $this->canUseCodex($uid);
        $row = $this->row($uid);

        if (!$row || $row['provider'] === 'codex') {
            if ($canCodex) {
                return ['type' => 'codex'];
            }
            throw new DomainException('请先配置 AI 接口后再发起验题。');
        }

        $provider = $row['provider'];
        if (!isset(self::PROVIDERS[$provider])) {
            throw new DomainException('当前 AI 接口配置无效，请重新配置。');
        }
        $meta = self::PROVIDERS[$provider];
        $protocol = $provider === 'custom' ? (string)$row['protocol'] : $meta['protocol'];
        if (!isset(self::PROTOCOLS[$protocol])) {
            throw new DomainException('当前 AI 接口协议无效，请重新配置。');
        }
        $rawBase = trim((string)$row['base_url']);
        $baseUrl = $rawBase !== '' ? self::validateBaseUrl($rawBase) : $meta['baseUrl'];
        if ($baseUrl === '') {
            throw new DomainException('当前 AI 接口地址无效，请重新配置。');
        }
        $model = trim((string)$row['model']);
        if ($model === '' || strlen($model) > 128 || !preg_match('/^[\x21-\x7e]+$/D', $model)) {
            throw new DomainException('当前 AI 模型名称无效，请重新配置。');
        }
        if (!is_string($row['api_key_enc']) || $row['api_key_enc'] === '') {
            throw new DomainException('请先配置 API Key 后再发起验题。');
        }
        $apiKey = $this->decryptKey($uid, $row['api_key_enc']);
        return [
            'type' => 'api',
            'provider' => $provider,
            'protocol' => $protocol,
            'baseUrl' => $baseUrl,
            'model' => $model,
            'apiKey' => $apiKey,
        ];
    }

    /** @return array{string, string, string} [protocol, storedBaseUrl, effectiveBaseUrl] */
    private function validateTarget(string $provider, array $input): array
    {
        if (!isset(self::PROVIDERS[$provider])) {
            throw new DomainException('请选择有效的模型服务商。');
        }
        $meta = self::PROVIDERS[$provider];
        $protocol = $provider === 'custom' ? trim((string)($input['protocol'] ?? 'openai')) : $meta['protocol'];
        if (!isset(self::PROTOCOLS[$protocol])) {
            throw new DomainException('请选择有效的接口协议。');
        }
        $rawUrl = rtrim(trim((string)($input['base_url'] ?? '')), '/');
        if ($provider === 'custom') {
            $validated = self::validateBaseUrl($rawUrl);
            return [$protocol, $validated, $validated];
        }
        if ($rawUrl === '' || $rawUrl === $meta['baseUrl']) {
            return [$protocol, '', $meta['baseUrl']];
        }
        $validated = self::validateBaseUrl($rawUrl);
        return [$protocol, $validated, $validated];
    }

    private function canReuseSavedKey(?array $existing, string $provider, string $effectiveBaseUrl): bool
    {
        if (!$existing || $existing['provider'] !== $provider
            || !is_string($existing['api_key_enc']) || $existing['api_key_enc'] === '') {
            return false;
        }
        $existingBase = trim((string)$existing['base_url']);
        if ($existingBase === '' && isset(self::PROVIDERS[$provider])) {
            $existingBase = self::PROVIDERS[$provider]['baseUrl'];
        }
        return rtrim($existingBase, '/') === rtrim($effectiveBaseUrl, '/');
    }

    public static function validateBaseUrl(string $raw): string
    {
        $url = rtrim(trim($raw), '/');
        if ($url === '' || strlen($url) > 256 || preg_match('/[\x00-\x20\x7f]/', $url)) {
            throw new DomainException('请填写有效的接口地址（HTTPS）。');
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https') {
            throw new DomainException('接口地址必须使用 https:// 开头。');
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new DomainException('接口地址不能包含认证信息、查询参数或锚点。');
        }
        $host = strtolower($parts['host'] ?? '');
        $unbracketed = trim($host, '[]');
        if ($unbracketed === '' || !preg_match('/^[a-z0-9.\-:]+$/D', $unbracketed)) {
            throw new DomainException('接口域名无效。');
        }
        if (self::isBlockedHost($unbracketed)) {
            throw new DomainException('接口地址不受支持，仅允许公网 HTTPS 地址。');
        }
        if (isset($parts['port']) && $parts['port'] !== 443 && ($parts['port'] < 1024 || $parts['port'] > 65535)) {
            throw new DomainException('接口端口不受支持。');
        }
        return $url;
    }

    public static function isBlockedHost(string $host): bool
    {
        $host = rtrim(strtolower($host), '.');
        if ($host === '' || $host === 'localhost' || $host === 'xmuoj' || $host === 'xmuxcpc.cn'
            || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal') || str_ends_with($host, '.xmuxcpc.cn')) {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return true;
            }
            // 额外拒绝 RFC 6598 共享地址段（100.64.0.0/10，含 Tailscale 等内网地址）。
            $long = ip2long($host);
            if ($long !== false && ($long & 0xFFC00000) === 0x64400000) {
                return true;
            }
        }
        return false;
    }

    public static function maskKey(string $key): string
    {
        $len = strlen($key);
        if ($len >= 12) {
            return substr($key, 0, 3) . '••••' . substr($key, -4);
        }
        if ($len >= 6) {
            return '••••' . substr($key, -2);
        }
        return '已保存';
    }

    private function deriveKey(int $uid): string
    {
        return hash_hmac('sha256', "xmu-assist-api-key:$uid", $this->secret, true);
    }

    private function encryptKey(int $uid, string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plain, $nonce, $this->deriveKey($uid));
        return base64_encode($nonce . $cipher);
    }

    private function decryptKey(int $uid, string $encoded): string
    {
        $raw = base64_decode($encoded, true);
        if (!is_string($raw) || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new DomainException('已保存的 API Key 无法读取，请重新保存。');
        }
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open($cipher, $nonce, $this->deriveKey($uid));
        if (!is_string($plain) || $plain === '') {
            throw new DomainException('已保存的 API Key 无法读取，请重新保存。');
        }
        return $plain;
    }

    private function row(int $uid): ?array
    {
        try {
            return $this->db->fetchAssociative(
                'SELECT provider, protocol, base_url, model, api_key_enc, key_hint FROM xmu_assist_config WHERE userid = ?',
                [$uid]
            ) ?: null;
        } catch (TableNotFoundException) {
            return null;
        }
    }

    private function upsert(int $uid, array $values): void
    {
        $exists = $this->db->fetchOne('SELECT 1 FROM xmu_assist_config WHERE userid = ?', [$uid]);
        if ($exists) {
            $this->db->update('xmu_assist_config', $values, ['userid' => $uid]);
        } else {
            $this->db->insert('xmu_assist_config', ['userid' => $uid] + $values);
        }
    }
}
