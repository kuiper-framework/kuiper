<?php

declare(strict_types=1);

namespace kuiper\cache;

use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Composite;
use kuiper\cache\stash\driver\FileDriver;
use kuiper\cache\stash\driver\RedisDriver;
use kuiper\cache\support\FakeRedis;
use kuiper\cache\support\RecordingLogger;
use kuiper\helper\Config;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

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

    /**
     * Composite / RedisDriver 是 LoggerAwareInterface：装配时必须注入 logger，
     * 否则读失败、__PHP_Incomplete_Class 降级等告警永远不会出现.
     */
    public function testCacheItemPoolInjectsLoggerIntoDrivers(): void
    {
        $logger = new RecordingLogger();
        $redis = new FakeRedis();
        $container = new class([
            'application.cache' => [
                'memory' => ['enabled' => false],
                'file' => ['enabled' => false],
                'redis' => [],
            ],
        ], $redis, $logger) implements ContainerInterface {
            /**
             * @param array<string, mixed> $values
             */
            public function __construct(
                private readonly array $values,
                private readonly FakeRedis $redis,
                private readonly RecordingLogger $logger,
            ) {
            }

            public function get(string $id): mixed
            {
                return match ($id) {
                    'application.cache' => $this->values['application.cache'],
                    \Redis::class => $this->redis,
                    LoggerInterface::class => $this->logger,
                    default => throw new class("Unknown id $id") extends \Exception implements \Psr\Container\NotFoundExceptionInterface {},
                };
            }

            public function has(string $id): bool
            {
                return isset($this->values[$id]) || \Redis::class === $id || LoggerInterface::class === $id;
            }
        };

        $configuration = new CacheConfiguration();
        $pool = $configuration->cacheItemPool($container);

        self::assertInstanceOf(CacheItemPoolInterface::class, $pool);
        $reflection = new \ReflectionProperty(CacheItemPool::class, 'driver');
        $reflection->setAccessible(true);
        $composite = $reflection->getValue($pool);
        self::assertInstanceOf(Composite::class, $composite);

        self::assertSame($logger, self::readLogger($composite, Composite::class));

        $driversProperty = new \ReflectionProperty(Composite::class, 'drivers');
        $driversProperty->setAccessible(true);
        /** @var array<int, object> $drivers */
        $drivers = $driversProperty->getValue($composite);
        $redisDriver = null;
        foreach ($drivers as $driver) {
            if ($driver instanceof RedisDriver) {
                $redisDriver = $driver;
            }
        }
        self::assertNotNull($redisDriver);
        self::assertSame($logger, self::readLogger($redisDriver, RedisDriver::class));
    }

    /**
     * 读取 LoggerAwareTrait 注入的 logger（属性为 protected）.
     *
     * @param object        $object
     * @param class-string  $scope
     */
    private static function readLogger(object $object, string $scope): mixed
    {
        $reader = \Closure::bind(static fn ($obj) => $obj->logger, null, $scope);
        self::assertInstanceOf(\Closure::class, $reader);

        return $reader($object);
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
