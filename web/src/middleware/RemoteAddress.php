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
     * @var array<mixed>
     */
    private static array $trustedProxies = [];

    /**
     * 设置可信代理列表.
     *
     * @param array<mixed> $proxies 可信代理 IP 地址列表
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
        if (!empty(self::$trustedProxies)) {
            $remoteAddr = $server['REMOTE_ADDR'] ?? null;
            if (null !== $remoteAddr && in_array($remoteAddr, self::$trustedProxies, true)) {
                $header = $request->getHeaderLine('X-Forwarded-For');
                if (!empty($header)) {
                    foreach (array_map('trim', explode(',', $header)) as $ip) {
                        // 验证 IP 地址并排除私有地址和保留地址
                        if ((!in_array($ip, $ipList, true))
                            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                            $ipList[] = $ip;
                        }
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
}
