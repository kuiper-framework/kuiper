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

namespace kuiper\resilience\core;

/**
 * 内存计数器工厂.
 */
class SimpleCounterFactory extends AbstractCounterFactory
{
    protected function createInternal(string $name): Counter
    {
        return new SimpleCounter();
    }
}
