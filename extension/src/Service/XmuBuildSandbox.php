<?php declare(strict_types=1);

namespace App\Service;

use DomainException;

/** 每次编译使用独立连接。只有后台试判进程可以连接本机隔离服务。 */
final class XmuBuildSandbox
{
    public function compile(array $spec, string $label): \Closure
    {
        $socket = @stream_socket_client('unix://' . (getenv('XMU_BUILD_SOCKET') ?: '/run/xmu-judge-build-run.sock'),
            $errno, $message, 3);
        if (!$socket) {
            throw new DomainException('试判服务暂不可用，请稍后重试。');
        }
        stream_set_timeout($socket, 50);
        $result = $this->exchange($socket, ['lang' => $spec['lang'], 'code' => $spec['code']]);
        if ($result['status'] !== 'ok') {
            $why = $result['status'] === 'tle' ? '编译超时' : '编译失败';
            throw new DomainException(trim($label . (preg_match('/\d$/D', $label) ? ' ' : '') . $why . "\n" . $result['detail']));
        }
        return function (string $input, array $args, float $seconds, int $memory) use ($socket): array {
            stream_set_timeout($socket, (int)ceil($seconds * 2) + 8);
            return $this->exchange($socket, compact('args', 'seconds', 'memory') + ['input' => base64_encode($input)]);
        };
    }

    private function exchange($socket, array $request): array
    {
        $data = json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        for ($offset = 0; $offset < strlen($data); $offset += $written) {
            $written = @fwrite($socket, substr($data, $offset, 65536));
            if (!$written) {
                throw new DomainException('试判服务连接中断，请重试。');
            }
        }
        $line = @fgets($socket, 12 * 1024 * 1024);
        $result = $line && str_ends_with($line, "\n") ? json_decode($line, true) : null;
        if (!in_array($result['status'] ?? '', ['ok', 're', 'tle', 'ole'], true)) {
            throw new DomainException('试判服务未返回有效结果，请重试。');
        }
        $result['output'] = base64_decode($result['output'] ?? '', true);
        if ($result['output'] === false) {
            throw new DomainException('试判服务返回的输出不完整。');
        }
        return $result + ['ms' => 0, 'kb' => 0, 'detail' => ''];
    }
}
