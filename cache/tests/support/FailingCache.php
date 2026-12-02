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

namespace kuiper\cache\support;

use Psr\SimpleCache\CacheInterface;

/**
 * 全部写操作都失败的 PSR-16 替身.
 *
 * 用于断言 ChainedCache 的失败传播：任一层写失败，整体必须返回 false。
 */
final class FailingCache implements CacheInterface
{
    public int $setCalls = 0;

    public int $deleteCalls = 0;

    public int $clearCalls = 0;

    public function get(string $key, mixed $default = null): mixed
    {
        return $default;
    }

    public function set(string $key, mixed $value, int|\DateInterval|null $ttl = null): bool
    {
        ++$this->setCalls;

        return false;
    }

    public function delete(string $key): bool
    {
        ++$this->deleteCalls;

        return false;
    }

    public function clear(): bool
    {
        ++$this->clearCalls;

        return false;
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        return [];
    }

    public function setMultiple(iterable $values, int|\DateInterval|null $ttl = null): bool
    {
        ++$this->setCalls;

        return false;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        ++$this->deleteCalls;

        return false;
    }

    public function has(string $key): bool
    {
        return false;
    }
}
