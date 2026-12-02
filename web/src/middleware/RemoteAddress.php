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
     * 默认可信代理跳数.
     *
     * 跳数含 REMOTE_ADDR 本身：1 表示只信任直连代理这一层，客户端 IP
     * 取 X-Forwarded-For 最右一条（直连代理追加的对端地址）。
     */
    public const DEFAULT_TRUSTED_PROXY_HOPS = 1;

    /**
     * 大段私网网段：可信代理配置成这个量级时，真实客户端地址也会命中
     * 可信列表，采信 XFF 极易被伪造.
     *
     * @var array<int, string>
     */
    private const BROAD_PRIVATE_NETWORKS = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'];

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
     * 可信代理跳数（含 REMOTE_ADDR 本身）.
     */
    private static int $trustedProxyHops = self::DEFAULT_TRUSTED_PROXY_HOPS;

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
     * 设置可信代理跳数.
     *
     * 跳数含 REMOTE_ADDR 本身：1 表示只信任直连代理，客户端 IP 取
     * X-Forwarded-For 最右一条（该条即直连代理追加的对端地址）；2 表示
     * 链路上还有一层可信代理，允许再剥离一条可信代理条目，以此类推.
     *
     * @throws \InvalidArgumentException 跳数小于 1 时
     */
    public static function setTrustedProxyHops(int $hops): void
    {
        if ($hops < 1) {
            throw new \InvalidArgumentException(sprintf('Trusted proxy hops must be at least 1, got %d', $hops));
        }

        self::$trustedProxyHops = $hops;
    }

    public static function getTrustedProxyHops(): int
    {
        return self::$trustedProxyHops;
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
     * 采信时按可信代理跳数从右向左剥离代理链（见
     * {@see resolveClientIpFromForwarded()}），取剥离后的首个地址作为客户端 IP。
     */
    public static function getClientIp(ServerRequestInterface $request): ?string
    {
        $server = $request->getServerParams();
        $remoteAddr = $server['REMOTE_ADDR'] ?? null;
        $remoteAddr = is_string($remoteAddr) ? $remoteAddr : null;

        if (null !== $remoteAddr && self::isTrustedProxy($remoteAddr)) {
            $header = $request->getHeaderLine('X-Forwarded-For');
            if ('' !== $header) {
                $clientIp = self::resolveClientIpFromForwarded(array_map('trim', explode(',', $header)));
                if (null !== $clientIp) {
                    return $clientIp;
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
     * 从右向左遍历，只剥离至多「可信代理跳数 - 1」条可信代理条目
     * （跳数含 REMOTE_ADDR 本身，故 XFF 里可剥离的条目少一层）：
     * 跳数用尽或遇到非可信地址即停在该地址。
     *
     * 限制跳数的原因：XFF 左侧的条目由更早的链路提供，客户端可以伪造。
     * 旧实现「跳过所有命中可信列表的地址」没有跳数上限——可信网段较宽时
     * （k8s 常见配置 10.0.0.0/8 同时覆盖 ingress 与 Pod 网段）真实 Pod IP
     * 会被当成代理跳过，转而采信攻击者注入的伪造值，限流键可被完全伪造。
     *
     * @param array<int, string> $forwarded
     */
    private static function resolveClientIpFromForwarded(array $forwarded): ?string
    {
        $hopsLeft = max(0, self::$trustedProxyHops - 1);
        foreach (array_reverse($forwarded) as $ip) {
            if ('' === $ip || !filter_var($ip, FILTER_VALIDATE_IP)) {
                continue;
            }
            if ($hopsLeft > 0 && self::isTrustedProxy($ip)) {
                // 可信代理链上的地址：继续往左找真正的客户端
                --$hopsLeft;

                continue;
            }

            return $ip;
        }

        return null;
    }

    /**
     * 找出覆盖范围过大的可信代理网段.
     *
     * /8、/16 级别的私网网段通常同时覆盖 ingress 与 Pod 网段，真实客户端
     * 地址也会命中可信列表；配合代理链剥离就会被当成代理跳过，采信 XFF
     * 时限流键可被伪造。装配期据此给出启动告警。
     *
     * @return array<int, string>
     */
    public static function getBroadTrustedProxies(): array
    {
        $broad = [];
        foreach (self::$trustedProxies as $proxy) {
            if (!is_string($proxy) || !str_contains($proxy, '/')) {
                continue;
            }
            $parts = explode('/', $proxy, 2);
            $network = (string) $parts[0];
            $prefix = (string) ($parts[1] ?? '');
            if (!ctype_digit($prefix) || (int) $prefix > 16) {
                continue;
            }
            foreach (self::BROAD_PRIVATE_NETWORKS as $privateNetwork) {
                if (self::ipInCidr((string) explode('/', $privateNetwork, 2)[0], $proxy)
                    || self::ipInCidr($network, $privateNetwork)) {
                    $broad[] = $proxy;

                    continue 2;
                }
            }
        }

        return $broad;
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
