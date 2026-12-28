<?php declare(strict_types=1);

namespace App\Service;

use DomainException;

/** 只有后台任务可以接触模型套接字。模型没有访问题库或写入题目的工具。 */
final class XmuAssistModel
{
    private const REQUEST_BYTES = 220 * 1024;

    /** 只裁剪送审副本中的数据预览。对拍正解仅在本机运行，避免模型照抄它生成标程。 */
    public static function preview(array $request): array
    {
        unset($request['trial'], $request['retry'], $request['draft']['checker'], $request['checkerTests']);
        if (isset($request['repair'])) {
            $request['repair'] = XmuReviewEvidence::diagnostic($request['repair'], $request['draft']);
        }
        foreach ($request['draft']['trials'] as $index => $trial) {
            if ($trial['expected'] === 'ac') {
                unset($request['draft']['trials'][$index]['code']);
            }
        }
        $manual = $request['draft']['manual'];
        $samples = $request['samples'];
        $limit = 6000;
        do {
            $preview = static function (array $case) use ($limit): array {
                foreach (['input', 'output'] as $field) {
                    $bytes = $case[$field . 'Bytes'] ?? strlen($case[$field]);
                    if ($bytes > $limit || strlen($case[$field]) > $limit) {
                        $case[$field . 'Bytes'] = $bytes;
                        $case[$field] = mb_strcut($case[$field], 0, $limit, 'UTF-8');
                        $case['truncated'] = true;
                    }
                }
                return $case;
            };
            $request['draft']['manual'] = array_map($preview, $manual);
            $request['samples'] = array_map($preview, $samples);
            if (($request['type'] ?? '') === 'pdf' || trim(implode('', $request['text'] ?? [])) === '') {
                unset($request['text'], $request['lint']);
                return self::readOnly($request);
            }
            if (strlen(XmuAssistJobs::encode($request)) + 1 <= self::REQUEST_BYTES) {
                return $request;
            }
            if ($limit === 0) {
                return self::readOnly($first);
            }
            $first ??= $request;
            $limit = $limit > 64 ? intdiv($limit, 2) : 0;
        } while (true);
    }

    /** 只读检查逐项加入完整字段，模型不能根据截断的源码改稿。 */
    private static function readOnly(array $request): array
    {
        $fields = ['solution', 'text', 'samples', 'manual', 'generator', 'seeds', 'validator', 'trials', 'lint'];
        $result = ['readOnly' => true, 'editable' => [], 'allowExtraTests' => false, 'omitted' => $fields, 'draft' => []]
            + array_intersect_key($request, array_flip(['title', 'type', 'timeMs', 'memoryMiB', 'outputKiB',
                'caseCount', 'secretCount', 'linkedSamples', 'checkerMode', 'checkerSource']));
        foreach ($fields as $field) {
            $next = $result;
            if (isset($request['draft'][$field])) {
                $next['draft'][$field] = $request['draft'][$field];
            } elseif (isset($request[$field])) {
                $next[$field] = $request[$field];
            } else {
                continue;
            }
            $next['omitted'] = array_values(array_diff($result['omitted'], [$field]));
            if (strlen(XmuAssistJobs::encode($next)) + 1 <= self::REQUEST_BYTES) {
                $result = $next;
            }
        }
        return $result;
    }

    public function review(array $context, callable $progress): array
    {
        $data = XmuAssistJobs::encode($context) . "\n";
        // 上下文同时容纳题面、源码、测试预览及模型的完整替换字段。绝不截断要修改的源码。
        if (strlen($data) > self::REQUEST_BYTES) {
            throw new DomainException('题面和程序过长，未发送到模型。请精简当前草稿后重试。');
        }
        $socket = @stream_socket_client('unix://' . (getenv('XMU_ASSIST_SOCKET') ?: '/run/xmu-judge-assist-model.sock'),
            $errno, $error, 4);
        if (!$socket) {
            throw new DomainException('无法连接 AI 服务，已保留本次输入。');
        }
        try {
            stream_set_timeout($socket, 5);
            for ($at = 0; $at < strlen($data); $at += $written) {
                $written = @fwrite($socket, substr($data, $at, 65536));
                if (!$written) {
                    throw new DomainException('无法提交检查请求，请稍后重试。');
                }
            }
            $end = microtime(true) + 250;
            $line = '';
            while (!feof($socket) && strlen($line) <= 640 * 1024) {
                if (microtime(true) >= $end) {
                    throw new DomainException('模型响应超时。请稍后重试。');
                }
                $progress('');
                $read = [$socket];
                $write = $except = [];
                $ok = @stream_select($read, $write, $except, 1);
                if ($ok === false) {
                    break;
                }
                if ($ok === 0) {
                    continue;
                }
                $chunk = @fread($socket, 65536);
                if ($chunk === false) {
                    break;
                }
                $line .= $chunk;
                if (str_ends_with($line, "\n")) {
                    $proposal = json_decode($line, true, 12);
                    if (is_array($proposal) && isset($proposal['error'])) {
                        throw new DomainException(match ($proposal['error']) {
                            'timeout' => '模型响应超时，请精简当前草稿后重试。',
                            'tools' => '本次响应包含工具调用，已丢弃。',
                            'codex' => 'Codex 调用失败，请检查登录状态和可用额度。',
                            default => '模型未返回有效格式的建议，请稍后重试。',
                        });
                    }
                    if (is_array($proposal)) {
                        return $proposal;
                    }
                    break;
                }
            }
            throw new DomainException('Codex 未返回有效建议，请检查模型服务、账号登录和额度。');
        } finally {
            fclose($socket);
        }
    }
}
