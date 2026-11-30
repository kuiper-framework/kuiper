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

use kuiper\serializer\SerializerInterface;

/**
 * 使用 Serializer 进行 UserIdentity 序列化.
 */
class UserIdentityNormalizer implements UserIdentityNormalizerInterface
{
    public function __construct(
        private readonly SerializerInterface $serializer,
    ) {
    }

    public function normalize(UserIdentity $identity): array
    {
        // 使用 Serializer 序列化对象
        /** @var array<string, mixed> $data */
        $data = $this->serializer->normalize($identity);
        // 添加类名标记用于反序列化
        $data['_class'] = get_class($identity);

        return $data;
    }

    public function denormalize(array $data, string $className): UserIdentity
    {
        // 移除类名标记
        unset($data['_class']);

        // 验证类是否存在
        if (!class_exists($className)) {
            throw new \InvalidArgumentException(sprintf('UserIdentity class "%s" does not exist. User may need to re-login.', $className));
        }

        // 使用 Serializer 反序列化对象
        $identity = $this->serializer->denormalize($data, $className);
        if (!$identity instanceof UserIdentity) {
            throw new \InvalidArgumentException(sprintf('User identity class "%s" must implement UserIdentity.', $className));
        }

        return $identity;
    }
}
