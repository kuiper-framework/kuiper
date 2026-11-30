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

namespace kuiper\swoole\exception;

/**
 * Exception thrown when attempting to use a closed pool.
 */
class PoolClosedException extends PoolException
{
    public function __construct()
    {
        parent::__construct('Connection pool is closed');
    }
}
