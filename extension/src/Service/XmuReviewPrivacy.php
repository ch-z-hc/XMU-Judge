<?php declare(strict_types=1);

namespace App\Service;

use DomainException;

final class XmuReviewPrivacy
{
    public const MATCHED = 1201;
    private const CACHE_BYTES = 32 * 1024 * 1024;
    private const CACHE_CASES = 1024;
    private const CACHE_FEATURES = 4096;
    private const SCAN_ERROR = '无法核对建议中的数据片段，已停止检查。';

    private array $checked = [];
    private array $pairs = [];
    private array $alphabets = [];
    private int $cachedBytes = 0;

    /** 每次检查只绑定一份测试点快照，不在任务间共享。 */
    public function __construct(private readonly iterable $cases = []) {}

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

    public static function check(array $reply, array $context, iterable $cases, ?callable $progress = null): void
    {
        (new self($cases))->inspect($reply, $context, $progress);
    }

    /** 仅丢弃命中隐藏点的新增边界样例。其余字段仍须整体验证，原位修复不能跳过。 */
    public function checkedReply(array $reply, array $context, callable $progress): array
    {
        try {
            $this->inspect($reply, $context, $progress);
            return $reply;
        } catch (DomainException $error) {
            $tests = $reply['extraTests'] ?? [];
            if ($error->getCode() !== self::MATCHED || !is_array($this->cases)
                || !is_array($tests) || !array_is_list($tests) || !$tests || count($tests) > 10
                || count($tests) > ($context['extraTestLimit'] ?? 0) || isset($context['repair']['manualIndex'])) {
                throw $error;
            }
        }
        $reply['extraTests'] = [];
        $this->inspect($reply, $context, $progress);
        foreach ($tests as $item) {
            try {
                $this->inspect([$item], $context, $progress);
                $reply['extraTests'][] = $item;
            } catch (DomainException $error) {
                if ($error->getCode() !== self::MATCHED) {
                    throw $error;
                }
            }
        }
        if (!$reply['extraTests'] && empty($reply['changes'])) {
            throw new DomainException('建议疑似包含原题隐藏数据片段。', self::MATCHED);
        }
        return $reply;
    }

    private static function common(string $literal): bool
    {
        if (str_replace(mb_substr($literal, 0, 1, 'UTF-8'), '', $literal) === '') {
            return true;
        }
        if (preg_match('/^-?[0-9]++(?:\h++-?[0-9]++)*+$/uD', $literal) !== 1) {
            return false;
        }
        $values = preg_split('/\h++/u', $literal);
        if (!$values) {
            return false;
        }
        if (count($values) === 1) {
            $digits = ltrim($literal, '-');
            if (preg_match('/^10+$/D', $digits)
                || in_array($digits, ['9223372036854775808', '18446744073709551615', '18446744073709551616'], true)) {
                return true;
            }
            $n = (int)$digits;
            return (string)$n === $digits && ($n === PHP_INT_MAX || ($n & ($n - 1)) === 0 || ($n & ($n + 1)) === 0);
        }

        // 短小整数列和等差构造很常见，排列与长随机序列仍需核对。
        if (count($values) <= 10 && count(array_unique($values)) <= 4 && preg_match('/[0-9]{2}/', $literal) === 0) {
            return true;
        }
        // 元素个数后接从小编号开始的连续下标。
        if (count($values) <= 101 && $values[0] === (string)(count($values) - 1)
            && in_array($values[1], ['0', '1', '2', '3'], true)) {
            $start = (int)$values[1];
            if (array_slice($values, 1) === array_map('strval', range($start, $start + count($values) - 2))) {
                return true;
            }
        }
        $previous = $step = null;
        foreach ($values as $value) {
            if (strlen($value) > 18) {
                return false;
            }
            $n = (int)$value;
            if ($previous !== null) {
                $step ??= $n - $previous;
                if ($n - $previous !== $step) {
                    return false;
                }
            }
            $previous = $n;
        }
        return true;
    }

