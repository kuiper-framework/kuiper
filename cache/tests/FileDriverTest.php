<?php

declare(strict_types=1);

namespace kuiper\cache;

use kuiper\cache\stash\driver\FileDriver;
use PHPUnit\Framework\TestCase;

class FileDriverTest extends TestCase
{
    private string $cacheDir;
    private FileDriver $driver;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir().'/kuiper-test-'.uniqid();
        $this->driver = new FileDriver(['dir' => $this->cacheDir, 'ttl' => 3600]);
    }

    protected function tearDown(): void
    {
        // 清理测试缓存目录
        if (is_dir($this->cacheDir)) {
            $files = glob($this->cacheDir.'/*');
            foreach ($files as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($this->cacheDir);
        }
    }

    public function testStoreAndGet(): void
    {
        $data = ['test' => 'value', 'number' => 123];
        $expiration = time() + 3600;

        $result = $this->driver->storeData('test_key', $data, $expiration);
        $this->assertTrue($result);

        $retrieved = $this->driver->getData('test_key');
        $this->assertIsArray($retrieved);
        $this->assertEquals($data, $retrieved['data']);
        $this->assertEquals($expiration, $retrieved['expiration']);
    }

    public function testGetNonExistentKey(): void
    {
        $result = $this->driver->getData('non_existent_key');
        $this->assertEmpty($result);
        $this->assertIsArray($result);
    }

    public function testExpiration(): void
    {
        $data = ['test' => 'value'];
        // 设置已过期的时间
        $expiration = time() - 1;

        $this->driver->storeData('expired_key', $data, $expiration);

        // 过期的数据应该返回空数组
        $result = $this->driver->getData('expired_key');
        $this->assertEmpty($result);
    }

    public function testUpdateExistingKey(): void
    {
        $data1 = ['version' => 1];
        $data2 = ['version' => 2];

        $this->driver->storeData('update_key', $data1, time() + 3600);
        $this->driver->storeData('update_key', $data2, time() + 3600);

        $result = $this->driver->getData('update_key');
        $this->assertEquals($data2, $result['data']);
    }

    public function testClearSpecificKey(): void
    {
        $this->driver->storeData('key1', ['data' => 'value1'], time() + 3600);
        $this->driver->storeData('key2', ['data' => 'value2'], time() + 3600);

        $result = $this->driver->clear('key1');
        $this->assertTrue($result);

        $this->assertEmpty($this->driver->getData('key1'));
        $this->assertNotEmpty($this->driver->getData('key2'));
    }

    public function testClearAll(): void
    {
        $this->driver->storeData('key1', ['data' => 'value1'], time() + 3600);
        $this->driver->storeData('key2', ['data' => 'value2'], time() + 3600);
        $this->driver->storeData('key3', ['data' => 'value3'], time() + 3600);

        $result = $this->driver->clear(null);
        $this->assertTrue($result);

        $this->assertEmpty($this->driver->getData('key1'));
        $this->assertEmpty($this->driver->getData('key2'));
        $this->assertEmpty($this->driver->getData('key3'));
    }

    public function testPurge(): void
    {
        // 存储一个已过期的条目
        $this->driver->storeData('expired_key', ['data' => 'expired'], time() - 1);

        // 存储一个未过期的条目
        $this->driver->storeData('valid_key', ['data' => 'valid'], time() + 3600);

        $result = $this->driver->purge();
        $this->assertTrue($result);

        // 过期的条目应该被清理
        $this->assertEmpty($this->driver->getData('expired_key'));

        // 未过期的条目应该保留
        $this->assertNotEmpty($this->driver->getData('valid_key'));
    }

    public function testComplexDataTypes(): void
    {
        $complexData = [
            'string' => 'test',
            'integer' => 123,
            'float' => 3.14,
            'boolean' => true,
            'null' => null,
            'array' => [1, 2, 3],
            'nested' => [
                'key' => 'value',
                'list' => ['a', 'b', 'c'],
            ],
        ];

        $this->driver->storeData('complex_key', $complexData, time() + 3600);

        $result = $this->driver->getData('complex_key');
        $this->assertEquals($complexData, $result['data']);
    }

    public function testLargeData(): void
    {
        // 创建较大的数据集
        $largeData = [];
        for ($i = 0; $i < 1000; ++$i) {
            $largeData['item_'.$i] = str_repeat('x', 100);
        }

        $this->driver->storeData('large_key', $largeData, time() + 3600);

        $result = $this->driver->getData('large_key');
        $this->assertEquals($largeData, $result['data']);
        $this->assertCount(1000, $result['data']);
    }

    public function testSpecialCharactersInKey(): void
    {
        $specialKeys = [
            'key/with/slashes',
            'key:with:colons',
            'key-with-dashes',
            'key_with_underscores',
            'key.with.dots',
            'key with spaces',
        ];

        foreach ($specialKeys as $key) {
            $this->driver->storeData($key, ['key' => $key], time() + 3600);
        }

        foreach ($specialKeys as $key) {
            $result = $this->driver->getData($key);
            $this->assertEquals(['key' => $key], $result['data']);
        }
    }

    public function testConcurrentAccess(): void
    {
        // 模拟并发写入相同的键
        $data1 = ['version' => 1, 'timestamp' => time()];
        $data2 = ['version' => 2, 'timestamp' => time() + 1];

        $this->driver->storeData('concurrent_key', $data1, time() + 3600);
        $this->driver->storeData('concurrent_key', $data2, time() + 3600);

        $result = $this->driver->getData('concurrent_key');

        // 最后一次写入应该生效
        $this->assertEquals($data2['version'], $result['data']['version']);
    }

    public function testCacheDirCreation(): void
    {
        $newCacheDir = sys_get_temp_dir().'/kuiper-test-new-'.uniqid();

        // 确保目录不存在
        $this->assertDirectoryDoesNotExist($newCacheDir);

        // 创建驱动应该自动创建目录
        $driver = new FileDriver(['dir' => $newCacheDir]);
        $this->assertDirectoryExists($newCacheDir);

        // 清理
        $driver->clear(null);
        rmdir($newCacheDir);
    }

    public function testEmptyData(): void
    {
        $emptyData = [];

        $this->driver->storeData('empty_key', $emptyData, time() + 3600);

        $result = $this->driver->getData('empty_key');
        $this->assertEquals($emptyData, $result['data']);
    }

    public function testUnicodeData(): void
    {
        $unicodeData = [
            'chinese' => '中文测试',
            'japanese' => '日本語テスト',
            'korean' => '한국어 테스트',
            'emoji' => '😀🎉🚀',
            'mixed' => 'Hello 世界 🌍',
        ];

        $this->driver->storeData('unicode_key', $unicodeData, time() + 3600);

        $result = $this->driver->getData('unicode_key');
        $this->assertEquals($unicodeData, $result['data']);
    }
}
