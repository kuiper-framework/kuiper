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

namespace kuiper\cache\stash;

use Psr\Cache\CacheItemInterface;

class CacheItem implements CacheItemInterface, StashItemInterface
{
    private string $key;

    private mixed $value = null;
    private ?\DateTimeInterface $expiration = null;

    private DriverInterface $driver;

    /**
     * 驱动读取结果缓存标志：get() 首次读取驱动后置 true，set() 写入内存值后同样置 true
     * （此后 get() 返回内存值，不再访问驱动）.
     */
    private bool $valueSet = false;

    /**
     * 驱动命中状态：只由驱动读取路径赋值；null 表示尚未读取驱动.
     */
    private ?bool $hit = null;

    public function __construct(string $key, DriverInterface $driver)
    {
        $this->key = $key;
        $this->driver = $driver;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function get(): mixed
    {
        if ($this->valueSet) {
            return $this->value;
        }
        $data = $this->driver->getData($this->key);
        /** @var array{data?: array<string, mixed>, expiration?: int} $data */
        $now = time();
        $this->hit = isset($data['expiration']) && $data['expiration'] > $now;
        $this->value = $this->hit ? (($data['data'] ?? [])['return'] ?? null) : null;
        $this->valueSet = true;

        return $this->value;
    }

    public function isHit(): bool
    {
        if (null === $this->hit) {
            // 未读取过驱动：只读取判断命中状态，不覆盖内存中的 value
            $data = $this->driver->getData($this->key);
            $this->hit = isset($data['expiration']) && $data['expiration'] > time();
        }

        return $this->hit;
    }

    public function save(): bool
    {
        if (null !== $this->expiration) {
            $expiration = $this->expiration->getTimestamp();
        } else {
            // PSR-6 语义：未设置过期时间的条目永久保存。默认 TTL 由
            // CacheItemPool::setDefaultTtl() 在 getItem() 时注入，此处不再重复兜底
            $expiration = PHP_INT_MAX;
        }

        return $this->driver->storeData($this->key, [
            'return' => $this->value,
            'createOn' => time(),
        ], $expiration);
    }

    public function set(mixed $value): static
    {
        // 只更新内存值，不改写 isHit()（与 Symfony CacheItem::set 一致）：
        // 命中状态只反映驱动中的内容，未 save 的值不应表现为「命中」
        $this->value = $value;
        $this->valueSet = true;

        return $this;
    }

    public function expiresAt(?\DateTimeInterface $expiration): static
    {
        $this->expiration = $expiration;

        return $this;
    }

    public function expiresAfter(\DateInterval|int|null $time): static
    {
        if (null === $time) {
            $this->expiration = null;

            return $this;
        }
        if ($time instanceof \DateInterval) {
            return $this->expiresAt((new \DateTimeImmutable())->add($time));
        }
        if ($time < 0) {
            // PSR-6 要求键/参数非法时抛 Psr\Cache\InvalidArgumentException；
            // 包内 InvalidArgumentException 同时实现 PSR-6 / PSR-16 标记接口
            throw new InvalidArgumentException('TTL cannot be negative');
        }

        return $this->expiresAt((new \DateTimeImmutable())->add(new \DateInterval('PT'.$time.'S')));
    }
}
