<?php

declare(strict_types=1);

namespace kuiper\cache;

use kuiper\cache\stash\driver\FileDriver;
use kuiper\helper\Config;
use PHPUnit\Framework\TestCase;

class CacheConfigurationTest extends TestCase
{
    private const ENV_NAMES = [
        'CACHE_IMPLEMENTATION',
        'CACHE_REDIS_ENABLED',
        'CACHE_FILE_ENABLED',
        'CACHE_MEMORY_ENABLED',
    ];

    /**
     * @var array<string, string|null>
     */
    private array $envBackup = [];

    protected function setUp(): void
    {
        foreach (self::ENV_NAMES as $name) {
            $this->envBackup[$name] = $_ENV[$name] ?? null;
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            unset($_ENV[$name], $_SERVER[$name]);
            if (null !== $value) {
                $_ENV[$name] = $value;
            }
        }
    }

    public function testRedisDriverDisabledByDefault(): void
    {
        $config = $this->createConfig();

        self::assertNull($config->get('application.cache.redis'));
        self::assertFalse($config->get('application.cache.file.enabled'));
        self::assertFalse($config->get('application.cache.memory.enabled'));
    }

    public function testRedisDriverEnabledByEnv(): void
    {
        $_ENV['CACHE_REDIS_ENABLED'] = 'true';

        self::assertSame([], $this->createConfig()->get('application.cache.redis'));
    }

    public function testImplementationShorthandEnablesDrivers(): void
    {
        $_ENV['CACHE_IMPLEMENTATION'] = 'file,redis';

        $config = $this->createConfig();

        self::assertTrue($config->get('application.cache.file.enabled'));
        self::assertSame([], $config->get('application.cache.redis'));
        self::assertFalse($config->get('application.cache.memory.enabled'));
    }

    /**
     * FileDriver 兜底目录必须按 uid 隔离（与 FileDriver 自身默认值一致），
     * 不能回落到无隔离的 /tmp/kuiper-cache.
     */
    public function testStashFileDriverFallbackDirIsUidIsolated(): void
    {
        $configuration = new CacheConfiguration();
        $driver = $configuration->stashFileDriver(null);

        $reflection = new \ReflectionProperty(FileDriver::class, 'cacheDir');
        $reflection->setAccessible(true);
        $dir = $reflection->getValue($driver);
        self::assertIsString($dir);
        self::assertSame(
            sys_get_temp_dir().'/kuiper-cache-'.(getmyuid() ?: 'anon'),
            $dir
        );
    }

    private function createConfig(): Config
    {
        $config = Config::create();
        $configuration = new CacheConfiguration();
        $configuration->setConfig($config);
        $configuration->getDefinitions();

        return $config;
    }
}
