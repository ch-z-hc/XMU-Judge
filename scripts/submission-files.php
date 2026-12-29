<?php declare(strict_types=1);

// DOMjudge 9.0.2 的 API 在提交成功后才清理解压文件。校验失败、比赛改期等异常也要清理。
// 只适配发布包内的原文件。再次安装保持幂等，遇到其他版本或本机定制时不覆盖。
$path = 'src/Controller/API/SubmissionController.php';
$original = 'a91254afee520ee0faca442a069f15580fa24fbec75643edd0b133476e315365';
$updated = 'fc695d52ed5d790e48003c49debe47b8733cc3fb8d6d49d611885bd4d23ffc66';
$source = file_get_contents($path);
if (is_link($path) || $source === false || !in_array(hash('sha256', $source), [$original, $updated], true)) {
    throw new RuntimeException("请先核对 $path 与 DOMjudge 9.0.2 发布包的差异。");
}
if (hash('sha256', $source) === $updated) {
    return;
}

$start = strpos($source, '        if ($addSubmission->files) {');
$cleanup = strpos($source, '        // Clean up temporary if needed.', $start);
$end = strpos($source, '        if (!$submission) {', $cleanup);
$body = substr($source, $start, $cleanup - $start);
// tempnam 已创建文件，写入或打开 ZIP 失败时也需要删除。普通 multipart 文件仍交给 PHP 处理。
$body = strtr($body, [
    '                $tempFiles[] = $tempFileName;' . "\n" => '',
    '            unlink($tempZipFile);' . "\n" => '',
    '            if (file_put_contents($tempZipFile,' =>
        '            $tempFiles[] = $tempZipFile;' . "\n" . '            if (file_put_contents($tempZipFile,',
    '                if (file_put_contents($tempFileName,' =>
        '                $tempFiles[] = $tempFileName;' . "\n" . '                if (file_put_contents($tempFileName,',
]);
$body = preg_replace('/^ +/m', '    $0', rtrim($body));
$guarded = "        try {\n" . $body . "\n" . <<<'PHP'
        } finally {
            unset($zip);
            foreach ($tempFiles as $tempFile) {
                if (is_file($tempFile)) {
                    unlink($tempFile);
                }
            }
        }

PHP;
$result = substr($source, 0, $start) . $guarded . "\n" . substr($source, $end);
if (hash('sha256', $result) !== $updated) {
    throw new RuntimeException('API 提交临时文件清理适配未通过校验。');
}

$stage = tempnam(dirname($path), '.xmu-api-');
if (!$stage) {
    throw new RuntimeException("无法暂存 $path");
}
try {
    if (file_put_contents($stage, $result) !== strlen($result)
        || !chgrp($stage, filegroup($path)) || !chmod($stage, fileperms($path) & 0777)
        || !rename($stage, $path)) {
        throw new RuntimeException("无法更新 $path");
    }
} finally {
    if (is_file($stage)) {
        unlink($stage);
    }
}
