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

/**
 * 进程内熔断状态存储.
 *
 * 状态只在本进程内共享：Swoole 多 worker 场景请用
 * {@see SwooleTableStateStore}，跨机器请用 {@see RedisStateStore}。
 */
final class InMemoryStateStore implements StateStore
{
    /**
     * @var array<string, State>
     */
    private array $states = [];

    /**
     * 名称 → 进入 OPEN 状态的时间戳（毫秒）.
     *
     * @var array<string, int>
     */
    private array $openAt = [];

    /**
     * 名称 → 当前累计的尝试次数.
     *
     * @var array<string, int>
     */
    private array $attempts = [];

    private readonly Clock $clock;

    /**
     * @param Clock|null $clock 时间源，OPEN 时间戳由它记录；
     *                          测试时可注入 MockClock 与熔断器共用同一时间线
     */
    public function __construct(?Clock $clock = null)
    {
        $this->clock = $clock ?? new SimpleClock();
    }

    /**
     * {@inheritDoc}
     */
    public function getState(string $name): State
    {
        return $this->states[$name] ?? State::CLOSED;
    }

    /**
     * {@inheritDoc}
     */
    public function setState(string $name, State $state): void
    {
        $this->states[$name] = $state;
        if (State::OPEN === $state) {
            $this->openAt[$name] = $this->clock->getTimeInMillis();
        } else {
            unset($this->openAt[$name]);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function getOpenAt(string $name): int
    {
        return $this->openAt[$name] ?? 0;
    }

    /**
     * {@inheritDoc}
     */
    public function getAttempts(string $name): int
    {
        return $this->attempts[$name] ?? 0;
    }

    /**
     * {@inheritDoc}
     */
    public function setAttempts(string $name, int $attempts): void
    {
        $this->attempts[$name] = $attempts;
    }

    /**
     * {@inheritDoc}
     */
    public function clear(string $name): void
    {
        unset($this->states[$name], $this->openAt[$name], $this->attempts[$name]);
    }
}
