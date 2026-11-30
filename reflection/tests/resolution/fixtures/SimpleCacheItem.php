<?php

declare(strict_types=1);

namespace kuiper\reflection\resolution\fixtures;

use Psr\Cache\CacheItemInterface;

class SimpleCacheItem implements CacheItemInterface
{
    private string $key;
    private mixed $value;
    private bool $isHit;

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

        return $this;
    }

    public function expiresAt(?\DateTimeInterface $expiration): static
    {
        return $this;
    }

    public function expiresAfter(int|\DateInterval|null $time): static
    {
        return $this;
    }
}
