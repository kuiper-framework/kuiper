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

namespace kuiper\swoole\concurrency;

final class FallbackLock implements LockInterface
{
    private bool $locked = false;

    public function lock(): bool
    {
        // 在非 Swoole 环境下，PHP 是单线程的，不需要真正的锁
        // 只需要跟踪状态即可
        $this->locked = true;

        return true;
    }

    public function unlock(): bool
    {
        $this->locked = false;

        return true;
    }

    /**
     * @deprecated 参见 LockInterface::trylock()
     */
    public function trylock(): bool
    {
        // @phpstan-ignore booleanAnd.rightAlwaysTrue
        return !$this->locked && ($this->locked = true);
    }
}
