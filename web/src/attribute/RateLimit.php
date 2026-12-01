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

namespace kuiper\web\attribute;

use kuiper\web\middleware\AbstractMiddlewareFactory;
use kuiper\web\middleware\RateLimit as RateLimitMiddleware;
use kuiper\web\ratelimit\RateLimiterInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Server\MiddlewareInterface;

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
class RateLimit extends AbstractMiddlewareFactory
{
    public function __construct(
        int $priority = 512,
    ) {
        parent::__construct($priority);
    }

    public function create(ContainerInterface $container): MiddlewareInterface
    {
        $limiter = $container->get(RateLimiterInterface::class);
        // PSR-11 的 get() 返回 mixed，instanceof 是静态类型收窄（非运行时防御）
        if (!$limiter instanceof RateLimiterInterface) {
            throw new \RuntimeException('RateLimiterInterface is not available');
        }

        return new RateLimitMiddleware($limiter);
    }
}
