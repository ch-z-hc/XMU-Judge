<?php declare(strict_types=1);

namespace App\Controller;

use ReflectionMethod;
use RuntimeException;

$webapp = $argv[1] ?? throw new RuntimeException('请指定 DOMserver 的 webapp 目录。');
require_once $webapp . '/vendor/autoload.php';
require_once __DIR__ . '/../extension/src/Controller/XmuProblemsetController.php';

// 只跟踪本进程创建的临时文件。模拟写到一半中断和关包后读取失败。
function tempnam(string $dir, string $prefix): string|false
{
    global $path;
    return $path = \tempnam($dir, $prefix);
}

function file_get_contents(string $file): string|false
{
    global $failRead;
    return $failRead ? false : \file_get_contents($file);
}

$download = new ReflectionMethod(XmuProblemsetController::class, 'testcaseZip');
$failure = new class implements \Stringable {
    public function __toString(): string
    {
        throw new RuntimeException('模拟写入中断');
    }
};
foreach ([true, false] as $samplesOnly) {
    foreach (['正常', '写入中断', '读取失败'] as $case) {
        $path = null;
        $failRead = $case === '读取失败';
        $rows = [['sample' => 1, 'input' => '0', 'output' => $case === '写入中断' ? $failure : "1\n"]];
        try {
            $response = $download->invoke(null, 1, $rows, $samplesOnly);
            if ($case !== '正常' || !str_starts_with($response->getContent(), "PK\x03\x04")) {
                throw new RuntimeException('空包或失败时仍返回下载响应');
            }
        } catch (RuntimeException $e) {
            if (!($case === '写入中断' && $e->getMessage() === '模拟写入中断')
                && !($failRead && $e->getMessage() === '无法生成测试数据包。')) {
                throw $e;
            }
        }
        if (!$path || file_exists($path)) {
            throw new RuntimeException("{$case}后未清理临时数据包。");
        }
    }
}
echo "样例与完整测试数据下载、写入和读取异常清理通过。\n";
