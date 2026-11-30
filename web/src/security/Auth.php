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

use kuiper\web\exception\UnauthorizedException;
use kuiper\web\session\SessionInterface;

class Auth implements AuthInterface
{
    public function __construct(
        private readonly SessionInterface $session,
        private readonly ?UserIdentityNormalizerInterface $normalizer = null,
        private readonly string $sessionKey = 'auth',
    ) {
    }

    public function getSessionKey(): string
    {
        return $this->sessionKey;
    }

    public function getIdentity(): UserIdentity
    {
        if (!$this->session->has($this->sessionKey)) {
            throw new UnauthorizedException('Current user was not authorized');
        }

        $data = $this->session->get($this->sessionKey);

        // 向后兼容：如果是对象直接返回
        if ($data instanceof UserIdentity) {
            return $data;
        }

        // 新方式：从数组反序列化
        if (is_array($data)) {
            return $this->denormalizeIdentity($data);
        }

        throw new UnauthorizedException('Invalid session data');
    }

    /**
     * 用户登录操作.
     *
     * {@inheritdoc}
     */
    public function login(UserIdentity $identity): void
    {
        // 防止会话固定攻击: 登录后重新生成 session ID
        $this->session->regenerateId(true);
        $data = $this->normalizeIdentity($identity);
        $this->session->set($this->sessionKey, $data);
    }

    /**
     * 用户注销操作.
     */
    public function logout(bool $destroySession = true): void
    {
        if ($destroySession) {
            $this->session->destroy();
        } else {
            $this->session->set($this->sessionKey, null);
        }
    }

    /**
     * 判断用户是否登录.
     */
    public function isGuest(): bool
    {
        return !$this->session->has($this->sessionKey);
    }

    /**
     * {@inheritdoc}
     */
    public function isAuthorized(): bool
    {
        return $this->session->has($this->sessionKey);
    }

    /**
     * 将 UserIdentity 序列化为数组用于会话存储.
     *
     * @return array<mixed>
     */
    private function normalizeIdentity(UserIdentity $identity): array
    {
        if (null !== $this->normalizer) {
            return $this->normalizer->normalize($identity);
        }

        // 降级方案：使用反射
        $data = get_object_vars($identity);
        $data['_class'] = get_class($identity);

        return $data;
    }

    /**
     * 从数组反序列化为 UserIdentity 对象.
     *
     * @param array<mixed> $data
     */
    private function denormalizeIdentity(array $data): UserIdentity
    {
        $className = $data['_class'] ?? GenericUserIdentity::class;
        unset($data['_class']);
        if (!is_string($className)) {
            throw new \InvalidArgumentException('User identity class name must be a string');
        }

        if (null !== $this->normalizer) {
            return $this->normalizer->denormalize($data, $className);
        }

        // 降级方案：使用 GenericUserIdentity
        if (GenericUserIdentity::class === $className) {
            // 如果有 attributes 键，使用它；否则直接使用整个数组
            $attributes = $data['attributes'] ?? $data;

            return new GenericUserIdentity(is_array($attributes) ? $attributes : $data);
        }

        throw new \InvalidArgumentException(sprintf('UserIdentityNormalizer required for class "%s"', $className));
    }
}
