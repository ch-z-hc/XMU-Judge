<?php declare(strict_types=1);

// 离线校验 Doctrine schema_filter 保护、SQL 迁移幂等约束与部署哈希完整性。
// 用法：php tests/schema_safety.php [webapp 目录]

$root = dirname(__DIR__);
$webapp = $argv[1] ?? null;

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$doctrineConfig = file_get_contents($root . '/extension/config/packages/xmu_doctrine.yaml');
check($doctrineConfig !== false, '缺少 extension/config/packages/xmu_doctrine.yaml');
check(preg_match('/schema_filter:\s*(["\']?)(~[^"\'\r\n]+~)\1/', $doctrineConfig, $m) === 1,
    'xmu_doctrine.yaml 必须声明有效的 schema_filter 正则');
$filter = $m[2];

// 1. 核对全部 scripts/*.sql：建表必须幂等，禁止破坏性 DROP TABLE / TRUNCATE，且自定义表均受 schema_filter 保护。
$sqlFiles = glob($root . '/scripts/*.sql');
check($sqlFiles !== false && count($sqlFiles) >= 14, '未找到完整的 scripts/*.sql 迁移脚本');
$customTables = [];
foreach ($sqlFiles as $path) {
    $name = basename($path);
    $sql = file_get_contents($path);
    check($sql !== false, "无法读取 $name");
    $stripped = preg_replace('/--[^\n]*|\/\*.*?\*\//s', '', $sql) ?? $sql;
    check(!preg_match('/\bDROP\s+(?:TABLE|DATABASE|SCHEMA)\b/i', $stripped), "$name 不得包含 DROP TABLE / DATABASE");
    check(!preg_match('/\bTRUNCATE\s+TABLE\b/i', $stripped), "$name 不得包含 TRUNCATE TABLE");

    if (preg_match_all('/\bCREATE\s+TABLE\b(\s+IF\s+NOT\s+EXISTS)?\s+`?([a-zA-Z0-9_]+)`?/i', $stripped, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $match) {
            check(trim($match[1]) !== '', "$name 中 CREATE TABLE {$match[2]} 缺少 IF NOT EXISTS");
            $table = $match[2];
            check(str_starts_with($table, 'xmu_'), "$name 中自定义表 $table 必须以 xmu_ 开头");
            $customTables[$table] = true;
        }
    }
}
check(count($customTables) >= 16, '解析到的 xmu_* 自定义表数量异常');
check(isset($customTables['xmu_private_submission']), '缺少私有题提交表');
check(isset($customTables['xmu_problem_deleted']), '缺少题库移除标记表');
foreach (array_keys($customTables) as $table) {
    check(preg_match($filter, $table) === 0, "schema_filter 未排除自定义表 $table");
}
check(preg_match($filter, 'sessions') === 0, 'schema_filter 必须继续排除 sessions 表');
foreach (['contest', 'problem', 'submission', 'team', 'user', 'testcase'] as $native) {
    check(preg_match($filter, $native) === 1, "schema_filter 不应误排除原生表 $native");
}

// 2. 核对 scripts/install.sh 的 extension_hash 包含 branding/jury 依赖的所有 PHP 脚本。
$install = file_get_contents($root . '/scripts/install.sh');
check($install !== false, '无法读取 scripts/install.sh');
foreach (['scripts/install.sh', 'scripts/package.py', 'scripts/extension.sh', '.github/workflows/ci.yml', 'MIGRATION.md'] as $path) {
    $contents = file_get_contents("$root/$path");
    foreach (['private_submission.sql', 'problem_deleted.sql'] as $migration) {
        check(str_contains($contents, $migration), "$path 未包含 $migration");
    }
}
foreach (['scripts/extension.sh', 'scripts/branding.php', 'scripts/jury.php', 'scripts/jury_views.php'] as $dep) {
    check(str_contains($install, $dep), "scripts/install.sh 的 extension_hash 缺少 $dep");
}

// 3. 若提供了 DOMjudge webapp 目录，使用真实 Symfony YAML 与 DoctrineBundle Configuration 验证合并结果。
if ($webapp !== null && is_file($webapp . '/vendor/autoload.php')) {
    require_once $webapp . '/vendor/autoload.php';
    $baseYaml = $webapp . '/config/packages/doctrine.yaml';
    check(is_file($baseYaml), '缺少上游 config/packages/doctrine.yaml');
    $base = Symfony\Component\Yaml\Yaml::parseFile($baseYaml);
    $override = Symfony\Component\Yaml\Yaml::parseFile($root . '/extension/config/packages/xmu_doctrine.yaml');
    $bag = new Symfony\Component\DependencyInjection\ParameterBag\ParameterBag([
        'kernel.debug' => false,
        'kernel.project_dir' => $webapp,
        'kernel.build_dir' => $webapp . '/var/cache',
        'env(resolve:DATABASE_URL)' => 'mysql://ci@localhost/domjudge',
    ]);
    $processor = new Symfony\Component\Config\Definition\Processor();
    $merged = $processor->processConfiguration(
        new Doctrine\Bundle\DoctrineBundle\DependencyInjection\Configuration(false),
        [$bag->resolveValue($base['doctrine'] ?? []), $bag->resolveValue($override['doctrine'] ?? [])]
    );
    $effective = $merged['dbal']['connections']['default']['schema_filter'] ?? null;
    check($effective === $filter, "Doctrine 配置合并后 schema_filter 异常：" . var_export($effective, true));
}

echo sprintf("Schema 安全保护与迁移约束检查通过（覆盖 %d 张 xmu_* 自定义表）。\n", count($customTables));
