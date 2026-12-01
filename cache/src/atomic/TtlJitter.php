<?php

declare(strict_types=1);

namespace kuiper\cache\atomic;

/**
 * TTL 抖动工具：给批量写入的缓存条目叠加随机偏移，避免同批键同时过期
 * 造成缓存雪崩（大量 key 同一瞬间集体 miss，请求全部打到后端）.
 *
 * 用法：
 *
 *   $cache->set($key, $value, TtlJitter::apply(3600));        // ±10%（默认）
 *   $cache->set($key, $value, TtlJitter::apply(3600, 0.25));  // ±25%
 *
 * 语义：返回 [ttl*(1-ratio), ttl*(1+ratio)] 内均匀分布的整数，
 * ttl<=0 或 ratio<=0 时原样返回。
 */
final class TtlJitter
{
    /**
     * @param int   $ttl   基准 TTL（秒）
     * @param float $ratio 抖动比例（0.1 = ±10%）；0 表示关闭抖动
     */
    public static function apply(int $ttl, float $ratio = 0.1): int
    {
        if ($ttl <= 0 || $ratio <= 0.0) {
            return $ttl;
        }

        $spread = max(1, (int) round($ttl * $ratio));

        return $ttl + random_int(-$spread, $spread);
    }

    private function __construct()
    {
    }
}
