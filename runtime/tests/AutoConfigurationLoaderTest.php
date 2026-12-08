<?php

declare(strict_types=1);

namespace kuiper\tests\runtime;

use kuiper\runtime\AutoConfigurationLoader;
use PHPUnit\Framework\TestCase;

/**
 * 自动装配清单聚合.
 *
 * 库包在 composer.json 的 extra.kuiper 里声明配置类，运行时从
 * installed.json 聚合，应用 container.php 可以不再手工维护清单.
 */
class AutoConfigurationLoaderTest extends TestCase
{
    public function testAggregateOrdersFrameworkFirstAndRootLast(): void
    {
        $aggregate = AutoConfigurationLoader::aggregate(
            ['configuration' => ['App\\Config\\MyConfiguration']],
            [
                ['name' => 'acme/greeting', 'extra' => ['kuiper' => ['configuration' => ['Acme\\GreetingConfiguration']]]],
                ['name' => 'kuiper/kuiper', 'extra' => ['kuiper' => ['configuration' => ['kuiper\\web\\WebConfiguration', 'kuiper\\cache\\CacheConfiguration']]]],
                ['name' => 'acme/another', 'extra' => ['kuiper' => ['configuration' => ['Acme\\AnotherConfiguration']]]],
            ]
        );

        // kuiper\ 前缀排最前（按声明序），第三方按包名字母序，根包声明排最后
        $this->assertSame([
            'kuiper\\web\\WebConfiguration',
            'kuiper\\cache\\CacheConfiguration',
            'Acme\\AnotherConfiguration',
            'Acme\\GreetingConfiguration',
            'App\\Config\\MyConfiguration',
        ], $aggregate['configuration']);
    }

    public function testAggregateDeduplicatesClassDeclaredByBothRootAndPackage(): void
    {
        // vendor 包与根包同时声明同一配置类时只应出现一次：此前根包声明
        // 单独收集，会在输出里重复，Runtime 对同一配置类 addConfiguration()
        // 两次、重复执行 getDefinitions() 副作用
        $aggregate = AutoConfigurationLoader::aggregate(
            ['configuration' => ['Acme\\Shared']],
            [
                ['name' => 'acme/lib', 'extra' => ['kuiper' => ['configuration' => ['Acme\\Shared']]]],
            ]
        );

        $this->assertSame(['Acme\\Shared'], $aggregate['configuration']);
    }

    public function testAggregateDeduplicatesAndNormalizesComponentScan(): void
    {
        $aggregate = AutoConfigurationLoader::aggregate(
            ['component-scan' => ['App\\Attributes']],
            [
                ['name' => 'a/one', 'extra' => ['kuiper' => ['configuration' => ['Acme\\One', 'Acme\\One']]]],
                ['name' => 'b/two', 'extra' => ['kuiper' => ['component-scan' => ['Acme\\Components\\']]]],
            ]
        );

        $this->assertSame(['Acme\\One'], $aggregate['configuration']);
        // 扫描命名空间统一补尾部反斜杠，按字母序去重
        $this->assertSame(['Acme\\Components\\', 'App\\Attributes\\'], $aggregate['component_scan']);
    }

    public function testAggregateIgnoresMalformedDeclarations(): void
    {
        $aggregate = AutoConfigurationLoader::aggregate(
            ['configuration' => ['', null, 42]],
            [
                ['name' => 'a/one', 'extra' => 'not-an-array'],
                ['name' => 'b/two', 'extra' => ['kuiper' => ['configuration' => 'Acme\\NotAList']]],
                ['name' => null],
                'not-a-package',
            ]
        );

        $this->assertSame(['configuration' => [], 'component_scan' => []], $aggregate);
    }

    public function testMergeExplicitRemovesDuplicatesAndAppendsExplicitLast(): void
    {
        $merged = AutoConfigurationLoader::mergeExplicit(
            ['kuiper\\cache\\CacheConfiguration', 'Acme\\Greeting', '\\App\\MyConfig'],
            ['App\\MyConfig', 'App\\Another']
        );

        // 显式声明的 App\MyConfig 从自动清单去除（避免重复注册），并排在最后
        $this->assertSame([
            'kuiper\\cache\\CacheConfiguration',
            'Acme\\Greeting',
            'App\\MyConfig',
            'App\\Another',
        ], $merged);
    }

