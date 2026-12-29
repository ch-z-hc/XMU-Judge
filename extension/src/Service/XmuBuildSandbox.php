<?php declare(strict_types=1);

namespace App\Service;

use DomainException;

/** 每次编译使用独立连接。只有后台验题进程可以连接本机隔离服务。 */
final class XmuBuildSandbox
{
    private const INPUT_LIMIT = 32 * 1024 * 1024;
    private const INLINE_LIMIT = 8 * 1024 * 1024;

    /** @return resource */
    private function start(string $lang, string $code, string $label, ?array $target = null)
    {
        $socket = @stream_socket_client('unix://' . (getenv('XMU_BUILD_SOCKET') ?: '/run/xmu-judge-build-run.sock'),
            $errno, $message, 3);
        if (!$socket) {
            throw new DomainException('验题服务暂不可用，请稍后重试。');
        }
        stream_set_timeout($socket, 50);
        try {
            $result = $this->exchange($socket, compact('lang', 'code'));
            if ($result['status'] !== 'ok') {
                $why = $result['status'] === 'tle' ? '编译超时' : '编译失败';
                $detail = $lang === 'checker' ? '' : $result['detail'];
                $error = trim($label . (preg_match('/\d$/D', $label) ? ' ' : '') . $why . "\n" . mb_strcut($detail, 0, 1500, 'UTF-8'));
                if ($target !== null && in_array($result['status'], ['re', 'tle'], true)) {
                    $diagnostics = ['kind' => 'CE', 'stderr' => mb_strcut($detail, 0, 8192, 'UTF-8')]
                        + array_intersect_key($result, array_flip(['compiler', 'compilerVersion', 'ms', 'kb', 'timeout', 'wallMs', 'exitCode']));
                    throw new XmuTrialException($error, $target, $diagnostics);
                }
                throw new DomainException($error);
            }
        } catch (\Throwable $e) {
            fclose($socket);
            throw $e;
        }
        return $socket;
    }

    public function compile(array $spec, string $label, ?array $target = null, int $outputLimit = self::INLINE_LIMIT): \Closure
    {
        if ($outputLimit < 1 || $outputLimit > XmuProblemTrial::OUTPUT_LIMIT) {
            throw new DomainException('验题输出限制无效。');
        }
        $socket = $this->start($spec['lang'], $spec['code'], $label, $target);
        return function (string $input, array $args, float $seconds, int $memory) use ($socket, $outputLimit): array {
            if (strlen($input) > self::INPUT_LIMIT) {
                throw new DomainException('单个验题输入不能超过 32 MiB。');
            }
            stream_set_timeout($socket, (int)ceil($seconds * 2) + 8);
            $request = compact('args', 'seconds', 'memory', 'outputLimit');
            if (strlen($input) > self::INLINE_LIMIT) {
                return $this->exchange($socket, $request, [$input]);
            }
            return $this->exchange($socket, $request + ['input' => base64_encode($input)]);
        };
    }

    /** @param list<string> $args 题目配置的 DOMjudge 比较器参数 */
    public function checker(string $code, array $args): \Closure
    {
        if ($code === '' || strlen($code) > 128 * 1024 || str_contains($code, "\0") || !mb_check_encoding($code, 'UTF-8')) {
            throw new DomainException('比较器需要不超过 128 KiB 的 UTF-8 源码。');
        }
        if (!array_is_list($args) || count($args) > 100) {
            throw new DomainException('比较器参数列表无效。');
        }
        foreach ($args as $arg) {
            if (!is_string($arg) || str_contains($arg, "\0") || !mb_check_encoding($arg, 'UTF-8') || mb_strlen($arg, 'UTF-8') > 1024) {
                throw new DomainException('比较器参数无效。');
            }
        }
        $socket = $this->start('checker', $code, '比较器');
        stream_set_timeout($socket, 68);
        return function (string $input, string $expected, string $actual, ?string &$reason = null) use ($socket, $args): bool {
            if (strlen($input) > self::INPUT_LIMIT || max(strlen($expected), strlen($actual)) > XmuProblemTrial::OUTPUT_LIMIT) {
                throw new DomainException('比较器的单个输入不能超过 32 MiB，答案和程序输出各不能超过 64 MiB。');
            }
            $result = $this->exchange($socket, ['args' => $args], [$input, $expected, $actual]);
            if ($result['status'] !== 'ok') {
                throw new DomainException(match ($result['status']) {
                    'tle' => '比较器运行超时。',
                    'ole' => '比较器输出超限。',
                    default => '比较器运行失败。',
                });
            }
            $reason = match ($result['checkerReason'] ?? null) {
                'missing_output', 'extra_output', 'invalid_format', 'out_of_range', 'precision', 'wrong_value',
                'not_connected' => $result['checkerReason'],
                default => null,
            };
            return match ($result['exitCode'] ?? null) {
                42 => true,
                43 => false,
                default => throw new DomainException('比较器异常退出，未返回有效判定。'),
            };
        };
    }

    private function exchange($socket, array $request, array $files = []): array
    {
        if ($files) {
            $request['sizes'] = array_map('strlen', $files);
        }
        $header = json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        foreach ([$header, ...$files] as $data) {
            for ($offset = 0; $offset < strlen($data); $offset += $written) {
                $written = @fwrite($socket, substr($data, $offset, 65536));
                if (!$written) {
                    throw new DomainException('验题服务连接中断，请重试。');
                }
            }
        }
        $line = @fgets($socket, 12 * 1024 * 1024);
        $result = $line && str_ends_with($line, "\n") ? json_decode($line, true) : null;
        if (!in_array($result['status'] ?? '', ['ok', 're', 'tle', 'ole'], true)) {
            throw new DomainException('验题服务未返回有效结果，请重试。');
        }
        if (isset($result['outputSize'])) {
            $size = $result['outputSize'];
            if (!is_int($size) || $size < 0 || $size > ($request['outputLimit'] ?? -1)
                || $result['status'] !== 'ok' || isset($result['output'])) {
                throw new DomainException('验题服务返回的输出长度无效。');
            }
            $result['output'] = $size ? @stream_get_contents($socket, $size) : '';
            if ($result['output'] === false || strlen($result['output']) !== $size) {
                throw new DomainException('验题服务返回的输出不完整。');
            }
        } elseif ($result['status'] === 'ok' && isset($request['seconds']) && !is_string($result['output'] ?? null)) {
            throw new DomainException('验题服务未返回有效结果，请重试。');
        } elseif (($result['output'] = base64_decode($result['output'] ?? '', true)) === false) {
            throw new DomainException('验题服务返回的输出不完整。');
        }
        return $result + ['ms' => 0, 'kb' => 0, 'detail' => ''];
    }
}
