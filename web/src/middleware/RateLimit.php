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

namespace kuiper\web\middleware;

use kuiper\web\exception\HttpRateLimitExceededException;
use kuiper\web\ratelimit\RateLimiterInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 速率限制中间件.
 */
class RateLimit implements MiddlewareInterface
{
    public const HEADER_LIMIT = 'X-RateLimit-Limit';
    public const HEADER_REMAINING = 'X-RateLimit-Remaining';
    public const HEADER_RESET = 'X-RateLimit-Reset';

    public function __construct(
        private readonly RateLimiterInterface $limiter,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $info = $this->limiter->limit($request);

        if (!$info->isAllowed()) {
            throw new HttpRateLimitExceededException($request, 'Rate limit exceeded', $info->getReset());
        }

        $response = $handler->handle($request);

        return $response
            ->withHeader(self::HEADER_LIMIT, (string) $info->getLimit())
            ->withHeader(self::HEADER_REMAINING, (string) $info->getRemaining())
            ->withHeader(self::HEADER_RESET, (string) $info->getReset());
    }
}