    private function features(array $reply, array $context): array
    {
        // 仅排除独立的补零小数。否则 0.500000000000 会把小数部分也当成长整数匹配。
        $text = preg_replace('/(?<!\S)-?(?:0|[1-9][0-9]{0,2})\.[0-9]{0,3}0{6,}(?!\S)/', ' ', self::strings($reply));
        if ($text === null) {
            throw new DomainException(self::SCAN_ERROR);
        }
        $known = self::strings($context);
        $needles = [];
        foreach (['/[a-zA-Z0-9_-]{12,}+|-?\d++(?:\h++-?\d++){4,}+|\p{Han}{12,}+/u',
                  '/(?<![a-zA-Z0-9_-])[a-zA-Z0-9_-]++(?:[.+@:!~\/][a-zA-Z0-9_-]++)++/'] as $regex) {
            if (preg_match_all($regex, $text, $matches) === false) {
                throw new DomainException(self::SCAN_ERROR);
            }
            foreach (array_unique($matches[0]) as $literal) {
                if (strlen($literal) < 12 || self::common($literal)) {
                    continue;
                }
                $token = mb_strcut($literal, 0, 80, 'UTF-8');
                if (!isset($this->checked[$token]) && !str_contains($known, $token)) {
                    $needles[$token] = $token;
                }
            }
        }
        return $needles;
    }

    private function load(int $i, array $case, array $needles): ?array
    {
        if (isset($this->pairs[$i])) {
            return $this->pairs[$i];
        }
        if (isset($this->alphabets[$i]) && !self::possible($this->alphabets[$i], $needles)) {
            return null;
        }
        $pair = isset($case['load']) ? $case['load']() : $case;
        if (!is_string($pair['input'] ?? null) || !is_string($pair['output'] ?? null)) {
            throw new DomainException(self::SCAN_ERROR);
        }
        if (!isset($case['load']) || $i > self::CACHE_CASES || isset($this->alphabets[$i])) {
            return $pair;
        }
        $size = strlen($pair['input']) + strlen($pair['output']);
        if ($size <= self::CACHE_BYTES - $this->cachedBytes) {
            $this->cachedBytes += $size;
            $this->pairs[$i] = $pair;
            return $pair;
        }
        // 大文件只记出现过的字节。新串含任一缺失字节，就无需再读这一对文件。
        $this->alphabets[$i] = count_chars(count_chars($pair['input'], 3) . count_chars($pair['output'], 3), 3);
        return self::possible($this->alphabets[$i], $needles) ? $pair : null;
    }

    public function inspect(array $reply, array $context, ?callable $progress = null): void
    {
        if ($this->cases === []) {
            return;
        }
        $needles = $this->features($reply, $context);
        if (!$needles) {
            return;
        }
        $patterns = [];
        foreach (array_chunk($needles, 100) as $chunk) {
            $patterns[] = '~' . implode('|', array_map(static fn(string $s) => preg_quote($s, '~'), $chunk)) . '~';
        }
        $i = 0;
        foreach ($this->cases as $case) {
            if (!empty($case['sample'])) {
                continue;
            }
            if ($progress) {
                $progress('');
            }
            $pair = $this->load(++$i, $case, $needles);
            if ($pair === null) {
                continue;
            }
            foreach ($patterns as $batch => $pattern) {
                if ($batch > 0 && $progress) {
                    $progress('');
                }
                foreach (['input', 'output'] as $key) {
                    $matched = preg_match($pattern, $pair[$key]);
                    if ($matched === false) {
                        throw new DomainException(self::SCAN_ERROR);
                    }
                    if ($matched) {
                        throw new DomainException('建议疑似包含原题隐藏数据片段。', self::MATCHED);
                    }
                }
            }
            unset($pair);
        }
        // 只能复用扫描过全部隐藏点的结论，中途拒收或取消时不能标记为已检查。
        $this->checked += array_slice($needles, 0, self::CACHE_FEATURES - count($this->checked), true);
    }

    private static function possible(string $alphabet, array $needles): bool
    {
        foreach ($needles as $token) {
            if (strspn($token, $alphabet) === strlen($token)) {
                return true;
            }
        }
        return false;
    }
}
