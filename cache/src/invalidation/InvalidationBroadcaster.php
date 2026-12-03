<?php

declare(strict_types=1);

namespace kuiper\cache\invalidation;

use kuiper\cache\stash\driver\RedisDriver;

/**
 * 缓存失效广播器（Redis pub/sub 发布侧）.
 *
 * 进程在本进程 delete / clear(group) 后调用 {@see invalidate()} /
 * {@see invalidateGroup()}，其它进程的 {@see InvalidationSubscriber}
 * 收到消息后清理各自的本地层（ArrayCache L1、RedisDriver 分组索引缓存）。
 *
 * 语义与降级：
 * - Redis pub/sub 是 at-most-once：订阅方掉线期间的消息会丢失；
 *   因此本地缓存的 TTL 仍是兜底（ChainedCache L1 的构造 TTL、
 *   RedisDriver 的 index_cache_ttl），广播只是把脏读窗口从「TTL 级」
 *   缩短到「毫秒级」。
 * - publish 失败（Redis 抖动）按日志告警处理，绝不阻塞主读写路径。
 */
class InvalidationBroadcaster
{
    private \Redis $redis;

    private string $channel;

    /** @var callable|null */
    private $logger;

    /**
     * @param \Redis                              $redis   发布用的 Redis 连接（独立于数据读写连接）
     * @param string                              $channel 失效消息通道，多应用共享 Redis 时按应用区分
     * @param callable(string, string): void|null $logger  可选日志函数（level, message）
     */
    public function __construct(\Redis $redis, string $channel = 'kuiper-cache:invalidate', ?callable $logger = null)
    {
        $this->redis = $redis;
        $this->channel = $channel;
        $this->logger = $logger;
    }

    /**
     * 广播「这些键已失效」：其它进程应清理各自本地的对应条目.
     *
     * @param array<int, string> $keys 原始键名列表
     */
    public function invalidate(array $keys): void
    {
        if (empty($keys)) {
            return;
        }

        $this->publish(['keys' => array_values($keys)]);
    }

    /**
     * 广播「该分组已失效」：其它进程应清掉本地缓存中的分组索引版本号
     * （RedisDriver::invalidateLocalGroupIndex()），避免继续用旧版本号拼键.
     *
     * @param array<int, string> $groups 组键名列表（如 ['group.users']）
     */
    public function invalidateGroup(array $groups): void
    {
        if (empty($groups)) {
            return;
        }

        $this->publish(['groups' => array_values($groups)]);
    }

    /**
     * 广播「全部本地缓存应清空」（配合整池 clear() 使用）.
     */
    public function invalidateAll(): void
    {
        $this->publish(['all' => true]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function publish(array $payload): void
    {
        try {
            $this->redis->publish($this->channel, json_encode($payload, JSON_THROW_ON_ERROR));
        } catch (\Throwable $e) {
            // 广播失败不影响本进程的删除结果：失效兜底走本地 TTL
            $this->log('warning', sprintf('Cache invalidation publish failed: %s', $e->getMessage()));
        }
    }

    private function log(string $level, string $message): void
    {
        if (null !== $this->logger) {
            ($this->logger)($level, $message);
        }
    }
}
