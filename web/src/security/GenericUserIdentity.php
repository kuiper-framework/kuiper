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

namespace kuiper\web\security;

/**
 * 通用 UserIdentity 实现.
 *
 * 支持动态属性，适用于大多数场景。
 */
class GenericUserIdentity implements UserIdentity
{
    /**
     * @var array<mixed>
     */
    private array $attributes;

    /**
     * @param array<mixed> $attributes
     */
    public function __construct(array $attributes = [])
    {
        $this->attributes = $attributes;
    }

    public function getUsername(): string
    {
        return $this->getString('username');
    }

    private function getString(string $key, string $default = ''): string
    {
        $value = $this->get($key, $default);

        return is_scalar($value) ? (string) $value : $default;
    }

    /**
     * @return array<string>
     */
    public function getAuthorities(): array
    {
        $authorities = $this->get('authorities', []);
        if (null === $authorities) {
            return [];
        }
        if (!is_array($authorities)) {
            $authorities = [$authorities];
        }
        $result = [];
        foreach ($authorities as $authority) {
            if (is_string($authority)) {
                $result[] = $authority;
            } elseif (is_int($authority) || is_float($authority) || is_bool($authority)) {
                $result[] = (string) $authority;
            }
        }

        return $result;
    }

    /**
     * 获取用户 ID.
     */
    public function getId(): mixed
    {
        return $this->get('id');
    }

    /**
     * 获取用户名称.
     */
    public function getName(): string
    {
        return $this->getString('name', $this->getUsername());
    }

    /**
     * 获取用户角色.
     *
     * @return array<mixed>
     */
    public function getRoles(): array
    {
        return (array) $this->get('roles', $this->getAuthorities());
    }

    /**
     * 获取任意属性值.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    /**
     * 检查属性是否存在.
     */
    public function has(string $key): bool
    {
        return isset($this->attributes[$key]);
    }

    /**
     * 获取所有属性.
     *
     * @return array<mixed>
     */
    public function all(): array
    {
        return $this->attributes;
    }
}
