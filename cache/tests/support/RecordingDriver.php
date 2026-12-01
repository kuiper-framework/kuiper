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

use kuiper\cache\stash\DriverInterface;

/**
 * 记录写入内容的缓存驱动替身.
 *
 * 用于断言 CacheItemPool 传给驱动的过期时间戳（TTL 语义），而不依赖真实缓存后端。
 */
final class RecordingDriver implements DriverInterface
{
    /**
     * key => ['data' => mixed, 'expiration' => int].
     *
     * @var array<string, array{data: mixed, expiration: int}>
     */
    public array $stored = [];

    /**
     * @var array<int, string>
     */
    public array $cleared = [];

    /**
     * @var array<int, string>
     */
    public array $deleted = [];

    public bool $purged = false;

    public function getData(string $key): array
    {
        $entry = $this->stored[$key] ?? null;
        if (null === $entry || $entry['expiration'] <= time()) {
            return [];
        }

        return $entry;
    }

    public function storeData(string $key, mixed $data, int $expiration): bool
    {
        $this->stored[$key] = ['data' => $data, 'expiration' => $expiration];

        return true;
    }

    public function delete(string $key): bool
    {
        $this->deleted[] = $key;
        unset($this->stored[$key]);

        return true;
    }

    public function clear(?string $key = null): bool
    {
        $this->cleared[] = $key ?? '';

        return true;
    }

    public function purge(): bool
    {
        $this->purged = true;

        return true;
    }

    /**
     * 取某个键写入时使用的过期时间戳.
     */
    public function expirationOf(string $key): ?int
    {
        return $this->stored[$key]['expiration'] ?? null;
    }
}