    public function testLoadReadsComposerJsonAndInstalledJson(): void
    {
        $projectDir = $this->makeProjectDir(
            ['kuiper' => ['configuration' => ['App\\RootConfig']]],
            [
                ['name' => 'acme/greeting', 'extra' => ['kuiper' => ['configuration' => ['Acme\\Greeting']]]],
            ]
        );

        $aggregate = (new AutoConfigurationLoader())->load($projectDir);

        $this->assertSame(['Acme\\Greeting', 'App\\RootConfig'], $aggregate['configuration']);
    }

    public function testLoadResultIsCachedUntilInstalledJsonChanges(): void
    {
        $projectDir = $this->makeProjectDir([], [
            ['name' => 'acme/greeting', 'extra' => ['kuiper' => ['configuration' => ['Acme\\Greeting']]]],
        ]);
        $loader = new AutoConfigurationLoader();

        $this->assertSame(['Acme\\Greeting'], $loader->load($projectDir)['configuration']);

        // installed.json 未变化时走缓存
        $this->assertSame(['Acme\\Greeting'], $loader->load($projectDir)['configuration']);

        // installed.json 更新后缓存失效，读到新声明
        clearstatcache(true, $projectDir.'/vendor/composer/installed.json');
        file_put_contents(
            $projectDir.'/vendor/composer/installed.json',
            json_encode(['packages' => [
                ['name' => 'acme/greeting', 'extra' => ['kuiper' => ['configuration' => ['Acme\\Greeting', 'Acme\\New']]]],
            ]])
        );
        // 同一秒内 filemtime 分不出先后，把修改时间拨到未来以模拟"晚于缓存"的更新
        touch($projectDir.'/vendor/composer/installed.json', time() + 10);
        clearstatcache(true, $projectDir.'/vendor/composer/installed.json');

        $this->assertSame(['Acme\\Greeting', 'Acme\\New'], $loader->load($projectDir)['configuration']);
    }

    public function testLoadCanBeDisabledByEnvironmentVariable(): void
    {
        $projectDir = $this->makeProjectDir([], [
            ['name' => 'acme/greeting', 'extra' => ['kuiper' => ['configuration' => ['Acme\\Greeting']]]],
        ]);

        putenv('AUTO_CONFIGURATION_ENABLED=false');
        try {
            $aggregate = (new AutoConfigurationLoader())->load($projectDir);

            $this->assertSame(['configuration' => [], 'component_scan' => []], $aggregate);
        } finally {
            putenv('AUTO_CONFIGURATION_ENABLED');
        }
    }

    public function testLoadCanBeDisabledByDotEnvStyleEnvironmentVariable(): void
    {
        // .env 里的值只会进 $_ENV / $_SERVER（Symfony Dotenv 不写 putenv），
        // 用 getenv() 读不到，这里要跟框架其它地方一样用 env()
        $projectDir = $this->makeProjectDir([], [
            ['name' => 'acme/greeting', 'extra' => ['kuiper' => ['configuration' => ['Acme\\Greeting']]]],
        ]);

        $_ENV['AUTO_CONFIGURATION_ENABLED'] = 'false';
        try {
            $aggregate = (new AutoConfigurationLoader())->load($projectDir);

            $this->assertSame(['configuration' => [], 'component_scan' => []], $aggregate);
        } finally {
            unset($_ENV['AUTO_CONFIGURATION_ENABLED']);
        }
    }

    public function testLoadCanBeDisabledByServerEnvironmentVariable(): void
    {
        $projectDir = $this->makeProjectDir([], [
            ['name' => 'acme/greeting', 'extra' => ['kuiper' => ['configuration' => ['Acme\\Greeting']]]],
        ]);

        $_SERVER['AUTO_CONFIGURATION_ENABLED'] = '0';
        try {
            $aggregate = (new AutoConfigurationLoader())->load($projectDir);

            $this->assertSame(['configuration' => [], 'component_scan' => []], $aggregate);
        } finally {
            unset($_SERVER['AUTO_CONFIGURATION_ENABLED']);
        }
    }

    public function testLoadIsNotDisabledByATrueEnvironmentVariable(): void
    {
        $projectDir = $this->makeProjectDir([], [
            ['name' => 'acme/greeting', 'extra' => ['kuiper' => ['configuration' => ['Acme\\Greeting']]]],
        ]);

        $_ENV['AUTO_CONFIGURATION_ENABLED'] = 'true';
        try {
            $aggregate = (new AutoConfigurationLoader())->load($projectDir);

            $this->assertSame(['Acme\\Greeting'], $aggregate['configuration']);
        } finally {
            unset($_ENV['AUTO_CONFIGURATION_ENABLED']);
            @unlink($this->cacheFile($projectDir));
        }
    }

