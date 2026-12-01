<?php

declare(strict_types=1);

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace kuiper\web\ratelimit;

use kuiper\web\middleware\RemoteAddress;
use Psr\Http\Message\ServerRequestInterface;

/**
 * 速率限制键解析器.
 */
class RequestKeyResolver implements RequestKeyResolverInterface
{
    public const STRATEGY_IP = 'ip';
    public const STRATEGY_USER = 'user';
    public const STRATEGY_PATH = 'path';

    public function __construct(
        private readonly string $strategy = self::STRATEGY_IP,
        private readonly bool $includeMethod = false,
    ) {
    }

    public function resolve(ServerRequestInterface $request): string
    {
        $keyParts = [];

        switch ($this->strategy) {
            case self::STRATEGY_IP:
                $keyParts[] = $this->getClientIp($request);
                break;

            case self::STRATEGY_USER:
                $userId = $this->getUserId($request);
                $keyParts[] = null !== $userId ? 'user:'.$userId : $this->getClientIp($request);
                break;

            case self::STRATEGY_PATH:
                $keyParts[] = 'path:'.$request->getUri()->getPath();
                break;

            default:
                // 未知策略回退到 IP，避免 keyParts 为空导致所有请求共用一个限流桶
                $keyParts[] = $this->getClientIp($request);
                break;
        }

        if ($this->includeMethod) {
            $keyParts[] = $request->getMethod();
        }

        return implode(':', $keyParts);
    }

    private function getClientIp(ServerRequestInterface $request): string
    {
        // getClientIp：配置可信代理时从右向左解析真实客户端 IP（最左侧的
        // XFF 值可伪造）；且不做私网过滤——k8s 内 Pod IP 等内网客户端本身
        // 是私网地址，过滤后所有 Pod 会聚合成同一个限流桶
        return RemoteAddress::getClientIp($request) ?? '0.0.0.0';
    }

    private function getUserId(ServerRequestInterface $request): ?string
    {
        $user = $request->getAttribute('userIdentity');
        if (is_object($user) && method_exists($user, 'getId')) {
            $id = $user->getId();

            return is_scalar($id) ? (string) $id : null;
        }

        return null;
    }
}
