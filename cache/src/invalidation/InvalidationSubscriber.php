<?php

declare(strict_types=1);

namespace kuiper\cache\invalidation;

/**
 * 缓存失效订阅器（Redis pub/sub 订阅侧）.
 *
 * 在常驻进程里运行 {@see run()}：阻塞订阅失效通道，收到消息后调用
 * 注册的清理回调（通常是 ChainedCache::invalidateLocal() 与
 * RedisDriver::invalidateLocalGroupIndex()）。
 *
 * 断线重连：subscribe 断开（Redis 重启、网络抖动）后按指数退避重试，
 * 重连上限间隔 30 秒；订阅期间的异常不向外抛，保证常驻进程存活。
 *
 * 优雅降级：pub/sub 是 at-most-once，掉线窗口内的消息会丢失——
 * 本地缓存 TTL（ChainedCache L1 构造 TTL、RedisDriver index_cache_ttl）
 * 是最终兜底，两者互补。
 */
class InvalidationSubscriber
{
    private \Redis $redis;

    private string $channel;

    /** @var callable(array<mixed, mixed>): void */
    private $handler;

    /** @var callable(string, string): void|null */
    private $logger;

    private bool $stopped = false;

    private int $maxRetryIntervalSeconds = 30;

    /**
     * @param \Redis                              $redis   订阅专用连接（subscribe 会独占连接）
     * @param string                              $channel 与 {@see InvalidationBroadcaster} 一致
     * @param callable(array<mixed, mixed>): void $handler 收到消息后的本地清理回调，
     *                                                     入参为解码后的 payload
     *                                                     （形如 ['keys' => [...], 'groups' => [...], 'all' => true]）
     * @param callable(string, string): void|null $logger  可选日志函数（level, message）
     */
    public function __construct(\Redis $redis, string $channel, callable $handler, ?callable $logger = null)
    {
        $this->redis = $redis;
        $this->channel = $channel;
        $this->handler = $handler;
        $this->logger = $logger;
    }

    /**
     * 阻塞订阅循环（常驻进程调用）：断线后指数退避重连（1s、2s、4s…上限 30s）.
     *
     * @param float $initialRetryIntervalSeconds 首次重连等待（测试可调小）
     */
    public function run(float $initialRetryIntervalSeconds = 1.0): void
    {
        $retryInterval = $initialRetryIntervalSeconds;
        while (!$this->stopped) {
            try {
                // subscribeOnce() 正常返回只有两种可能：stop() 触发了
                // unsubscribe（循环条件会退出）或连接意外断开——统一走重连
                $this->subscribeOnce();
                $this->log('warning', 'Cache invalidation subscription ended unexpectedly, reconnecting');
            } catch (\Throwable $e) {
                // stop() 可能在 subscribeOnce() 阻塞期间由信号处理/关闭钩子调用，
                // 必须重新读取标志（静态分析对循环条件收窄后的属性不会因方法调用
                // 而失效，这里通过访问器显式重新取值）
                if ($this->isStopped()) {
                    return;
                }
                $this->log('warning', sprintf('Cache invalidation subscription error: %s', $e->getMessage()));
            }

            // 优雅降级：订阅不可用时按退避间隔等待，不抛出、不阻塞业务线程外的资源
            usleep((int) round($retryInterval * 1_000_000));
            $retryInterval = min($retryInterval * 2, $this->maxRetryIntervalSeconds);
        }
    }

    /**
     * 请求停止订阅循环（由信号处理或进程关闭钩子调用）.
     */
    public function stop(): void
    {
        $this->stopped = true;
        try {
            // unsubscribe 阻塞的 subscribe() 循环，让 run() 尽快返回
            $this->redis->unsubscribe([$this->channel]);
        } catch (\Throwable) {
            // 连接已断开时忽略
        }
    }

    /**
     * 单轮订阅（给测试与自定义事件循环复用）：阻塞直到连接断开或 stop().
     */
    public function subscribeOnce(): void
    {
        $handler = $this->handler;
        $this->redis->subscribe([$this->channel], function (\Redis $redis, string $channel, string $message) use ($handler): void {
            $payload = json_decode($message, true);
            if (!\is_array($payload)) {
                return;
            }
            $handler($payload);
        });
    }

    private function isStopped(): bool
    {
        return $this->stopped;
    }

    private function log(string $level, string $message): void
    {
        if (null !== $this->logger) {
            ($this->logger)($level, $message);
        }
    }
}