    public function testLoadFallsBackToRecomputeWhenCacheFileIsBroken(): void
    {
        // 并发冷启动可能读到写了一半的缓存文件，
        // 这时不能抛 Parse Error，而要当作没有缓存重新聚合
        $projectDir = $this->makeProjectDir([], [
            ['name' => 'acme/greeting', 'extra' => ['kuiper' => ['configuration' => ['Acme\\Greeting']]]],
        ]);
        $cacheFile = $this->cacheFile($projectDir);
        @mkdir(dirname($cacheFile), 0700, true);
        // 半截 JSON（并发写入残留 / 被截断），json_decode 失败后应重新聚合
        file_put_contents($cacheFile, '{"configuration": ["Acme\\Gri');

        try {
            $aggregate = (new AutoConfigurationLoader())->load($projectDir);

            $this->assertSame(['Acme\\Greeting'], $aggregate['configuration']);
        } finally {
            @unlink($cacheFile);
        }
    }

    public function testCacheFileIsWrittenAtomically(): void
    {
        $projectDir = $this->makeProjectDir([], [
            ['name' => 'acme/greeting', 'extra' => ['kuiper' => ['configuration' => ['Acme\\Greeting']]]],
        ]);
        $cacheFile = $this->cacheFile($projectDir);

        try {
            (new AutoConfigurationLoader())->load($projectDir);

            $this->assertFileExists($cacheFile);
            // 临时文件已经 rename 掉，不应残留（旧命名与新命名两种后缀都查）
            $this->assertSame([], array_merge(
                glob($cacheFile.'.*.tmp') ?: [],
                glob($cacheFile.'.tmp.*') ?: []
            ));
            $this->assertSame(0600, fileperms($cacheFile) & 0777);
            $this->assertSame(0700, fileperms(dirname($cacheFile)) & 0777);
            /** @var mixed $cached */
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            $this->assertIsArray($cached);
            $this->assertSame(['Acme\\Greeting'], $cached['configuration']);
        } finally {
            @unlink($cacheFile);
        }
    }

    public function testTemporaryFilePathIsUniquePerWrite(): void
    {
        // 单进程内模拟多线程：同进程各线程 getmypid() 相同，裸 pid 命名下所有
        // 写入的临时路径完全相同；连续生成 64 个临时路径模拟 64 个并发写入
        $cacheFile = sys_get_temp_dir().'/kuiper-auto-config-tmp-'.getmypid().'-'.mt_rand().'.json';
        $tempFile = new \ReflectionMethod(AutoConfigurationLoader::class, 'tempFile');

        $paths = [];
        for ($i = 0; $i < 64; ++$i) {
            $paths[] = $tempFile->invoke(null, $cacheFile);
        }

        $this->assertCount(64, array_unique($paths));
        foreach ($paths as $path) {
            $this->assertStringStartsWith($cacheFile.'.tmp.'.getmypid().'-', $path);
            // 旧命名（裸 getmypid()）在同进程内恒定，不能再被用作临时路径
            $this->assertNotSame($cacheFile.'.'.getmypid().'.tmp', $path);
            $this->assertFileDoesNotExist($path);
        }
    }

    public function testConcurrentWritesDoNotShareTemporaryFile(): void
    {
        // 单进程内模拟两个线程交错：线程 A 已写好临时文件、尚未 rename，
        // 线程 B 紧接着完整写一次缓存。两者临时路径必须不同——旧命名下
        // B 的写入会截断 A 写到一半的内容
        $projectDir = $this->makeProjectDir([], [
            ['name' => 'acme/greeting', 'extra' => ['kuiper' => ['configuration' => ['Acme\\Greeting']]]],
        ]);
        $cacheFile = $this->cacheFile($projectDir);
        @mkdir(dirname($cacheFile), 0700, true);

        $tempFile = new \ReflectionMethod(AutoConfigurationLoader::class, 'tempFile');
        $writeCache = new \ReflectionMethod(AutoConfigurationLoader::class, 'writeCache');
        $inFlight = $tempFile->invoke(null, $cacheFile);
        $halfWritten = '{"project": "thread-a-half-writ';
        file_put_contents($inFlight, $halfWritten);

        try {
            $writeCache->invoke(
                new AutoConfigurationLoader(),
                $cacheFile,
                ['configuration' => ['Acme\\Greeting'], 'component_scan' => []],
                'project-hash-b'
            );

            // 线程 B 的写入不碰线程 A 的临时文件
            $this->assertFileExists($inFlight);
            $this->assertSame($halfWritten, file_get_contents($inFlight));
            // 线程 B 自己的临时文件已 rename 成缓存文件，目录里只剩 A 那份
            $this->assertSame([$inFlight], glob($cacheFile.'.tmp.*') ?: []);
            /** @var mixed $cached */
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            $this->assertIsArray($cached);
            $this->assertSame('project-hash-b', $cached['project']);
            $this->assertSame(['Acme\\Greeting'], $cached['configuration']);
        } finally {
            @unlink($inFlight);
            @unlink($cacheFile);
            @rmdir(dirname($cacheFile));
            $this->removeProjectDir($projectDir);
        }
    }

