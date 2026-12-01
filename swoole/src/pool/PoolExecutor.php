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

/**
 * 连接池执行器：借出连接 → 执行回调 → 归还或丢弃.
 *
 * 取代泛化的 PoolHelper 命名，明确表达"借出—使用—归还"的作用域语义。
 */
class PoolExecutor
{
    /**
     * 在连接池借出的连接上执行回调.
     *
     * 成功时释放连接；回调抛异常时丢弃连接后重新抛出，
     * 避免长驻 worker 复用已损坏的连接。
     */
    public static function withConnection(PoolInterface $pool, callable $call): mixed
    {
        $conn = $pool->take();
        try {
            $result = $call($conn);
        } catch (\Throwable $e) {
            $pool->discard($conn);

            throw $e;
        }
        $pool->release($conn);

        return $result;
    }
}
