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

use kuiper\cache\stash\DriverInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 驱动层的键合法性校验.
 *
 * 池层与所有驱动共用同一套规则（见 KeyValidator）：键必须至少包含一个
 * 非空分段，空键与只含分隔符的键一律拒绝，避免它们被映射到同一个存储键.
 */
class KeyValidationTest extends TestCase
{
    private string $cacheDir;

    /**
     * 用例中创建的临时目录，tearDown 时清理.
     *
     * @var array<int, string>
     */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        $this->cacheDir = $this->createTempDir();
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            if (is_dir($dir)) {
                foreach (glob($dir.'/*') ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($dir);
            }
        }
        $this->tempDirs = [];
    }

    /**
     * 每个用例用独立的驱动实例，避免用例之间共享状态.
     *
     * FileDriver 需要临时目录，放到用例里单独测（见 testFileDriver*）.
     *
     * @return array<string, callable(): DriverInterface>
     */
    public static function driverProvider(): array
    {
        return [
            'ephemeral' => [static fn (): DriverInterface => new Ephemeral()],
            'composite' => [static fn (): DriverInterface => new Composite(['drivers' => [new Ephemeral()]])],
        ];
    }

    #[DataProvider('driverProvider')]
    public function testGetDataRejectsInvalidKeys(callable $factory): void
    {
        $this->expectException(\Psr\Cache\InvalidArgumentException::class);
        $this->expectExceptionMessage('must contain at least one non-empty segment');

        $factory()->getData('');
    }

    #[DataProvider('driverProvider')]
    public function testStoreDataRejectsInvalidKeys(callable $factory): void
    {
        $this->expectException(\Psr\Cache\InvalidArgumentException::class);

        $factory()->storeData('//', ['v' => 1], time() + 60);
    }

    #[DataProvider('driverProvider')]
    public function testClearRejectsInvalidKeys(callable $factory): void
    {
        $this->expectException(\Psr\Cache\InvalidArgumentException::class);

        $factory()->clear('/');
    }

    #[DataProvider('driverProvider')]
    public function testClearWithoutKeyClearsEverything(callable $factory): void
    {
        // null 表示清空全部，不是非法键
        $this->assertTrue($factory()->clear(null));
    }

    #[DataProvider('driverProvider')]
    public function testKeysWithAtLeastOneValidSegmentAreAccepted(callable $factory): void
    {
        $driver = $factory();

        $this->assertTrue($driver->storeData('a//b', ['v' => 1], time() + 60));

        $data = $driver->getData('a//b');

        $this->assertSame(['v' => 1], $data['data'] ?? null);
    }

    public function testFileDriverRejectsInvalidKeys(): void
    {
        $driver = new FileDriver(['dir' => $this->cacheDir]);

        $this->expectException(\Psr\Cache\InvalidArgumentException::class);

        $driver->getData('');
    }

    public function testFileDriverRejectsInvalidKeysOnStoreAndClear(): void
    {
        $driver = new FileDriver(['dir' => $this->cacheDir]);

        try {
            $driver->storeData('', ['v' => 1], time() + 60);
            $this->fail('storeData 应当抛出异常');
        } catch (\Psr\Cache\InvalidArgumentException $e) {
            $this->assertStringContainsString('must contain at least one non-empty segment', $e->getMessage());
        }

        try {
            $driver->clear('//');
            $this->fail('clear 应当抛出异常');
        } catch (\Psr\Cache\InvalidArgumentException $e) {
            $this->assertStringContainsString('must contain at least one non-empty segment', $e->getMessage());
        }
    }

    public function testFileDriverAcceptsKeysWithAValidSegment(): void
    {
        $driver = new FileDriver(['dir' => $this->cacheDir]);

        $this->assertTrue($driver->storeData('a//b', ['v' => 1], time() + 60));
        $this->assertSame(['v' => 1], $driver->getData('a//b')['data'] ?? null);
    }

    public function testEphemeralRejectsInvalidKeys(): void
    {
        $driver = new Ephemeral();

        $this->expectException(\Psr\Cache\InvalidArgumentException::class);

        $driver->getData('');
    }

    public function testInvalidKeyExceptionIsAlsoAPsr16Exception(): void
    {
        $driver = new Ephemeral();

        try {
            $driver->getData('');
            $this->fail('getData 应当抛出异常');
        } catch (\Psr\SimpleCache\InvalidArgumentException $e) {
            $this->assertStringContainsString('must contain at least one non-empty segment', $e->getMessage());
        }
    }

    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir().'/kuiper-cache-key-test-'.uniqid('', true);
        mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }
}