    public function testLoadReturnsEmptyWithoutComposerJson(): void
    {
        $dir = sys_get_temp_dir().'/kuiper-auto-config-test-'.getmypid().'-'.mt_rand();
        mkdir($dir, 0777, true);

        try {
            $aggregate = (new AutoConfigurationLoader())->load($dir);

            $this->assertSame(['configuration' => [], 'component_scan' => []], $aggregate);
        } finally {
            @unlink($dir.'/composer.json');
            @unlink($dir.'/vendor/composer/installed.json');
            @rmdir($dir.'/vendor/composer');
            @rmdir($dir.'/vendor');
            @rmdir($dir);
        }
    }

    /**
     * 项目目录不可写时（如只读镜像里部署）缓存目录写死 <projectDir>/cache 会
     * 静默失效：每次启动都重新聚合。必须回退到 uid 隔离的系统临时目录.
     */
    public function testLoadFallsBackToTempDirWhenProjectCacheDirIsNotWritable(): void
    {
        $projectDir = $this->makeProjectDir([], [
            ['name' => 'acme/greeting', 'extra' => ['kuiper' => ['configuration' => ['Acme\\Greeting']]]],
        ]);
        // 用同名文件占位：mkdir 必然失败，模拟项目目录不可写
        file_put_contents($projectDir.'/cache', 'not a directory');

        $fallbackFile = $this->fallbackCacheFile($projectDir);

        try {
            $aggregate = (new AutoConfigurationLoader())->load($projectDir);

            $this->assertSame(['Acme\\Greeting'], $aggregate['configuration']);
            $this->assertFileExists($fallbackFile, '项目目录不可写时缓存必须回退到临时目录');
            /** @var mixed $cached */
            $cached = json_decode((string) file_get_contents($fallbackFile), true);
            $this->assertIsArray($cached);
            $this->assertSame(['Acme\\Greeting'], $cached['configuration']);
        } finally {
            @unlink($projectDir.'/cache');
            @unlink($fallbackFile);
            @unlink($projectDir.'/composer.json');
            @unlink($projectDir.'/vendor/composer/installed.json');
            @rmdir($projectDir.'/vendor/composer');
            @rmdir($projectDir.'/vendor');
            @rmdir($projectDir);
        }
    }

    /**
     * 回退目录按 uid 共享：同一 uid 下的第二个应用不能读到第一个应用的
     * 配置类清单与组件扫描命名空间（否则加载错配置或启动报 Class not found）.
     */
    public function testFallbackCacheIsIsolatedPerProject(): void
    {
        $dirA = $this->makeProjectDir([], [
            ['name' => 'acme/a', 'extra' => ['kuiper' => ['configuration' => ['Acme\\ConfigA'], 'component-scan' => ['Acme\\A']]]],
        ]);
        $dirB = $this->makeProjectDir([], [
            ['name' => 'acme/b', 'extra' => ['kuiper' => ['configuration' => ['Acme\\ConfigB'], 'component-scan' => ['Acme\\B']]]],
        ]);
        // 两个项目目录都不可写 → 都走回退目录
        file_put_contents($dirA.'/cache', 'not a directory');
        file_put_contents($dirB.'/cache', 'not a directory');

        $loader = new AutoConfigurationLoader();

        try {
            $first = $loader->load($dirA);
            // B 的 composer.json 比 A 写入的缓存更旧：只比 mtime 的失效判断
            // 会让 B 直接命中 A 的缓存
            $second = $loader->load($dirB);

            $this->assertSame(['Acme\\ConfigA'], $first['configuration']);
            $this->assertSame(['Acme\\A\\'], $first['component_scan']);
            $this->assertSame(['Acme\\ConfigB'], $second['configuration']);
            $this->assertSame(['Acme\\B\\'], $second['component_scan']);
            // 两个项目的回退缓存文件必须不同
            $this->assertNotSame($this->fallbackCacheFile($dirA), $this->fallbackCacheFile($dirB));
        } finally {
            @unlink($dirA.'/cache');
            @unlink($dirB.'/cache');
            @unlink($this->fallbackCacheFile($dirA));
            @unlink($this->fallbackCacheFile($dirB));
            $this->removeProjectDir($dirA);
            $this->removeProjectDir($dirB);
        }
    }

