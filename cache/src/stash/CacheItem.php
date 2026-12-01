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

class CacheItem implements CacheItemInterface, CacheConstants
{
    private string $key;

    private mixed $value = null;
    private ?\DateTimeInterface $expiration = null;

    private DriverInterface $driver;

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
        if (null !== $this->hit) {
            return $this->value;
        }
        $data = $this->driver->getData($this->key);
        /** @var array{data?: array<string, mixed>, expiration?: int} $data */
        $now = time();
        if (isset($data['expiration']) && $data['expiration'] > $now) {
            $this->value = ($data['data'] ?? [])['return'] ?? null;
            $this->hit = true;
        } else {
            $this->value = null;
            $this->hit = false;
        }

        return $this->value;
    }

    public function isHit(): bool
    {
        $this->get();

        return $this->hit ?? false;
    }

    public function save(): bool
    {
        if (null !== $this->expiration) {
            $expiration = $this->expiration->getTimestamp();
        } else {
            $expiration = time() + self::DEFAULT_TTL;
        }

        return $this->driver->storeData($this->key, [
            'return' => $this->value,
            'createOn' => time(),
        ], $expiration);
    }

    public function set(mixed $value): static
    {
        $this->value = $value;
        $this->hit = true;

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
            throw new \InvalidArgumentException('TTL cannot be negative');
        }

        return $this->expiresAt((new \DateTimeImmutable())->add(new \DateInterval('PT'.$time.'S')));
    }
}
