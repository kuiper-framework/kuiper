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
 * UserIdentity 序列化接口.
 *
 * 处理 UserIdentity 对象与数组之间的转换，用于会话存储。
 */
interface UserIdentityNormalizerInterface
{
    /**
     * 将 UserIdentity 对象序列化为数组.
     *
     * @param UserIdentity $identity 用户身份对象
     *
     * @return array<string, mixed> 序列化后的数组，包含 _class 标记
     */
    public function normalize(UserIdentity $identity): array;

    /**
     * 将数组反序列化为 UserIdentity 对象.
     *
     * @param array<string, mixed> $data      序列化的数组数据
     * @param string               $className 要实例化的类名
     *
     * @return UserIdentity 反序列化后的用户身份对象
     *
     * @throws \InvalidArgumentException 如果类不存在或数据无效
     */
    public function denormalize(array $data, string $className): UserIdentity;
}
