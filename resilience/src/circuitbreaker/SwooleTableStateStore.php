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

namespace kuiper\resilience\circuitbreaker;

use kuiper\resilience\core\Clock;
use kuiper\resilience\core\SimpleClock;
use Swoole\Table;

/**
 * 基于 Swoole Table 的状态存储，适合 Swoole 常驻进程内的共享内存.
 */
class SwooleTableStateStore implements StateStore
{
    private const STATE = 'state';
    private const OPEN_AT = 'open';
    private const ATTEMPTS = 'attempts';

    private readonly Table $table;

    private readonly Clock $clock;

    /**
     * SwooleTableStateStore constructor.
     *
     * @param int        $size  表格初始容量
     * @param Clock|null $clock 时间源，OPEN 时间戳由它记录
     */
    public function __construct(int $size = 1024, ?Clock $clock = null)
    {
        if (!class_exists(Table::class)) {
            throw new \RuntimeException('SwooleTableStateStore requires the ext-swoole extension, please install swoole first.');
        }
        $this->table = new Table($size);
        $this->table->column(self::STATE, Table::TYPE_INT);
        $this->table->column(self::OPEN_AT, Table::TYPE_INT);
        $this->table->column(self::ATTEMPTS, Table::TYPE_INT);
        $this->table->create();
        $this->clock = $clock ?? new SimpleClock();
    }

    /**
     * {@inheritDoc}
     */
    public function getState(string $name): State
    {
        $value = $this->toInt($this->table->get($name, self::STATE));

        return State::tryFrom($value) ?? State::CLOSED;
    }

    /**
     * {@inheritDoc}
     */
    public function setState(string $name, State $state): void
    {
        $value = [
            self::STATE => $state->value,
        ];
        if (State::OPEN === $state) {
            $value[self::OPEN_AT] = $this->clock->getTimeInMillis();
        }
        $this->table->set($name, $value);
    }

    /**
     * {@inheritDoc}
     */
    public function getOpenAt(string $name): int
    {
        $value = $this->table->get($name);
        if (!is_array($value) || !isset($value[self::STATE], $value[self::OPEN_AT])) {
            return 0;
        }
        $state = $value[self::STATE];
        if (!is_numeric($state) || State::OPEN->value !== (int) $state) {
            return 0;
        }

        return is_numeric($value[self::OPEN_AT]) ? (int) $value[self::OPEN_AT] : 0;
    }

    /**
     * {@inheritDoc}
     */
    public function getAttempts(string $name): int
    {
        return $this->toInt($this->table->get($name, self::ATTEMPTS));
    }

    /**
     * {@inheritDoc}
     */
    public function setAttempts(string $name, int $attempts): void
    {
        $this->table->set($name, [self::ATTEMPTS => $attempts]);
    }

    /**
     * 将存储的原始值转换为整数，无法转换时返回 0.
     *
     * @param mixed $value 存储的原始值
     */
    private function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * {@inheritDoc}
     */
    public function clear(string $name): void
    {
        $this->table->del($name);
    }
}
