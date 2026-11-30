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

use kuiper\swoole\SwooleHelper;

final class SwooleLock implements LockInterface
{
    /** @var \Swoole\Lock */
    private $lock;

    public function __construct()
    {
        SwooleHelper::requireSwoole();
        $this->lock = new \Swoole\Lock(SWOOLE_MUTEX);
    }

    public function lock(): bool
    {
        return $this->lock->lock();
    }

    public function unlock(): bool
    {
        return $this->lock->unlock();
    }

    public function trylock(): bool
    {
        // Swoole\Lock::trylock() may not be available in all Swoole versions
        if (!method_exists($this->lock, 'trylock')) {
            throw new \RuntimeException('Swoole\Lock::trylock() is not available in this Swoole version');
        }

        return $this->lock->trylock();
    }
}
