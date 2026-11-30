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

class FileDriverTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir().'/kuiper-cache-test-'.uniqid('', true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->cacheDir)) {
            foreach (glob($this->cacheDir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->cacheDir);
        }
    }

    private function createDriver(): FileDriver
    {
        return new FileDriver(['dir' => $this->cacheDir, 'ttl' => 60]);
    }

    public function testStoreAndGetRoundTrip(): void
    {
        $driver = $this->createDriver();
        $expiration = time() + 60;

        $this->assertTrue($driver->storeData('demo', ['foo' => 'bar'], $expiration));

        $data = $driver->getData('demo');
        $this->assertSame(['foo' => 'bar'], $data['data'] ?? null);
        $this->assertSame($expiration, $data['expiration'] ?? null);
    }

    public function testMissingKeyReturnsEmptyArray(): void
    {
        $this->assertSame([], $this->createDriver()->getData('missing'));
    }

    public function testExpiredEntryIsRemoved(): void
    {
        $driver = $this->createDriver();
        $driver->storeData('expired', ['foo' => 'bar'], time() - 1);

        $this->assertSame([], $driver->getData('expired'));
        // 过期条目被清理，再读依然为空
        $this->assertSame([], $driver->getData('expired'));
    }

    public function testCorruptedFileIsRemoved(): void
    {
        $driver = $this->createDriver();
        $driver->storeData('broken', ['foo' => 'bar'], time() + 60);
        foreach (glob($this->cacheDir.'/*') ?: [] as $file) {
            file_put_contents($file, '{not-json');
        }

        $this->assertSame([], $driver->getData('broken'));
    }

    public function testVersionMismatchIsRemoved(): void
    {
        $driver = $this->createDriver();
        $driver->storeData('stale', ['foo' => 'bar'], time() + 60);
        foreach (glob($this->cacheDir.'/*') ?: [] as $file) {
            $payload = json_decode((string) file_get_contents($file), true);
            $payload['version'] = 'v0';
            file_put_contents($file, json_encode($payload));
        }

        $this->assertSame([], $driver->getData('stale'));
    }

    /**
     * clear(null) 清空全部；purge() 是维护性清理，只删除过期条目.
     */
    public function testClearRemovesAllAndPurgeRemovesExpiredOnly(): void
    {
        $driver = $this->createDriver();
        $driver->storeData('live', ['v' => 1], time() + 60);
        $driver->storeData('expired', ['v' => 2], time() - 1);

        $this->assertTrue($driver->clear(null));
        $this->assertSame([], $driver->getData('live'));
        $this->assertSame([], $driver->getData('expired'));

        $driver->storeData('live', ['v' => 3], time() + 60);
        $driver->storeData('expired', ['v' => 4], time() - 1);
        $this->assertTrue($driver->purge());

        // 活跃条目保留，仅过期条目被清理
        $this->assertSame(['v' => 3], $driver->getData('live')['data'] ?? null);
        $this->assertSame([], $driver->getData('expired'));
    }

    public function testCreatesCacheDirectoryWhenMissing(): void
    {
        $this->assertDirectoryDoesNotExist($this->cacheDir);
        $driver = $this->createDriver();
        $this->assertDirectoryExists($this->cacheDir);
        $this->assertSame([], $driver->getData('any'));
    }
}
