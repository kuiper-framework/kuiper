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
 * 基于 Swoole Table 的计数器工厂：同一进程内的多个 worker 共享计数.
 *
 * 需要 Swoole 扩展，未安装时构造会抛出 {@see \RuntimeException}。
 */
class SwooleTableCounterFactory extends AbstractCounterFactory
{
    /**
     * 共享的 Swoole Table.
     */
    private readonly Table $table;

    /**
     * @param int $size Table 的最大行数
     */
    public function __construct(int $size = 1024)
    {
        if (!class_exists(Table::class)) {
            throw new \RuntimeException('Swoole extension is required to use '.self::class);
        }
        $this->table = new Table($size);
        $this->table->column(SwooleTableCounter::COLUMN, Table::TYPE_INT);
        $this->table->create();
    }

    protected function createInternal(string $name): Counter
    {
        return new SwooleTableCounter($this->table, $name);
    }
}
