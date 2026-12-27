<?php declare(strict_types=1);

namespace App\Service;

use DomainException;

final class XmuReviewPrivacy
{
    private static function strings(array $value): string
    {
        $parts = [];
        array_walk_recursive($value, static function ($s) use (&$parts): void {
            if (is_string($s)) {
                $parts[] = $s;
            }
        });
        return implode("\n", $parts);
    }

    /** 只取新出现的特征串。常用小整数、公开样例及草稿原文不能用来判断泄题。 */
    public static function check(array $reply, array $context, iterable $cases, ?callable $progress = null): void
    {
        $text = self::strings($reply);
        $known = self::strings($context);
        $needles = [];
        foreach (['/[a-zA-Z0-9_-]{12,}|(?:-?\d+\h+){4,}-?\d+|[\p{Han}]{8,}/u',
                  '/(?<![a-zA-Z0-9_-])[a-zA-Z0-9_-]++(?:[.+@:!~\/][a-zA-Z0-9_-]++)++/'] as $regex) {
            if (preg_match_all($regex, $text, $matches) === false) {
                throw new DomainException('无法核对建议中的数据片段，已停止检查。');
            }
            foreach (array_unique($matches[0]) as $literal) {
                if (strlen($literal) < 12 || str_contains($known, $literal)) {
                    continue;
                }
                $token = mb_strcut($literal, 0, 80, 'UTF-8');
                if (!str_contains($known, $token)) {
                    $needles[$token] = preg_quote($token, '~');
                }
            }
        }
        if (!$needles) {
            return;
        }
        $patterns = array_map(static fn(array $tokens) => '~' . implode('|', $tokens) . '~', array_chunk($needles, 100));
        foreach ($cases as $case) {
            if ($case['sample']) {
                continue;
            }
            if ($progress) {
                $progress('');
            }
            $pair = isset($case['load']) ? $case['load']() : $case;
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $pair['input']) !== 0 || preg_match($pattern, $pair['output']) !== 0) {
                    throw new DomainException('建议含原题隐藏数据片段，已停止检查。');
                }
            }
            unset($pair);
        }
    }
}
