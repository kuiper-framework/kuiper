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

namespace kuiper\rpc\middleware;

use Psr\Container\ContainerInterface;

abstract class AbstractMiddlewareFactory implements MiddlewareFactoryInterface
{
    public function __construct(
        private readonly int $priority = 1024,
    ) {
    }

    public function getPriority(): int
    {
        return $this->priority;
    }

    abstract public function create(ContainerInterface $container): MiddlewareInterface;
}
