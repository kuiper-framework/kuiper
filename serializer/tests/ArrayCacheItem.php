<?php

declare(strict_types=1);

namespace kuiper\serializer;

use Psr\Cache\CacheItemInterface;
use DateInterval;
use DateTimeInterface;

/**
 * Simple CacheItem implementation for testing.
 */
class ArrayCacheItem implements CacheItemInterface
{
    private string $key;
    private mixed $value;
    private bool $isHit;
    private ?int $expiresAfter = null;

    public function __construct(string $key, mixed $value, bool $isHit)
    {
        $this->key = $key;
        $this->value = $value;
        $this->isHit = $isHit;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function get(): mixed
    {
        return $this->value;
    }

    public function isHit(): bool
    {
        return $this->isHit;
    }

    public function set(mixed $value): static
    {
        $this->value = $value;
        $this->isHit = true;
        return $this;
    }

    public function expiresAt(?DateTimeInterface $timestamp): static
    {
        return $this;
    }

    public function expiresAfter(DateInterval|null|int $time): static
    {
        $this->expiresAfter = is_int($time) ? $time : null;
        return $this;
    }

    public function expiresAfterDate(?DateTimeInterface $expiration): static
    {
        return $this;
    }

    public function getExpiresAfter(): ?int
    {
        return $this->expiresAfter;
    }
}
