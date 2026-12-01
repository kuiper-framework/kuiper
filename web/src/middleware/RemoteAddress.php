<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\web\middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class RemoteAddress implements MiddlewareInterface
{
    private const REMOTE_ADDR = '__ip__';

    /**
     * 可信代理列表.
     *
     * 只有当 REMOTE_ADDR 在此列表中时,才信任 X-Forwarded-For header
     * 空数组表示不信任任何代理,只使用 REMOTE_ADDR
     *
     * 元素可以是单个 IP（精确匹配）或 CIDR 网段（如 10.0.0.0/8）
     *
     * @var array<mixed>
     */
    private static array $trustedProxies = [];

    /**
     * 设置可信代理列表.
     *
     * @param array<mixed> $proxies 可信代理 IP 地址或 CIDR 网段列表
     */
    public static function setTrustedProxies(array $proxies): void
    {
        self::$trustedProxies = $proxies;
    }

    /**
     * {@inheritdoc}
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request->withAttribute(self::REMOTE_ADDR, self::getAll($request)));
    }

    public static function get(ServerRequestInterface $request): ?string
    {
        $ips = self::getAll($request);
        $ip = $ips[0] ?? null;

        return is_string($ip) ? $ip : null;
    }

    /**
     * 解析真实客户端 IP.
     *
     * 与 {@see getAll()} 的区别：不排除私有/保留地址——k8s 内 Pod IP 等内网
     * 客户端本身就是私网地址，过滤后所有 Pod 会聚合成同一个限流桶。
     *
     * 解析规则：只有当 REMOTE_ADDR 本身是可信代理时才采信 X-Forwarded-For；
     * 采信时从右向左遍历（nginx 的 proxy_add_x_forwarded_for 是追加语义，
     * 客户端可伪造最左侧的值），跳过可信代理链，取首个非可信地址作为客户端 IP。
     */
    public static function getClientIp(ServerRequestInterface $request): ?string
    {
        $server = $request->getServerParams();
        $remoteAddr = $server['REMOTE_ADDR'] ?? null;
        $remoteAddr = is_string($remoteAddr) ? $remoteAddr : null;

        if (null !== $remoteAddr && self::isTrustedProxy($remoteAddr)) {
            $header = $request->getHeaderLine('X-Forwarded-For');
            if ('' !== $header) {
                $ips = array_reverse(array_map('trim', explode(',', $header)));
                foreach ($ips as $ip) {
                    if ('' === $ip || !filter_var($ip, FILTER_VALIDATE_IP)) {
                        continue;
                    }
                    if (self::isTrustedProxy($ip)) {
                        // 可信代理链上的地址：继续往左找真正的客户端
                        continue;
                    }

                    return $ip;
                }
            }
        }

        // 未配置可信代理、请求不来自可信代理或链路里没有可信信息：
        // 只能使用 REMOTE_ADDR
        if (null !== $remoteAddr && filter_var($remoteAddr, FILTER_VALIDATE_IP)) {
            return $remoteAddr;
        }

        return null;
    }

    /**
     * @return array<mixed>
     */
    public static function getAll(ServerRequestInterface $request): array
    {
        $ipList = $request->getAttribute(self::REMOTE_ADDR);
        if (is_array($ipList)) {
            return $ipList;
        }

        $server = $request->getServerParams();
        $ipList = [];

        // 只在配置了可信代理且当前请求来自可信代理时,才信任 X-Forwarded-For
        $remoteAddr = $server['REMOTE_ADDR'] ?? null;
        if (is_string($remoteAddr) && self::isTrustedProxy($remoteAddr)) {
            $header = $request->getHeaderLine('X-Forwarded-For');
            if (!empty($header)) {
                $forwarded = array_map('trim', explode(',', $header));
                // 真实客户端 IP 放在首位（调用方取 [0] 作为客户端 IP）
                $clientIp = self::resolveClientIpFromForwarded($forwarded);
                $candidates = null !== $clientIp ? array_merge([$clientIp], $forwarded) : $forwarded;
                foreach ($candidates as $ip) {
                    // 验证 IP 地址并排除私有地址和保留地址
                    if ((!in_array($ip, $ipList, true))
                        && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                        $ipList[] = $ip;
                    }
                }
            }
        }

        // 始终包含 REMOTE_ADDR
        if (!empty($server['REMOTE_ADDR']) && filter_var($server['REMOTE_ADDR'], FILTER_VALIDATE_IP)) {
            $ipList[] = $server['REMOTE_ADDR'];
        }

        return $ipList;
    }

    /**
     * 从 X-Forwarded-For 列表（原始顺序）解析真实客户端 IP.
     *
     * 从右向左遍历，跳过可信代理链，取首个非可信地址。
     *
     * @param array<int, string> $forwarded
     */
    private static function resolveClientIpFromForwarded(array $forwarded): ?string
    {
        foreach (array_reverse($forwarded) as $ip) {
            if ('' === $ip || !filter_var($ip, FILTER_VALIDATE_IP)) {
                continue;
            }
            if (self::isTrustedProxy($ip)) {
                continue;
            }

            return $ip;
        }

        return null;
    }

    /**
     * 判断 IP 是否属于可信代理（支持精确匹配与 CIDR 网段）.
     */
    private static function isTrustedProxy(string $ip): bool
    {
        foreach (self::$trustedProxies as $proxy) {
            if (!is_string($proxy) || '' === $proxy) {
                continue;
            }
            if ($proxy === $ip) {
                return true;
            }
            if (str_contains($proxy, '/') && self::ipInCidr($ip, $proxy)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 判断 IP 是否落在 CIDR 网段内.
     */
    private static function ipInCidr(string $ip, string $cidr): bool
    {
        $parts = explode('/', $cidr, 2);
        if (2 !== count($parts) || !ctype_digit($parts[1])) {
            return false;
        }
        $ipBinary = @inet_pton($ip);
        $subnetBinary = @inet_pton($parts[0]);
        if (false === $ipBinary || false === $subnetBinary) {
            return false;
        }
        // IPv4 与 IPv6 不能互相匹配
        if (strlen($ipBinary) !== strlen($subnetBinary)) {
            return false;
        }
        $bits = (int) $parts[1];
        $maxBits = strlen($ipBinary) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        $fullBytes = intdiv($bits, 8);
        $remainingBits = $bits % 8;
        if ($fullBytes > 0 && substr($ipBinary, 0, $fullBytes) !== substr($subnetBinary, 0, $fullBytes)) {
            return false;
        }
        if ($remainingBits > 0) {
            $mask = ~((1 << (8 - $remainingBits)) - 1) & 0xFF;
            if ((ord($ipBinary[$fullBytes]) & $mask) !== (ord($subnetBinary[$fullBytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }
}
