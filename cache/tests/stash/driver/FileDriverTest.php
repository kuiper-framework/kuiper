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

class FileDriverAllowedClassesFixture
{
    public string $name = 'foo';
}

/**
 * 嵌套 fixture：白名单内的宿主类里嵌着白名单外的对象.
 */
class FileDriverNestedHost
{
    /** @var object|null public 属性里的嵌套对象 */
    public $inner;

    /** @var object|null private 属性里的嵌套对象 */
    private $secretInner;

    /**
     * @param object|null $inner       public 属性里的嵌套对象
     * @param object|null $secretInner private 属性里的嵌套对象
     */
    public function __construct(?object $inner = null, ?object $secretInner = null)
    {
        $this->inner = $inner;
        $this->secretInner = $secretInner;
    }
}

/**
 * __wakeup 抛异常的 fixture：模拟条目在反序列化阶段损坏.
 */
class FileDriverWakingFixture
{
    public function __wakeup(): void
    {
        throw new \RuntimeException('corrupted entry');
    }
}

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

    /**
     * 版本不匹配（v1 的 JSON 文件或人为改写的版本号）一律删除并按 miss 处理.
     */
    public function testVersionMismatchIsRemoved(): void
    {
        $driver = $this->createDriver();
        $driver->storeData('stale', ['foo' => 'bar'], time() + 60);
        foreach (glob($this->cacheDir.'/*') ?: [] as $file) {
            $payload = unserialize((string) file_get_contents($file));
            $payload['version'] = 'v0';
            file_put_contents($file, serialize($payload));
        }

        $this->assertSame([], $driver->getData('stale'));
    }

    /**
     * payload 用 serialize 编码：对象值能原样往返（JSON 编码做不到）.
     */
    public function testObjectValuesSurviveRoundTrip(): void
    {
        $driver = $this->createDriver();
        $value = new \ArrayObject(['a' => 1]);

        $this->assertTrue($driver->storeData('object', $value, time() + 60));

        $data = $driver->getData('object');
        $this->assertInstanceOf(\ArrayObject::class, $data['data'] ?? null);
        $this->assertSame(['a' => 1], (array) ($data['data'] ?? null));
    }

    /**
     * 缓存目录 0700、缓存文件 0600：仅本用户可读写.
     */
    public function testCacheDirectoryAndFilesAreOwnerOnly(): void
    {
        $driver = $this->createDriver();
        $driver->storeData('secret', ['token' => 'x'], time() + 60);

        $this->assertSame('0700', substr(sprintf('%o', fileperms($this->cacheDir)), -4));
        $files = glob($this->cacheDir.'/*.cache') ?: [];
        $this->assertCount(1, $files);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($files[0])), -4));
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

    /**
     * 已存在的目录同样要校验属主：共享 /tmp 上他人抢先创建的同名目录
     * （sticky 位只保护删除，不保护创建）会让缓存文件被替换，读取时等于
     * 执行他人写入的 unserialize 载荷。
     */
    public function testRejectsDirectoryOwnedByAnotherUser(): void
    {
        mkdir($this->cacheDir, 0700, true);

        try {
            // 模拟「目录属主不是当前进程用户」：非 root 环境无法 chown 到他人，
            // 这里通过覆写属主口径的 currentUserId() 走同一条拒绝分支
            new class(['dir' => $this->cacheDir]) extends FileDriver {
                protected static function currentUserId(): int
                {
                    return parent::currentUserId() + 1;
                }
            };
            $this->fail('属主不符的缓存目录必须被拒绝');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('不属于当前用户', $e->getMessage());
        }
    }

    /**
     * 软链目录：读写会被重定向到链目标（他人可预创建软链劫持缓存路径），
     * 必须拒绝而不是继续用。
     */
    public function testRejectsSymlinkedDirectory(): void
    {
        $target = $this->cacheDir.'-target';
        mkdir($target, 0700, true);
        symlink($target, $this->cacheDir);

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('符号链接');

            $this->createDriver();
        } finally {
            @unlink($this->cacheDir);
            @rmdir($target);
        }
    }

    /**
     * 已存在目录也要收紧权限：0700，仅本用户可访问缓存内容。
     */
    public function testExistingDirectoryPermissionsAreTightened(): void
    {
        mkdir($this->cacheDir, 0777, true);

        $this->createDriver();

        $this->assertSame('0700', substr(sprintf('%o', fileperms($this->cacheDir)), -4));
    }

    /**
     * 正常目录：属主匹配、不是软链时驱动正常工作。
     */
    public function testOwnedDirectoryWorksNormally(): void
    {
        mkdir($this->cacheDir, 0700, true);

        $driver = $this->createDriver();

        $this->assertTrue($driver->storeData('demo', ['foo' => 'bar'], time() + 60));
        $this->assertSame(['foo' => 'bar'], $driver->getData('demo')['data'] ?? null);
    }

    /**
     * allowed_classes 白名单内的类能原样还原。
     */
    public function testWhitelistedClassIsRestored(): void
    {
        $driver = new FileDriver([
            'dir' => $this->cacheDir,
            'allowed_classes' => [FileDriverAllowedClassesFixture::class],
        ]);

        $driver->storeData('key', ['obj' => new FileDriverAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');
        $this->assertIsArray($data);
        $this->assertInstanceOf(FileDriverAllowedClassesFixture::class, $data['data']['obj'] ?? null);
    }

    /**
     * 白名单外的类不实例化：退化为 __PHP_Incomplete_Class → 按 miss 处理
     * （与 RedisDriver 的 allowed_classes 语义一致）。
     */
    public function testClassOutsideWhitelistIsTreatedAsMiss(): void
    {
        $driver = new FileDriver([
            'dir' => $this->cacheDir,
            'allowed_classes' => [],
        ]);

        $driver->storeData('key', ['obj' => new FileDriverAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');
        $this->assertSame([], $data, '白名单外的对象退化为不完整类 → miss');
        $this->assertSame([], glob($this->cacheDir.'/*.cache') ?: [], '损坏的缓存文件应被删除');
    }

    /**
     * 通配命名空间前缀：命中即还原（与 AllowedClassesResolver 的语义一致）。
     */
    public function testWildcardAllowedClassesRestoreWhitelistedClass(): void
    {
        $driver = new FileDriver([
            'dir' => $this->cacheDir,
            'allowed_classes' => ['kuiper\cache\stash\driver\FileDriverAllowedClasses*'],
        ]);

        $driver->storeData('key', ['obj' => new FileDriverAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');
        $this->assertIsArray($data);
        $this->assertInstanceOf(FileDriverAllowedClassesFixture::class, $data['data']['obj'] ?? null);
    }

    /**
     * map 写法（['Foo' => true]）取键名，与 RedisDriver 的归一化规则一致。
     */
    public function testMapStyleWhitelistUsesKeys(): void
    {
        $driver = new FileDriver([
            'dir' => $this->cacheDir,
            'allowed_classes' => [FileDriverAllowedClassesFixture::class => true],
        ]);

        $driver->storeData('key', ['obj' => new FileDriverAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');
        $this->assertIsArray($data);
        $this->assertInstanceOf(FileDriverAllowedClassesFixture::class, $data['data']['obj'] ?? null);
    }

    /**
     * 裸 "*" 是非法配置（等于放行一切类）：装配期即失败。
     */
    public function testBareWildcardOptionIsRejectedAtConstruction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('allowed_classes=true');

        new FileDriver(['dir' => $this->cacheDir, 'allowed_classes' => ['*']]);
    }

    /**
     * 默认保持 true：文件缓存用于缓存对象的既有行为不变。
     */
    public function testDefaultAllowsEveryClass(): void
    {
        $driver = $this->createDriver();

        $driver->storeData('key', ['obj' => new FileDriverAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');
        $this->assertIsArray($data);
        $this->assertInstanceOf(FileDriverAllowedClassesFixture::class, $data['data']['obj'] ?? null);
    }

    /**
     * 白名单内的宿主对象嵌套白名单外的对象：整条按 miss 处理并删除文件
     * （检测覆盖任意对象的属性，含 private 属性）。
     */
    public function testNestedIncompleteClassIsTreatedAsMissAndFileRemoved(): void
    {
        $driver = new FileDriver([
            'dir' => $this->cacheDir,
            'allowed_classes' => [FileDriverNestedHost::class],
        ]);

        $host = new FileDriverNestedHost(
            new FileDriverAllowedClassesFixture(),
            new FileDriverAllowedClassesFixture()
        );
        $driver->storeData('key', ['host' => $host], time() + 60);

        $data = $driver->getData('key');

        $this->assertSame([], $data, '嵌套的白名单外对象 → miss');
        $this->assertSame([], glob($this->cacheDir.'/*.cache') ?: [], '损坏的缓存文件应被删除');
    }

    /**
     * 反序列化时 __wakeup 抛异常：条目已损坏，按 miss 处理，不能让异常
     * 穿透到业务代码（与 RedisDriver / Ephemeral 的语义一致）。
     */
    public function testWakeupThrowingEntryIsTreatedAsMiss(): void
    {
        $driver = $this->createDriver();

        $driver->storeData('key', ['obj' => new FileDriverWakingFixture()], time() + 60);
        $this->assertCount(1, glob($this->cacheDir.'/*.cache') ?: []);

        $data = $driver->getData('key');

        $this->assertSame([], $data);
        $this->assertSame([], glob($this->cacheDir.'/*.cache') ?: [], '损坏的缓存文件应被删除');
    }

    /**
     * purge 遇到损坏文件（__wakeup 抛异常）时跳过该文件，不能让单个损坏
     * 文件打断整个过期清理。
     */
    public function testPurgeSkipsCorruptFiles(): void
    {
        $driver = $this->createDriver();

        $driver->storeData('expired', ['v' => 1], time() - 10);
        $driver->storeData('corrupt', ['obj' => new FileDriverWakingFixture()], time() + 60);
        $this->assertCount(2, glob($this->cacheDir.'/*.cache') ?: []);

        $this->assertTrue($driver->purge());

        // 过期文件被清理，损坏文件被跳过（不抛异常）
        $this->assertCount(1, glob($this->cacheDir.'/*.cache') ?: []);
    }
}
