<?php declare(strict_types=1);

use App\Service\XmuAssistConfig;
use Doctrine\DBAL\Connection;

$webapp = $argv[1] ?? '/var/lib/xmu-judge/domserver/webapp';
require_once "$webapp/vendor/autoload.php";
require_once __DIR__ . '/../extension/src/Service/XmuAssistConfig.php';

/** 离线模拟 xmu_assist_config 与 user 表读写，不接触任何数据库。 */
final class FakeAssistConnection extends Connection
{
    /** @var array<int, array{username: string, enabled: int}> */
    public array $users = [];
    /** @var array<int, array<string, mixed>> */
    public array $configs = [];

    public function __construct() {}

    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        if (str_contains($query, 'FROM user WHERE userid = ? AND enabled = 1')) {
            $user = $this->users[(int)$params[0]] ?? null;
            return ($user && $user['enabled'] === 1) ? $user['username'] : false;
        }
        if (str_contains($query, 'FROM xmu_assist_config WHERE userid = ?')) {
            return isset($this->configs[(int)$params[0]]) ? 1 : false;
        }
        throw new RuntimeException("Unexpected fetchOne: $query");
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        if (str_contains($query, 'FROM xmu_assist_config WHERE userid = ?')) {
            return $this->configs[(int)$params[0]] ?? false;
        }
        throw new RuntimeException("Unexpected fetchAssociative: $query");
    }

    public function insert($table, array $data, array $types = []): int|string
    {
        if ($table !== 'xmu_assist_config') {
            throw new RuntimeException("Unexpected insert table: $table");
        }
        $this->configs[(int)$data['userid']] = $data;
        return 1;
    }

    public function update($table, array $data, array $criteria, array $types = []): int|string
    {
        if ($table !== 'xmu_assist_config') {
            throw new RuntimeException("Unexpected update table: $table");
        }
        $uid = (int)$criteria['userid'];
        $this->configs[$uid] = array_merge($this->configs[$uid] ?? ['userid' => $uid], $data);
        return 1;
    }

    public function delete($table, array $criteria, array $types = []): int|string
    {
        if ($table !== 'xmu_assist_config') {
            throw new RuntimeException("Unexpected delete table: $table");
        }
        $uid = (int)$criteria['userid'];
        $existed = isset($this->configs[$uid]);
        unset($this->configs[$uid]);
        return $existed ? 1 : 0;
    }
}

