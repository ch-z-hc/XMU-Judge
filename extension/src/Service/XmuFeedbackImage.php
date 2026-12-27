<?php declare(strict_types=1);

namespace App\Service;

use DomainException;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class XmuFeedbackImage
{
    public const MAX_BYTES = 8 * 1024 * 1024;
    public const MAX_COUNT = 4;

    /** @return list<string> 在转码前按原始内容和顺序识别重试，文件名不参与比较。 */
    public static function fingerprints(array $files): array
    {
        if (count($files) > self::MAX_COUNT) {
            throw new DomainException('每次最多发送 ' . self::MAX_COUNT . ' 张图片。');
        }
        $hashes = [];
        foreach ($files as $file) {
            if (!$file instanceof UploadedFile || !$file->isValid() || $file->getSize() > self::MAX_BYTES) {
                throw new DomainException('图片上传失败，请确认每张图片不超过 8 MB。');
            }
            $hash = hash_file('sha256', $file->getPathname());
            if ($hash === false) {
                throw new DomainException('无法读取图片，请换一张重试。');
            }
            $hashes[] = $hash;
        }
        return $hashes;
    }

    // 按文件内容判断类型。只保存重新编码的像素，不保留原文件名和元数据。
    public static function encode(UploadedFile $file): string
    {
        $path = $file->getPathname();
        $info = @getimagesize($path);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new DomainException('请选择 PNG、JPG 或 WebP 图片。');
        }
        [$w, $h] = $info;
        if (!$w || !$h || max($w, $h) > 16384 || $w * $h > 25000000) {
            throw new DomainException('图片尺寸过大，请缩小后再发。');
        }
        $image = @imagecreatefromstring(file_get_contents($path));
        if (!$image) {
            throw new DomainException('无法读取图片，请换一张重试。');
        }
        if (max($w, $h) > 4096) {
            $scale = 4096 / max($w, $h);
            $thumb = imagecreatetruecolor(max(1, (int)round($w * $scale)), max(1, (int)round($h * $scale)));
            imagealphablending($thumb, false);
            imagecopyresampled($thumb, $image, 0, 0, 0, 0, imagesx($thumb), imagesy($thumb), $w, $h);
            $image = $thumb;
        }
        imagepalettetotruecolor($image);
        imagesavealpha($image, true);
        ob_start();
        try {
            $ok = imagewebp($image, null, 91);
            $encoded = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (!$ok || !$encoded || strlen($encoded) > self::MAX_BYTES) {
            throw new DomainException('图片处理失败，请缩小图片后再试。');
        }
        return $encoded;
    }
}
