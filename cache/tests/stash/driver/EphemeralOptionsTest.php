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
     * 容量触顶触发 purge：过期项先清，超量时按 fillRate 保留最新的条目.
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
        // 第 6 条写入前触发 purge：全数未过期，按 fillRate 保留最新 2 条
        $driver->storeData('k5', 5, $clock + 3600);

        $store = $this->store($driver);
        self::assertArrayHasKey('k5', $store);
        self::assertCount(3, $store, '超容量时应保留 maxItems * fillRate = 2 条再加新写入的 1 条');
        self::assertSame(['k3', 'k4', 'k5'], array_keys($store), '应保留最新的条目');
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
