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

namespace kuiper\cache\stash\driver;

use PHPUnit\Framework\TestCase;

/**
 * Ephemeral 的 camelCase 选项语义：serialize / maxLifetime / fillRate.
 *
 * maxLifetime 截断规则（文档与实现的一致性）：maxLifetime > 0 时
 * expiration = min(expiration, now + maxLifetime)；0 表示不截断。
 */
class EphemeralOptionsTest extends TestCase
{
    public function testSerializeOptionStoresSerializedPayloadByDefault(): void
    {
        $driver = new Ephemeral();
        $driver->storeData('key', ['a' => 1], 2000000000);

        self::assertIsString($this->storedData($driver, 'key'), '默认开启序列化存储');
    }

    public function testSerializeFalseStoresRawValue(): void
    {
        $driver = new Ephemeral(['serialize' => false]);
        $driver->storeData('key', ['a' => 1], 2000000000);

        self::assertSame(['a' => 1], $this->storedData($driver, 'key'), 'serialize=false 时存原值');
    }

    /**
     * maxLifetime > 0 时把 expiration 截断到 now + maxLifetime.
     */
    public function testMaxLifetimeTruncatesExpiration(): void
    {
        $driver = new Ephemeral([
            'maxLifetime' => 10,
            'timeFactory' => static fn (): int => 1000,
        ]);
        // 池层传入的条目过期时间远大于 maxLifetime
        $driver->storeData('key', 'value', 1000 + 3600);

        self::assertSame(1010, $this->storedExpiration($driver, 'key'));
        self::assertSame('value', $driver->getData('key')['data']);
    }

    /**
     * maxLifetime 只能截短，不能延长条目自身的过期时间.
     */
    public function testMaxLifetimeDoesNotExtendShorterExpiration(): void
    {
        $driver = new Ephemeral([
            'maxLifetime' => 100,
            'timeFactory' => static fn (): int => 1000,
        ]);
        $driver->storeData('key', 'value', 1000 + 50);

        self::assertSame(1050, $this->storedExpiration($driver, 'key'));
    }

    /**
     * maxLifetime = 0（默认）表示不截断.
     */
    public function testZeroMaxLifetimeDoesNotTruncate(): void
    {
        $driver = new Ephemeral([
            'maxLifetime' => 0,
            'timeFactory' => static fn (): int => 1000,
        ]);
        $driver->storeData('key', 'value', 1000 + 3600);

        self::assertSame(1000 + 3600, $this->storedExpiration($driver, 'key'));
    }

    /**
     * 容量触顶触发淘汰：过期项先清，超量时按 fillRate 保留最新的条目.
     */
    public function testPurgeKeepsNewestEntriesAccordingToFillRate(): void
    {
        $clock = 1000;
        $driver = new Ephemeral([
            'maxItems' => 4,
            'fillRate' => 0.5,
            'timeFactory' => static function () use (&$clock): int {
                return $clock;
            },
        ]);

        for ($i = 0; $i < 5; ++$i) {
            $driver->storeData("k$i", $i, $clock + 3600);
        }
        // 第 6 条写入后：第 5 条写入触发淘汰（保留 maxItems * fillRate = 2 条
        // 再加新写入的 1 条），第 6 条写入时未触顶，直接插入
        $driver->storeData('k5', 5, $clock + 3600);

        $store = $this->store($driver);
        self::assertArrayHasKey('k5', $store);
        self::assertCount(3, $store, '超容量时应保留 maxItems * fillRate = 2 条再加新写入的 1 条');
        self::assertSame(['k3', 'k4', 'k5'], array_keys($store), '应保留最新的条目');
    }

    /**
     * 容量边界回归：写入后条目数不得超过 maxItems.
     *
     * 此前淘汰发生在「写入前」，且恰好触顶（count == maxItems）时不裁剪，
     * 写入后池里会保留 capacity+1 条，直到下一次写入才回落。
     */
    public function testCapacityPlusOneIsEvictedImmediately(): void
    {
        $clock = 1000;
        $driver = new Ephemeral([
            'maxItems' => 4,
            'fillRate' => 1.0, // 退化配置：触顶时不按比例收缩，也要守住容量上限
            'timeFactory' => static function () use (&$clock): int {
                return $clock;
            },
        ]);

        for ($i = 0; $i < 5; ++$i) {
            $driver->storeData("k$i", $i, $clock + 3600);
        }

        $store = $this->store($driver);
        self::assertCount(4, $store, '写入 maxItems+1 条后不得保留 capacity+1 条');
        self::assertSame(['k1', 'k2', 'k3', 'k4'], array_keys($store), '淘汰的应是最旧条目');
    }

    /**
     * fillRate=0（或过小）时不能因为 array_slice(x, -0) 保留全部而永不淘汰.
     */
    public function testFillRateZeroStillEvicts(): void
    {
        $clock = 1000;
        $driver = new Ephemeral([
            'maxItems' => 4,
            'fillRate' => 0,
            'timeFactory' => static function () use (&$clock): int {
                return $clock;
            },
        ]);

        for ($i = 0; $i < 6; ++$i) {
            $driver->storeData("k$i", $i, $clock + 3600);
            self::assertLessThanOrEqual(4, \count($this->store($driver)), '每次写入后条目数不得超过 maxItems');
        }

        self::assertNotEmpty($this->store($driver));
        self::assertArrayHasKey('k5', $this->store($driver), '最新的条目必须保留');
    }

    /**
     * 容量上限是硬约束：任意写入序列下，写入后条目数都不超过 maxItems.
     */
    public function testStoreSizeNeverExceedsMaxItems(): void
    {
        $clock = 1000;
        $driver = new Ephemeral([
            'maxItems' => 3,
            'timeFactory' => static function () use (&$clock): int {
                return $clock;
            },
        ]);

        for ($i = 0; $i < 30; ++$i) {
            $driver->storeData("key-$i", $i, $clock + 3600);
            self::assertLessThanOrEqual(
                3,
                \count($this->store($driver)),
                sprintf('第 %d 次写入后条目数超过容量上限', $i + 1)
            );
        }

        // 最新的 3 条保留
        self::assertSame(['key-27', 'key-28', 'key-29'], array_keys($this->store($driver)));
    }

    /**
     * 过期条目腾位：触顶时先清过期条目，活跃条目不被误淘汰.
     */
    public function testExpiredEntriesAreReclaimedBeforeLiveOnes(): void
    {
        $clock = 1000;
        $driver = new Ephemeral([
            'maxItems' => 2,
            'fillRate' => 0.5,
            'timeFactory' => static function () use (&$clock): int {
                return $clock;
            },
        ]);

        $driver->storeData('expired-1', 1, $clock - 1);
        $driver->storeData('expired-2', 2, $clock - 1);
        $driver->storeData('live', 3, $clock + 3600);

        $store = $this->store($driver);
        self::assertSame(['live'], array_keys($store), '过期条目先清，活跃条目不应被误淘汰');
    }

    private function store(Ephemeral $driver): array
    {
        $reader = \Closure::bind(static fn (Ephemeral $d): array => $d->store, null, Ephemeral::class);
        self::assertInstanceOf(\Closure::class, $reader);

        return $reader($driver);
    }

    private function storedData(Ephemeral $driver, string $key): mixed
    {
        return $this->store($driver)[$key]['data'];
    }

    private function storedExpiration(Ephemeral $driver, string $key): int
    {
        return $this->store($driver)[$key]['expiration'];
    }
}
