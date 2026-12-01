<?php

declare(strict_types=1);

namespace kuiper\cache\invalidation;

/**
 * 支持「仅失效进程本地数据」的缓存实现.
 *
 * 跨进程失效广播的本地侧契约：订阅方收到失效消息后，只清理**本进程**的
 * 缓存层（如 ArrayCache L1、驱动的分组索引本地缓存），不应重新触发对
 * Redis 等共享层的删除（否则会造成失效风暴甚至广播回环）。
 *
 * 非「本地」的层（如包装 Redis 的 SimpleCache）不实现本接口，
 * ChainedCache::invalidateLocal() 会自动跳过它们。
 */
interface LocalInvalidationInterface
{
    /**
     * 失效本进程内的单个键（不含共享层）.
     */
    public function invalidateLocal(string $key): void;

    /**
     * 清空本进程内的全部本地条目（不含共享层）.
     */
    public function clearLocal(): void;
}
