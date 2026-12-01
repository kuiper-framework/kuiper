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

/**
 * 可持久化的缓存条目接口（PSR-6 CacheItemInterface + save()）.
 *
 * CacheItemPool::getItem() 返回的条目与 save() 接受的条目都必须是本接口
 * 的实现；通过 CacheItemPool::setItemClass() 注入自定义条目类时同样要求
 * 实现本接口，避免 getItem() 返回一个 save() 无法处理的条目。
 */
interface StashItemInterface extends CacheItemInterface
{
    /**
     * 将条目写入底层驱动.
     */
    public function save(): bool;
}