    /**
     * 回退缓存的内容里带项目哈希：读到不匹配的缓存一律按未命中处理.
     */
    public function testFallbackCacheWithForeignProjectHashIsTreatedAsMiss(): void
    {
        $projectDir = $this->makeProjectDir([], [
            ['name' => 'acme/greeting', 'extra' => ['kuiper' => ['configuration' => ['Acme\\Greeting']]]],
        ]);
        file_put_contents($projectDir.'/cache', 'not a directory');

        $fallbackFile = $this->fallbackCacheFile($projectDir);
        @mkdir(dirname($fallbackFile), 0700, true);
        // 别的项目的缓存内容（项目哈希不匹配）
        file_put_contents($fallbackFile, json_encode([
            'project' => md5('/some/other/project'),
            'configuration' => ['Other\\Config'],
            'component_scan' => ['Other\\'],
        ]));

        try {
            $aggregate = (new AutoConfigurationLoader())->load($projectDir);

            $this->assertSame(['Acme\\Greeting'], $aggregate['configuration']);
        } finally {
            @unlink($projectDir.'/cache');
            @unlink($fallbackFile);
            $this->removeProjectDir($projectDir);
        }
    }

    /**
     * 已存在的项目 cache 目录可能是有意共享的（0755/0775）：加载时不得
     * 把权限收紧到 0700，否则 fpm/cli 双用户部署立即不可访问.
     */
    public function testExistingSharedCacheDirPermissionsAreNotTightened(): void
    {
        $projectDir = $this->makeProjectDir([], [
            ['name' => 'acme/greeting', 'extra' => ['kuiper' => ['configuration' => ['Acme\\Greeting']]]],
        ]);
        @mkdir($projectDir.'/cache', 0755, true);
        @chmod($projectDir.'/cache', 0755);

        try {
            (new AutoConfigurationLoader())->load($projectDir);

            clearstatcache(true, $projectDir.'/cache');
            $this->assertSame(0755, fileperms($projectDir.'/cache') & 0777);
        } finally {
            @unlink($this->cacheFile($projectDir));
            @rmdir($projectDir.'/cache');
            $this->removeProjectDir($projectDir);
        }
    }

    /**
     * 新建的缓存目录仍然收紧到 0700（仅属主可访问）.
     */
    public function testNewCacheDirIsCreatedWithRestrictivePermissions(): void
    {
        $projectDir = $this->makeProjectDir([], [
            ['name' => 'acme/greeting', 'extra' => ['kuiper' => ['configuration' => ['Acme\\Greeting']]]],
        ]);

        try {
            (new AutoConfigurationLoader())->load($projectDir);

            clearstatcache(true, $projectDir.'/cache');
            $this->assertSame(0700, fileperms($projectDir.'/cache') & 0777);
        } finally {
            @unlink($this->cacheFile($projectDir));
            @rmdir($projectDir.'/cache');
            $this->removeProjectDir($projectDir);
        }
    }

    private function makeProjectDir(array $composerExtra, array $packages): string
    {
        $dir = sys_get_temp_dir().'/kuiper-auto-config-test-'.getmypid().'-'.mt_rand();
        mkdir($dir.'/vendor/composer', 0777, true);

        file_put_contents($dir.'/composer.json', json_encode([
            'name' => 'app/test',
            'extra' => $composerExtra,
        ]));
        file_put_contents($dir.'/vendor/composer/installed.json', json_encode(['packages' => $packages]));

        return $dir;
    }

    private function cacheFile(string $projectDir): string
    {
        return $projectDir.'/cache/kuiper-auto-configuration.json';
    }

    /**
     * 回退缓存文件路径：uid 隔离的临时目录 + 项目哈希隔离的文件名.
     */
    private function fallbackCacheFile(string $projectDir): string
    {
        $uid = \function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        $uid = \is_int($uid) && $uid > 0 ? (string) $uid : 'anon';

        return sys_get_temp_dir().'/kuiper-autoconfig-'.$uid.'/kuiper-auto-configuration.json.'.md5($projectDir);
    }

    private function removeProjectDir(string $projectDir): void
    {
        @unlink($projectDir.'/composer.json');
        @unlink($projectDir.'/vendor/composer/installed.json');
        @rmdir($projectDir.'/vendor/composer');
        @rmdir($projectDir.'/vendor');
        @rmdir($projectDir);
    }
}
