<?php

declare(strict_types=1);

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace kuiper\web\ratelimit\Storage;

/**
 * 速率限制存储接口.
 */
interface RateLimitStorageInterface
{
    /**
     * 增加计数器值.
     *
     * @param string $key  键
     * @param int    $step 增加步长
     * @param int    $ttl  过期时间（秒）
     *
     * @return int 新的值
     */
    public function increment(string $key, int $step, int $ttl): int;

    /**
     * 获取计数器值.
     *
     * @param string $key 键
     *
     * @return int|null 当前值，不存在时返回 null
     */
    public function get(string $key): ?int;

    /**
     * 重置计数器.
     *
     * @param string $key 键
     */
    public function reset(string $key): void;
}
