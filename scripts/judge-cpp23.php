<?php declare(strict_types=1);

// 单独安装 GNU C++23，已有语言、编译脚本及比赛和题目白名单保持原样。
use App\Entity\{Executable, ExecutableFile, ImmutableExecutable, Language};
use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;

if (PHP_SAPI !== 'cli' || $argc !== 3 || !in_array($argv[2], ['--enable', '--check'], true)) {
    throw new RuntimeException('用法 php scripts/judge-cpp23.php <webapp> --enable 或 --check');
}
require_once $argv[1] . '/config/load_db_secrets.php';
(new Dotenv())->bootEnv(WEBAPPDIR . '/.env');
$kernel = new Kernel($_ENV['APP_ENV'], false);
$kernel->boot();
$em = $kernel->getContainer()->get('doctrine')->getManager();
$db = $em->getConnection();
$socket = getenv('MYSQL_UNIX_PORT');
if ($socket && $db->fetchOne('SELECT @@socket') !== $socket) {
    throw new RuntimeException('数据库套接字与指定目标不符。');
}

$run = <<<'SH'
#!/bin/sh
set -eu
dest="$1"
shift 2
exec g++ -std=gnu++23 -x c++ -Wall -O2 -static -pipe -o "$dest" "$@"
SH;
$files = [];
foreach (['run' => $run . "\n", 'build' => "#!/bin/sh\nexit 0\n"] as $name => $content) {
    $files[] = (new ExecutableFile())->setFilename($name)->setRank(count($files))
        ->setFileContent($content)->setIsExecutable(true);
}
$bundle = new ImmutableExecutable($files);

$created = $em->wrapInTransaction(function () use ($db, $em, $bundle, $files, $argv) {
    $old = $db->fetchOne("SELECT langid FROM language WHERE langid='cpp' FOR UPDATE");
    if ($old !== 'cpp') {
        throw new RuntimeException('找不到原有 C++ 语言。');
    }
    $id = 'cpp23';
    $extensions = $em->find(Language::class, 'cpp')->getExtensions();
    $language = $em->find(Language::class, $id);
    $compiler = $em->find(Executable::class, $id);
    if ($language || $compiler) {
        if (!$language || !$compiler || $language->getCompileExecutable() !== $compiler
            || $compiler->getType() !== 'compile' || $language->getExternalid() !== $id
            || $language->getCompileExecutableHash() !== $bundle->getHash()
            || $language->getName() !== 'GNU C++23' || $language->getExtensions() !== $extensions
            || !$language->getAllowSubmit() || !$language->getAllowJudge()
            || !$language->getFilterCompilerFiles() || $language->getRequireEntryPoint()
            || $language->getCompilerVersionCommand() !== 'g++ --version' || $language->getTimeFactor() !== 1.0) {
            throw new RuntimeException('已有 cpp23 配置不一致，请在评委端检查。');
        }
        return false;
    }
    if ($argv[2] === '--check' || $db->fetchOne("SELECT 1 FROM language WHERE externalid='cpp23'")) {
        throw new RuntimeException('未安装 cpp23 或外部编号已被占用。');
    }
    foreach ($files as $file) {
        $em->persist($file);
    }
    $em->persist($bundle);
    $compiler = (new Executable())->setExecid($id)->setDescription('GNU C++23')
        ->setType('compile')->setImmutableExecutable($bundle);
    $em->persist($compiler);
    $language = (new Language())->setLangid($id)->setExternalid($id)->setName('GNU C++23')
        ->setExtensions($extensions)->setCompileExecutable($compiler)->setCompilerVersionCommand('g++ --version');
    $em->persist($language);
    return true;
});
echo $created ? "已新增 GNU C++23。\n" : "GNU C++23 配置已核对。\n";
