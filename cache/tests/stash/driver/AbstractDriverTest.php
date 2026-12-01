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

namespace kuiper\cache\tests\stash\driver;

use kuiper\cache\stash\driver\AbstractDriver;
use PHPUnit\Framework\TestCase;

class AbstractDriverTest extends TestCase
{
    /**
     * 精确删除是追加到 DriverInterface 的方法：继承 AbstractDriver 的存量
     * 自定义驱动未覆写 delete() 时，基类以 clear($key) 兜底，接口扩展不再
     * 造成「抽象方法未实现」的致命错误.
     */
    public function testDeleteFallsBackToClearForLegacyDrivers(): void
    {
        $driver = new class extends AbstractDriver {
            public array $store = [
                'a' => ['data' => ['v' => 1], 'expiration' => PHP_INT_MAX],
                'a/b' => ['data' => ['v' => 2], 'expiration' => PHP_INT_MAX],
            ];

            public array $cleared = [];

            public function getData(string $key): array
            {
                return $this->store[$key] ?? [];
            }

            public function storeData(string $key, mixed $data, int $expiration): bool
            {
                $this->store[$key] = ['data' => $data, 'expiration' => $expiration];

                return true;
            }

            public function clear(?string $key = null): bool
            {
                $this->cleared[] = $key ?? '';

                return true;
            }

            public function purge(): bool
            {
                return true;
            }
        };

        $this->assertTrue($driver->delete('a'));
        $this->assertSame(['a'], $driver->cleared);
    }

    /**
     * 兜底实现同样拒绝非法键（与各驱动行为一致）.
     */
    public function testDeleteFallbackRejectsInvalidKey(): void
    {
        $driver = new class extends AbstractDriver {
            public function getData(string $key): array
            {
                return [];
            }

            public function storeData(string $key, mixed $data, int $expiration): bool
            {
                return true;
            }

            public function clear(?string $key = null): bool
            {
                return true;
            }

            public function purge(): bool
            {
                return true;
            }
        };

        $this->expectException(\Psr\Cache\InvalidArgumentException::class);
        $driver->delete('');
    }
}
