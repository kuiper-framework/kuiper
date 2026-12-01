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

use Swoole\Atomic;

/**
 * 基于 Swoole 原子变量的计数器（多 worker 场景下的线程安全计数）.
 *
 * 需要 Swoole 扩展，未安装时构造会抛出 {@see \RuntimeException}。
 */
class SwooleAtomicCounter implements Counter
{
    /**
     * Swoole 原子变量.
     */
    private readonly Atomic $atomic;

    public function __construct()
    {
        if (!class_exists(Atomic::class)) {
            throw new \RuntimeException('Swoole extension is required to use '.self::class);
        }
        $this->atomic = new Atomic();
    }

    public function get(): int
    {
        return $this->atomic->get();
    }

    public function set(int $value): void
    {
        $this->atomic->set($value);
    }

    public function increment(int $value = 1): int
    {
        return $this->atomic->add($value);
    }

    public function decrement(int $value = 1): int
    {
        return $this->atomic->sub($value);
    }

    public function tryConsume(int $n = 1): bool
    {
        // cmpset（compare-and-set）是原子操作，竞争失败时重试
        do {
            $current = $this->atomic->get();
            if ($current < $n) {
                return false;
            }
        } while (!$this->atomic->cmpset($current, $current - $n));

        return true;
    }
}
