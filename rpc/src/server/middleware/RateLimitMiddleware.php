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

namespace kuiper\rpc\server\middleware;

use kuiper\rpc\exception\RateLimitExceededException;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\middleware\MiddlewareInterface;
use kuiper\rpc\RpcRequestHandlerInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

/**
 * 速率限制中间件.
 *
 * 基于令牌桶算法实现请求速率限制，防止 DDoS 攻击。
 *
 * 与旧版本（swoole 分支）的差异：v0.9 的 RpcRequest 不携带 HTTP 头，
 * 因此客户端 IP 只能通过 request attribute 传入，默认依次查找
 * client_ip、remote_addr、remote_address 三个 attribute。
 */
class RateLimitMiddleware implements MiddlewareInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * 请求速率配置: [速率限制 => 令牌数].
     *
     * 例如: '10/s' 表示每秒补充 10 个令牌，'100/m' 表示每分钟补充 100 个令牌.
     * s=秒, m=分钟, h=小时, d=天
     */
    private const RATE_PATTERN = '/^(\d+)\/([smhd])$/';

    private const TIME_UNITS = [
        's' => 1,
        'm' => 60,
        'h' => 3600,
        'd' => 86400,
    ];

    /**
     * 桶状态清理间隔（秒）.
     */
    private const CLEANUP_INTERVAL = 300;

    /**
     * 桶状态最长保留时间（秒）.
     */
    private const BUCKET_EXPIRATION = 3600;

    /**
     * 默认查找客户端 IP 的 attribute 名称，按顺序取第一个非空值.
     *
     * @var string[]
     */
    private const DEFAULT_IP_ATTRIBUTES = ['client_ip', 'remote_addr', 'remote_address'];

    /**
     * 存储每个客户端的令牌桶状态.
     *
     * @var array<string, TokenBucket>
     */
    private array $tokenBuckets = [];

    /**
     * 上次清理时间.
     */
    private int $lastCleanupTime;

    /**
     * 每秒补充的令牌数.
     */
    private readonly float $refillRate;

    /**
     * @param string      $rate               速率配置，例如 10/s、100/m
     * @param int         $burst              令牌桶容量
     * @param string|null $clientIdentifier   客户端标识所在的 attribute 名，null 表示使用客户端 IP
     * @param int         $cleanupInterval    桶状态清理间隔（秒）
     * @param string[]    $clientIpAttributes 客户端 IP 所在的 attribute 名列表
     *
     * @throws \InvalidArgumentException 速率配置格式非法
     */
    public function __construct(
        private readonly string $rate = '100/s',
        private readonly int $burst = 10,
        private readonly ?string $clientIdentifier = null,
        private readonly int $cleanupInterval = self::CLEANUP_INTERVAL,
        private readonly array $clientIpAttributes = self::DEFAULT_IP_ATTRIBUTES,
    ) {
        $this->refillRate = self::parseRate($this->rate);
        $this->lastCleanupTime = time();
    }

    /**
     * {@inheritDoc}
     */
    public function process(RpcRequestInterface $request, RpcRequestHandlerInterface $handler): RpcResponseInterface
    {
        // 定期清理过期的桶状态
        $this->cleanupExpiredBuckets();

        // 获取客户端标识符
        $clientId = $this->getClientId($request);
        if (null === $clientId) {
            // 标识缺失时 fail-open 并告警：所有无标识客户端共享同一个令牌桶时，
            // 单个高频调用方可耗尽全局配额，误伤全部无标识客户端
            $this->logger?->warning('Rate limit skipped: client identifier is missing', [
                'rate' => $this->rate,
            ]);

            return $handler->handle($request);
        }

        // 检查速率限制
        if (!$this->tryConsume($clientId)) {
            $this->logger?->warning('Rate limit exceeded', [
                'client_id' => $clientId,
                'rate' => $this->rate,
            ]);

            throw new RateLimitExceededException(sprintf('Rate limit exceeded: %s', $this->rate), $this->getRetryAfter($clientId));
        }

        return $handler->handle($request);
    }

    /**
     * 尝试消费一个令牌.
     */
    private function tryConsume(string $clientId): bool
    {
        $bucket = $this->getOrCreateBucket($clientId);
        $now = microtime(true);

        // 计算需要补充的令牌数
        $elapsed = $now - $bucket->lastRefillTime;

        // 补充令牌，但不超过容量
        $bucket->tokens = min((float) $this->burst, $bucket->tokens + $elapsed * $this->refillRate);
        $bucket->lastRefillTime = $now;

        // 尝试消费令牌
        if ($bucket->tokens >= 1.0) {
            --$bucket->tokens;

            return true;
        }

        return false;
    }

    /**
     * 计算建议的等待秒数，即补满一个令牌还需要多久.
     */
    private function getRetryAfter(string $clientId): ?int
    {
        $bucket = $this->tokenBuckets[$clientId] ?? null;
        if (null === $bucket || $this->refillRate <= 0.0) {
            return null;
        }

        return max(1, (int) ceil((1.0 - $bucket->tokens) / $this->refillRate));
    }

    /**
     * 获取或创建令牌桶.
     */
    private function getOrCreateBucket(string $clientId): TokenBucket
    {
        if (!isset($this->tokenBuckets[$clientId])) {
            $this->tokenBuckets[$clientId] = new TokenBucket(
                tokens: (float) $this->burst,
                lastRefillTime: microtime(true)
            );
        }

        return $this->tokenBuckets[$clientId];
    }

    /**
     * 获取客户端标识符；无法确定时返回 null（调用方 fail-open）.
     */
    private function getClientId(RpcRequestInterface $request): ?string
    {
        // 如果指定了自定义标识符，使用它
        if (null !== $this->clientIdentifier) {
            $value = $request->getAttribute($this->clientIdentifier);

            return is_string($value) && '' !== $value ? $value : null;
        }

        // 使用 IP 地址作为标识符
        $ip = $this->getClientIp($request);

        return '' !== $ip ? $ip : null;
    }

    /**
     * 获取客户端 IP 地址.
     */
    private function getClientIp(RpcRequestInterface $request): string
    {
        foreach ($this->clientIpAttributes as $attribute) {
            $value = $request->getAttribute($attribute);
            if (is_string($value) && '' !== $value) {
                return $value;
            }
        }

        return '';
    }

    /**
     * 解析速率配置并计算每秒补充的令牌数.
     *
     * @throws \InvalidArgumentException 速率配置格式非法
     */
    private static function parseRate(string $rate): float
    {
        if (!preg_match(self::RATE_PATTERN, $rate, $matches)) {
            throw new \InvalidArgumentException(sprintf('Invalid rate format: %s. Expected format: 10/s, 100/m, etc.', $rate));
        }

        $tokens = (int) $matches[1];
        $timeUnit = self::TIME_UNITS[$matches[2]];

        return $tokens / $timeUnit;
    }

    /**
     * 清理过期的令牌桶状态.
     */
    private function cleanupExpiredBuckets(): void
    {
        $now = time();

        if ($now - $this->lastCleanupTime < $this->cleanupInterval) {
            return;
        }

        $this->lastCleanupTime = $now;

        // 清理超过 1 小时未使用的桶
        $expirationTime = microtime(true) - self::BUCKET_EXPIRATION;
        foreach ($this->tokenBuckets as $clientId => $bucket) {
            if ($bucket->lastRefillTime < $expirationTime) {
                unset($this->tokenBuckets[$clientId]);
            }
        }

        $this->logger?->debug('Cleaned up expired token buckets', [
            'remaining_buckets' => count($this->tokenBuckets),
        ]);
    }
}
