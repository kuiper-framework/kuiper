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

namespace kuiper\swoole\pool;

class PoolHelper
{
    public static function call(PoolInterface $pool, callable $call): mixed
    {
        $conn = $pool->take();
        try {
            $result = $call($conn);
        } catch (\Throwable $e) {
            // 连接可能已损坏，丢弃后重新创建，避免长驻 worker 复用坏连接
            $pool->discard($conn);

            throw $e;
        }
        $pool->release($conn);

        return $result;
    }
}
