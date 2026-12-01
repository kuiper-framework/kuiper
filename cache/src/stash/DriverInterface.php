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

interface DriverInterface
{
    /**
     * Returns the previously stored data as well as its expiration date in an associative array. This array contains
     * two keys - a 'data' key and an 'expiration' key. The 'data' key should be exactly the same as the value passed to
     * storeData.
     *
     * @param string $key
     *
     * @return array<mixed>
     */
    public function getData(string $key): array;

    /**
     * Takes in data from the exposed Stash class and stored it for later retrieval.
     *
     * *The first argument is an array which should map to a specific, unique location for that array, This location
     * should also be able to handle recursive deletes, where the removal of an item represented by an identical, but
     * truncated, key causes all of the 'children' keys to be removed.
     *
     * *The second argument is the data itself. This is an array which contains the raw storage as well as meta data
     * about the data. The meta data can be ignored or used by the driver but entire data parameter must be retrievable
     * exactly as it was placed in.
     *
     * *The third parameter is the expiration date of the item as a timestamp. This should also be stored, as it is
     * needed by the getData function.
     *
     * @param string $key
     * @param mixed  $data
     * @param int    $expiration
     *
     * @return bool
     */
    public function storeData(string $key, mixed $data, int $expiration): bool;

    /**
     * 精确删除单个键（不做键树/前缀级联）.
     *
     * 与 {@see clear()} 的区别：clear($key) 是「键树」语义（删除该键及其子键，
     * 供 PSR-6 的 clear 类操作使用），本方法只删除 key 本身，供
     * {@see CacheItemPool::deleteItem()} 使用。
     *
     * 继承 {@see driver\AbstractDriver} 的驱动无需实现本方法：
     * 基类提供 clear($key) 兜底的默认实现，直接实现本接口的驱动必须覆写。
     *
     * @param string $key
     *
     * @return bool 删除是否成功（键不存在视为成功）
     */
    public function delete(string $key): bool;

    /**
     * Clears the cache tree using the key array provided as the key. If called with no arguments the entire cache gets
     * cleared.
     *
     * @param string|null $key
     *
     * @return bool
     */
    public function clear(?string $key = null): bool;

    /**
     * Remove any expired code from the cache. For some drivers this can just return true, as their underlying engines
     * automatically take care of time based expiration (apc or memcache for example). This function should also be used
     * for other clean up operations that the specific engine needs to handle. This function is generally called outside
     * of user requests as part of a maintenance check, so it is okay if the code in this function takes some time to
     * run,.
     *
     * 池层不会自动调度 purge()，需要由应用侧的定时任务（如 cron / Swoole timer）
     * 周期性调用。
     *
     * @return bool
     */
    public function purge(): bool;
}
