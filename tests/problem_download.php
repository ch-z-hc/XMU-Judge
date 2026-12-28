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

function tmpfile()
{
    global $spool;
    $file = \tmpfile();
    $spool = stream_get_meta_data($file)['uri'];
    return $file;
}

function fopen(string $file, string $mode)
{
    global $failRead;
    return $failRead ? false : \fopen($file, $mode);
}

function fpassthru($stream): int|false
{
    global $failSend, $opened;
    $opened = $stream;
    if ($failSend) {
        throw new RuntimeException('模拟下载中断');
    }
    return \fpassthru($stream);
}

foreach (['写入中断', '读取失败', '下载中断'] as $case) {
    $path = $spool = $opened = null;
    $failRead = $case === '读取失败';
    $failSend = $case === '下载中断';
    try {
        $rows = [['sample' => 0, 'input' => '1', 'output' => $case === '写入中断' ? $failure : '2']];
        $download->invoke(null, 2, $rows, false, true)->sendContent();
        throw new RuntimeException('大包下载未捕获异常');
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== ($failRead ? '无法生成测试数据包。' : "模拟{$case}")) {
            throw $e;
        }
    }
    if (!$path || !$spool || file_exists($path) || file_exists($spool) || is_resource($opened)) {
        throw new RuntimeException("大包{$case}后临时文件或句柄未释放。");
    }
}

$failRead = $failSend = false;
$large = static function (): \Generator {
    for ($i = 0; $i < 16; ++$i) {
        $answer = $i === 2 ? '' : ($i % 2 ? "1\r\n2\n" : '3');
        $input = str_repeat(chr(65 + $i), 16 * 1024 * 1024 - strlen($answer));
        yield ['sample' => $i === 0 || $i === 9, 'input' => $input, 'output' => $answer];
    }
};
$start = memory_get_usage(true);
$response = $download->invoke(null, 3, $large(), false, true);
if (!$response instanceof \Symfony\Component\HttpFoundation\StreamedResponse
    || $response->headers->get('Content-Disposition') !== 'attachment; filename="problem-3-testdata.zip"'
    || $response->headers->get('Content-Type') !== 'application/zip'
    || !$response->headers->hasCacheControlDirective('no-store') || !$response->headers->hasCacheControlDirective('private')
    || file_exists($path) || file_exists($spool)) {
    throw new RuntimeException('大包响应头、响应类型或临时文件状态错误。');
}
ob_start();
$response->sendContent();
$bytes = ob_get_clean();
if (is_resource($opened) || strlen($bytes) !== (int)$response->headers->get('Content-Length')
    || memory_get_peak_usage(true) - $start > 128 * 1024 * 1024) {
    throw new RuntimeException('大包流式传输未完整结束或内存占用过高。');
}
$copy = \tempnam(sys_get_temp_dir(), 'xmu-download-check-');
$zip = new \ZipArchive();
try {
    if (file_put_contents($copy, $bytes) !== strlen($bytes) || $zip->open($copy) !== true || $zip->numFiles !== 32) {
        throw new RuntimeException('大包格式或文件数量错误。');
    }
    $sample = $test = $index = 0;
    foreach ($large() as $row) {
        $base = $row['sample'] ? 'sample' . ++$sample : (string)++$test;
        foreach (['in' => 'input', 'ans' => 'output'] as $extension => $field) {
            if ($zip->getNameIndex($index) !== "$base.$extension" || $zip->getFromIndex($index++) !== $row[$field]) {
                throw new RuntimeException('大包文件名、顺序或内容不一致。');
            }
        }
    }
} finally {
    unset($zip);
    unlink($copy);
}
echo "256 MiB 测试数据包逐文件核对、流式输出与异常清理通过。\n";
