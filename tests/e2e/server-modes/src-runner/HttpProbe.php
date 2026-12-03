<?php

declare(strict_types=1);

namespace KuiperE2e\Runner;

/**
 * 极简 HTTP 探针（无第三方依赖）.
 *
 * @phpstan-type ProbeResponse array{status: int, body: string, headers: array<string, string>}
 */
final class HttpProbe
{
    /**
     * @param array<string, string> $headers
     * @param string                $body    请求体（POST 用）
     *
     * @return ProbeResponse status / body / headers（键为小写头名）
     */
    public static function request(string $method, string $url, array $headers = [], string $body = ''): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => self::headerLines($headers),
            'content' => $body,
            'ignore_errors' => true,
            'timeout' => 10,
            'protocol_version' => 1.1,
        ]]);
        $responseBody = @file_get_contents($url, false, $context);
        if (false === $responseBody) {
            return ['status' => 0, 'body' => '', 'headers' => []];
        }

        /** @var array<string> $rawHeaders */
        $rawHeaders = $http_response_header ?? [];
        $status = 0;
        $flat = [];
        foreach ($rawHeaders as $line) {
            if (preg_match('#^HTTP/[\d.]+ (\d{3})#', $line, $m)) {
                $status = (int) $m[1];

                continue;
            }
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $flat[strtolower(trim($name))] = trim($value);
            }
        }

        return ['status' => $status, 'body' => $responseBody, 'headers' => $flat];
    }

    /**
     * 轮询直到 GET $url 返回非 0 状态（服务就绪）.
     *
     * @return bool true 表示就绪
     */
    public static function waitReady(string $url, int $timeoutSeconds = 20): bool
    {
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            $response = self::request('GET', $url);
            if ($response['status'] > 0) {
                return true;
            }
            usleep(200_000);
        } while (microtime(true) < $deadline);

        return false;
    }

    /**
     * 端口是否已被占用（起服务前的冲突检测）.
     */
    public static function portInUse(int $port): bool
    {
        $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.5);
        if (\is_resource($conn)) {
            fclose($conn);

            return true;
        }

        return false;
    }

    /**
     * @param array<string, string> $headers
     */
    private static function headerLines(array $headers): string
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }

        return implode("\r\n", $lines);
    }
}
