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

use Swoole\Table;

/**
 * 基于 Swoole Table 的计数器.
 *
 * 计数器本身依赖外部传入的 {@see Table}，因此由 {@see SwooleTableCounterFactory}
 * 负责创建与共享。
 */
class SwooleTableCounter implements Counter
{
    /**
     * 存放计数的列名.
     */
    public const COLUMN = 'value';

    /**
     * 共享的 Swoole Table.
     */
    private readonly Table $table;

    /**
     * @param Table  $table Swoole Table 实例
     * @param string $key   计数器在 Table 中的键
     */
    public function __construct(object $table, private readonly string $key)
    {
        if (!class_exists(Table::class)) {
            throw new \RuntimeException('Swoole extension is required to use '.self::class);
        }
        if (!$table instanceof Table) {
            throw new \InvalidArgumentException('table must be an instance of '.Table::class);
        }
        $this->table = $table;
    }

    public function increment(int $value = 1): int
    {
        return (int) $this->table->incr($this->key, self::COLUMN, $value);
    }

    public function get(): int
    {
        $value = $this->table->get($this->key, self::COLUMN);

        return \is_int($value) ? $value : 0;
    }

    public function set(int $value): void
    {
        $this->table->set($this->key, [self::COLUMN => $value]);
    }

    public function decrement(int $value = 1): int
    {
        return (int) $this->table->decr($this->key, self::COLUMN, $value);
    }

    public function tryConsume(int $n = 1): bool
    {
        // Table::incr 是原子操作：先把配额减掉再看结果，减过头了原路回补。
        // 多个 worker 并发时，只有把值减到 >= 0 的那次算成功，回补次数恰好
        // 等于超减次数，最终值保持正确
        $current = (int) $this->table->incr($this->key, self::COLUMN, -$n);
        if ($current >= 0) {
            return true;
        }
        $this->table->incr($this->key, self::COLUMN, $n);

        return false;
    }
}