$expect = static function (bool $cond, string $msg): void {
    if (!$cond) {
        throw new RuntimeException($msg);
    }
};
$reject = static function (callable $fn, string $label): void {
    try {
        $fn();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException("应当拒绝：$label");
};

$db = new FakeAssistConnection();
$db->users = [
    1 => ['username' => 'admin', 'enabled' => 1],
    15 => ['username' => 'chzhc', 'enabled' => 1],
    16 => ['username' => 'CHZHC', 'enabled' => 0],
    20 => ['username' => 'alice', 'enabled' => 1],
    21 => ['username' => 'bob', 'enabled' => 1],
];

$config = new XmuAssistConfig($db, 'test-kernel-secret-value-for-xmu-judge');

$expect($config->canUseCodex(1) && $config->canUseCodex(15), 'admin 和 chzhc 应允许使用本机 Codex');
$expect(!$config->canUseCodex(16), '停用账号不能使用本机 Codex');
$expect(!$config->canUseCodex(20) && !$config->canUseCodex(21), '普通用户不能使用本机 Codex');

$adminView = $config->view(1);
$expect($adminView['canCodex'] && $adminView['configured'] && $adminView['provider'] === 'codex'
    && $adminView['providers'][0]['id'] === 'codex', 'admin 默认视图应为本机 Codex');
$expect($config->resolveForWorker(1) === ['type' => 'codex'], 'admin 默认应解析为 codex');
$expect($config->resolveForWorker(15) === ['type' => 'codex'], 'chzhc 默认应解析为 codex');

$aliceView = $config->view(20);
$expect(!$aliceView['canCodex'] && !$aliceView['configured'] && $aliceView['provider'] === ''
    && !in_array('codex', array_column($aliceView['providers'], 'id'), true), '普通用户不应看到本机 Codex');
$reject(fn() => $config->resolveForWorker(20), '未配置的普通用户不应解析成功');
$reject(fn() => $config->save(20, ['provider' => 'codex']), '普通用户不能保存 codex');
$reject(fn() => $config->save(20, ['provider' => 'deepseek', 'model' => 'deepseek-reasoner', 'api_key' => '']), '首次配置缺少密钥');

$saved = $config->save(20, ['provider' => 'deepseek', 'model' => 'deepseek-reasoner', 'api_key' => 'sk-test-1234567890']);
$expect($saved['configured'] && $saved['provider'] === 'deepseek' && $saved['model'] === 'deepseek-reasoner'
    && $saved['hasKey'] && $saved['keyHint'] === 'sk-••••7890' && !isset($saved['apiKey']), '保存 DeepSeek 视图有误');
$enc = $db->configs[20]['api_key_enc'] ?? null;
$expect(is_string($enc) && $enc !== '' && !str_contains($enc, 'sk-test-1234567890'), '密钥未加密存储');

$worker = $config->resolveForWorker(20);
$expect($worker === [
    'type' => 'api', 'provider' => 'deepseek', 'protocol' => 'openai',
    'baseUrl' => 'https://api.deepseek.com/v1', 'model' => 'deepseek-reasoner', 'apiKey' => 'sk-test-1234567890',
], '后台解析 DeepSeek 配置错误');

// 同一服务商修改模型时可留空沿用已保存密钥。
$updated = $config->save(20, ['provider' => 'deepseek', 'model' => 'deepseek-chat', 'api_key' => '']);
$expect($updated['model'] === 'deepseek-chat' && $config->resolveForWorker(20)['apiKey'] === 'sk-test-1234567890',
    '同服务商留空未能沿用密钥');

// 预设服务商修改为自定义代理地址时，不能沿用旧密钥且须通过 SSRF 校验。
$reject(fn() => $config->save(20, [
    'provider' => 'deepseek', 'base_url' => 'https://relay.example.com/v1', 'model' => 'deepseek-v4-pro', 'api_key' => '',
]), '预设服务商改地址时不应复用旧密钥');
$reject(fn() => $config->save(20, [
    'provider' => 'moonshot', 'base_url' => 'https://127.0.0.1/v1', 'model' => 'kimi-k3.1-pro', 'api_key' => 'sk-test-1234567890',
]), '预设服务商自定义内网地址应被拦截');
$moonshotIntl = $config->save(20, [
    'provider' => 'moonshot', 'base_url' => 'https://api.moonshot.ai/v1', 'model' => 'kimi-k3.1-pro', 'api_key' => 'sk-kimi-1234567890',
]);
$expect($moonshotIntl['baseUrl'] === 'https://api.moonshot.ai/v1'
    && $config->resolveForWorker(20)['baseUrl'] === 'https://api.moonshot.ai/v1', '预设服务商自定义公网地址保存失败');

// 切换服务商时绝不能沿用旧服务商的密钥。
$reject(fn() => $config->save(20, ['provider' => 'openai', 'model' => 'gpt-5', 'api_key' => '']),
    '切换服务商时留空不应复用旧密钥');

// 校验自定义地址的 SSRF 与格式拦截。
foreach ([
    '',
    'http://api.example.com/v1',
    'https://localhost/v1',
    'https://127.0.0.1/v1',
    'https://10.26.34.186/v1',
    'https://192.168.1.1/v1',
    'https://100.74.71.59/v1',
    'https://[::1]/v1',
    'https://xmuxcpc.cn/v1',
    'https://api.xmuxcpc.cn/v1',
    'https://xmuoj/v1',
    'https://foo.local/v1',
    'https://user:pass@api.example.com/v1',
    'https://api.example.com/v1?key=1',
    'https://api.example.com:22/v1',
] as $badUrl) {
    $reject(fn() => $config->save(20, [
        'provider' => 'custom', 'protocol' => 'openai', 'base_url' => $badUrl,
        'model' => 'gpt-5', 'api_key' => 'sk-custom-1234567890',
    ]), "非法自定义地址 $badUrl");
}

$custom = $config->save(20, [
    'provider' => 'custom', 'protocol' => 'anthropic', 'base_url' => 'https://relay.example.com/v1/',
    'model' => 'claude-sonnet-4-6', 'api_key' => 'sk-ant-9876543210',
]);
$expect($custom['configured'] && $custom['provider'] === 'custom' && $custom['protocol'] === 'anthropic'
    && $custom['baseUrl'] === 'https://relay.example.com/v1' && $custom['keyHint'] === 'sk-••••3210',
    '自定义接口保存结果有误');
$reject(fn() => $config->save(20, [
    'provider' => 'custom', 'protocol' => 'anthropic', 'base_url' => 'https://evil.example.com/v1',
    'model' => 'claude-sonnet-4-6', 'api_key' => '',
]), '修改自定义地址时留空不应复用旧密钥');

// 跨用户复制密文必须解密失败。
$db->configs[21] = ['userid' => 21] + $db->configs[20];
$reject(fn() => $config->resolveForWorker(21), '其他用户的密文不应被解密');

// 清除后普通用户回到未配置状态。
$cleared = $config->clear(20);
$expect(!$cleared['configured'] && !$cleared['hasKey'], '清除配置失败');
$reject(fn() => $config->resolveForWorker(20), '清除后不应继续解析');

// chzhc 切换到 API 后再切回本机 Codex，旧密钥应清除。
$config->save(15, ['provider' => 'openai', 'model' => 'gpt-5.4', 'api_key' => 'sk-chzhc-1234567890']);
$expect($config->resolveForWorker(15)['type'] === 'api', 'chzhc 切换到 API 失败');
$back = $config->save(15, ['provider' => 'codex']);
$expect($back['configured'] && $back['provider'] === 'codex' && !$back['hasKey'], '切回 Codex 后应清除旧密钥');
$expect(($db->configs[15]['api_key_enc'] ?? null) === null, '切回 Codex 未清空密文列');
$expect($config->resolveForWorker(15) === ['type' => 'codex'], '切回 Codex 后解析错误');

echo "AI 接口配置、权限、加密与 SSRF 校验测试通过。\n";
