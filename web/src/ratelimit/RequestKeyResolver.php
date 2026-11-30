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
        }

        if ($this->includeMethod) {
            $keyParts[] = $request->getMethod();
        }

        return implode(':', $keyParts);
    }

    private function getClientIp(ServerRequestInterface $request): string
    {
        $serverParams = $request->getServerParams();
        $headers = ['HTTP_X_FORWARDED_FOR', 'HTTP_CLIENT_IP', 'HTTP_X_REAL_IP', 'REMOTE_ADDR'];

        foreach ($headers as $header) {
            if (isset($serverParams[$header])) {
                $ip = trim(explode(',', $serverParams[$header])[0]);
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    return $ip;
                }
            }
        }

        return '0.0.0.0';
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
