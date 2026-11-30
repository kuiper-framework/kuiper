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

class CompositeTest extends TestCase
{
    public function testRejectsEmptyDriverList(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Composite(['drivers' => []]);
    }

    public function testRejectsNonDriverEntries(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Composite(['drivers' => ['not-a-driver', 42]]);
    }

    public function testReadsFromFirstDriverWithData(): void
    {
        $primary = new Ephemeral();
        $fallback = new Ephemeral();
        $fallback->storeData('key', ['from' => 'fallback'], time() + 60);
        $composite = new Composite(['drivers' => [$primary, $fallback]]);

        // 主缓存未命中时读取备缓存
        $data = $composite->getData('key');
        $this->assertSame(['from' => 'fallback'], $data['data'] ?? null);
    }

    public function testPromotesDataBackToFailedDrivers(): void
    {
        $primary = new Ephemeral();
        $fallback = new Ephemeral();
        $fallback->storeData('key', ['from' => 'fallback'], time() + 120);
        $composite = new Composite(['drivers' => [$primary, $fallback]]);

        $composite->getData('key');

        // 读取到的数据回填到此前未命中的驱动
        $data = $primary->getData('key');
        $this->assertSame(['from' => 'fallback'], $data['data'] ?? null);
    }

    public function testWritesToAllDrivers(): void
    {
        $primary = new Ephemeral();
        $fallback = new Ephemeral();
        $composite = new Composite(['drivers' => [$primary, $fallback]]);

        $this->assertTrue($composite->storeData('key', ['v' => 1], time() + 60));

        foreach ([$primary, $fallback] as $driver) {
            $data = $driver->getData('key');
            $this->assertSame(['v' => 1], $data['data'] ?? null);
        }
    }

    /**
     * clear/purge 作用到全部驱动；purge 只清过期条目.
     */
    public function testClearAndPurgeApplyToAllDrivers(): void
    {
        $primary = new Ephemeral();
        $fallback = new Ephemeral();
        $composite = new Composite(['drivers' => [$primary, $fallback]]);
        $composite->storeData('key', ['v' => 1], time() + 60);

        $this->assertTrue($composite->clear('key'));
        foreach ([$primary, $fallback] as $driver) {
            $this->assertSame([], $driver->getData('key'));
        }

        $composite->storeData('live', ['v' => 2], time() + 60);
        $composite->storeData('expired', ['v' => 3], time() - 1);
        $this->assertTrue($composite->purge());
        foreach ([$primary, $fallback] as $driver) {
            $this->assertSame(['v' => 2], $driver->getData('live')['data'] ?? null);
            $this->assertSame([], $driver->getData('expired'));
        }
    }
}
