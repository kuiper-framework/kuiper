<?php

declare(strict_types=1);

namespace kuiper\cache;

use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Composite;
use kuiper\cache\stash\driver\Ephemeral;
use kuiper\cache\stash\driver\FileDriver;
use kuiper\cache\stash\driver\RedisDriver;
use kuiper\cache\support\FakeRedis;
use kuiper\cache\support\RecordingLogger;
use kuiper\helper\Config;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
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

        self::assertSame(['enabled' => true], $this->createConfig()->get('application.cache.redis'));
    }

    public function testImplementationShorthandEnablesDrivers(): void
    {
        $_ENV['CACHE_IMPLEMENTATION'] = 'file,redis';

        $config = $this->createConfig();

        self::assertTrue($config->get('application.cache.file.enabled'));
        self::assertTrue($config->get('application.cache.redis.enabled'));
        self::assertFalse($config->get('application.cache.memory.enabled'));
    }

    /**
     * 显式配置 application.cache.redis 节点不能让 CACHE_REDIS_ENABLED=false 失效.
     *
     * mergeWhenAbsent 只在节点缺失时写默认值：用户一旦显式配置了 redis 节点
     * （例如 allowed_classes 白名单），环境变量关闭开关就被跳过，Redis L3
     * 驱动仍被挂载——与「显式关闭」的意图相反.
     */
    public function testExplicitRedisNodeDoesNotDefeatCacheRedisEnabledFalse(): void
    {
        $_ENV['CACHE_REDIS_ENABLED'] = 'false';

        $config = $this->createConfig([
            'redis' => ['allowed_classes' => ['App\Dto\*']],
        ]);

        $redis = $config->get('application.cache.redis');
        self::assertIsArray($redis);
        self::assertFalse($redis['enabled'], 'CACHE_REDIS_ENABLED=false 必须关闭挂载');
        self::assertSame(['App\Dto\*'], $redis['allowed_classes'], '显式子键必须保留');
    }

    /**
     * 环境变量未设置时，显式配置 redis 节点的旧行为不变（节点存在即挂载）.
     */
    public function testExplicitRedisNodeStillMountsWhenEnvIsNotSet(): void
    {
        $config = $this->createConfig([
            'redis' => ['allowed_classes' => ['App\Dto\*']],
        ]);

        $redis = $config->get('application.cache.redis');
        self::assertIsArray($redis);
        self::assertTrue($redis['enabled'], '环境变量未设置时保持旧语义：显式节点即挂载');
        self::assertSame(['App\Dto\*'], $redis['allowed_classes']);
    }

    /**
     * 显式 enabled=false 是最明确的关闭意图，压过 CACHE_REDIS_ENABLED=true.
     */
    public function testExplicitRedisEnabledFalseBeatsEnvTrue(): void
    {
        $_ENV['CACHE_REDIS_ENABLED'] = 'true';

        $config = $this->createConfig([
            'redis' => ['enabled' => false],
        ]);

        self::assertFalse($config->get('application.cache.redis.enabled'));
    }

    /**
     * enabled=false 时不挂载 Redis 驱动（cacheItemPool 装配层）.
     */
    public function testCacheItemPoolDoesNotMountRedisDriverWhenDisabled(): void
    {
        $container = new class(['application.cache' => ['memory' => ['enabled' => false], 'file' => ['enabled' => false], 'redis' => ['enabled' => false]]]) implements ContainerInterface {
            /**
             * @param array<string, mixed> $values
             */
            public function __construct(
                private readonly array $values,
            ) {
            }

            public function get(string $id): mixed
            {
                if ('application.cache' === $id) {
                    return $this->values['application.cache'];
                }
                if (\Redis::class === $id) {
                    throw new class("Redis bean must not be resolved") extends \Exception implements \Psr\Container\NotFoundExceptionInterface {};
                }
                if (Ephemeral::class === $id) {
                    // drivers 为空时的兜底驱动（无 Redis 挂载的容器需要它能解析）
                    return new Ephemeral();
                }

                throw new class("Unknown id $id") extends \Exception implements \Psr\Container\NotFoundExceptionInterface {};
            }

            public function has(string $id): bool
            {
                return 'application.cache' === $id;
            }
        };

        $configuration = new CacheConfiguration();
        $pool = $configuration->cacheItemPool($container);

        $reflection = new \ReflectionProperty(CacheItemPool::class, 'driver');
        $reflection->setAccessible(true);
        $composite = $reflection->getValue($pool);
        self::assertInstanceOf(Composite::class, $composite);

        $driversProperty = new \ReflectionProperty(Composite::class, 'drivers');
        $driversProperty->setAccessible(true);
        /** @var array<int, object> $drivers */
        $drivers = $driversProperty->getValue($composite);
        foreach ($drivers as $driver) {
            self::assertNotInstanceOf(RedisDriver::class, $driver, 'enabled=false 时不得挂载 Redis 驱动');
        }
    }

    /**
     * FileDriver 兜底目录必须按 uid 隔离（与 FileDriver 自身默认值一致），
     * 不能回落到无隔离的 /tmp/kuiper-cache.
     *
     * 默认目录被他人预创建（软链或异属目录）时，FileDriver 会拒绝使用并抛
     * 异常——此时从异常消息校验兜底路径本身仍是按 uid 隔离的。
     */
    public function testStashFileDriverFallbackDirIsUidIsolated(): void
    {
        $expected = sys_get_temp_dir().'/kuiper-cache-'.(getmyuid() ?: 'anon');
        self::assertSame($expected, FileDriver::defaultDir());

        $configuration = new CacheConfiguration();
        try {
            $driver = $configuration->stashFileDriver(null);
        } catch (\RuntimeException $e) {
            self::assertStringContainsString($expected, $e->getMessage());

            return;
        }

        $reflection = new \ReflectionProperty(FileDriver::class, 'cacheDir');
        $reflection->setAccessible(true);
        $dir = $reflection->getValue($driver);
        self::assertIsString($dir);
        self::assertSame($expected, $dir);
    }

    /**
     * Composite / RedisDriver 是 LoggerAwareInterface：装配时必须注入 logger，
     * 否则读失败、__PHP_Incomplete_Class 降级等告警永远不会出现.
     *
     * 需要 FakeRedis（继承 \Redis）：无 redis 扩展时 skip（TODO #59）。
     */
    #[RequiresPhpExtension('redis')]
    public function testCacheItemPoolInjectsLoggerIntoDrivers(): void
    {
        $logger = new RecordingLogger();
        $redis = new FakeRedis();
        $container = new class(['application.cache' => ['memory' => ['enabled' => false], 'file' => ['enabled' => false], 'redis' => []]], $redis, $logger) implements ContainerInterface {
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
     * @param object       $object
     * @param class-string $scope
     */
    private static function readLogger(object $object, string $scope): mixed
    {
        $reader = \Closure::bind(static fn ($obj) => $obj->logger, null, $scope);
        self::assertInstanceOf(\Closure::class, $reader);

        return $reader($object);
    }

    /**
     * CACHE_LIFETIME 未设（或 0）时，池不覆盖默认 TTL，
     * 回落 CacheItemPool::DEFAULT_TTL = 300 秒（非永久）.
     */
    #[RequiresPhpExtension('redis')]
    public function testCacheItemPoolFallsBackToDefaultTtlWhenLifetimeUnset(): void
    {
        $pool = $this->buildPool([
            'memory' => ['enabled' => false],
            'file' => ['enabled' => false],
            'redis' => null,
        ]);

        self::assertSame(CacheItemPool::DEFAULT_TTL, $pool->getDefaultTtl());
        self::assertSame(300, $pool->getDefaultTtl());
    }

    /**
     * CACHE_LIFETIME > 0 时写入 setDefaultTtl，PSR-16 set() 不传 TTL 时生效.
     */
    #[RequiresPhpExtension('redis')]
    public function testCacheItemPoolAppliesConfiguredLifetime(): void
    {
        $pool = $this->buildPool([
            'lifetime' => 3600,
            'memory' => ['enabled' => false],
            'file' => ['enabled' => false],
            'redis' => null,
        ]);

        self::assertSame(3600, $pool->getDefaultTtl());
    }

    /**
     * CACHE_IMPLEMENTATION 简写（memory,file,redis）按固定顺序
     * memory → file → redis 组装 Composite 驱动链.
     */
    #[RequiresPhpExtension('redis')]
    public function testImplementationShorthandAssemblesDriversInMemoryFileRedisOrder(): void
    {
        $pool = $this->buildPool([
            'memory' => ['enabled' => true],
            'file' => ['enabled' => true],
            'redis' => [],
        ]);

        $drivers = self::compositeDrivers($pool);
        self::assertCount(3, $drivers);
        self::assertInstanceOf(Ephemeral::class, $drivers[0]);
        self::assertInstanceOf(FileDriver::class, $drivers[1]);
        self::assertInstanceOf(RedisDriver::class, $drivers[2]);
    }

    /**
     * 只启用部分驱动时按剩余顺序组链（如 memory,redis：L1 → L3）.
     */
    #[RequiresPhpExtension('redis')]
    public function testImplementationShorthandKeepsOrderForPartialDrivers(): void
    {
        $pool = $this->buildPool([
            'memory' => ['enabled' => true],
            'file' => ['enabled' => false],
            'redis' => [],
        ]);

        $drivers = self::compositeDrivers($pool);
        self::assertCount(2, $drivers);
        self::assertInstanceOf(Ephemeral::class, $drivers[0]);
        self::assertInstanceOf(RedisDriver::class, $drivers[1]);
    }

    /**
     * memory.lifetime > 0 时原样换算为 Ephemeral 的 maxLifetime（无倍数）；
     * lifetime = 0（默认）时不截断.
     */
    public function testMemoryLifetimeMapsToMaxLifetimeWithoutScaling(): void
    {
        $configuration = new CacheConfiguration();
        $driver = $configuration->stashEphemeralDriver(['lifetime' => 60]);
        self::assertSame(60, self::readEphemeralMaxLifetime($driver));

        $driver = $configuration->stashEphemeralDriver(['lifetime' => 0]);
        self::assertSame(0, self::readEphemeralMaxLifetime($driver));

        $driver = $configuration->stashEphemeralDriver([]);
        self::assertSame(0, self::readEphemeralMaxLifetime($driver));
    }

    /**
     * 装配层的键（enabled / lifetime）不是驱动选项：Ephemeral 对未知选项
     * 显式抛异常，装配层必须先摘掉这两个键，否则 L1 层无法装配。
     */
    public function testStashEphemeralDriverIgnoresAssemblyOnlyKeys(): void
    {
        $configuration = new CacheConfiguration();
        $driver = $configuration->stashEphemeralDriver([
            'enabled' => true,
            'lifetime' => 60,
            'max_items' => 100,
            'serialize' => false,
        ]);

        self::assertSame(60, self::readEphemeralMaxLifetime($driver));
    }

    /**
     * 构建一个最小的容器替身并装配 cacheItemPool Bean.
     *
     * @param array<string, mixed> $cacheOptions application.cache 配置
     */
    private function buildPool(array $cacheOptions): CacheItemPoolInterface
    {
        $logger = new RecordingLogger();
        $redis = new FakeRedis();
        $container = new class(['application.cache' => $cacheOptions], $redis, $logger) implements ContainerInterface {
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
                    Ephemeral::class => new Ephemeral(),
                    FileDriver::class => new FileDriver(['dir' => sys_get_temp_dir().'/kuiper-cache-test-'.getmypid()]),
                    default => throw new class("Unknown id $id") extends \Exception implements \Psr\Container\NotFoundExceptionInterface {},
                };
            }

            public function has(string $id): bool
            {
                return isset($this->values[$id]) || \in_array($id, [\Redis::class, LoggerInterface::class, Ephemeral::class, FileDriver::class], true);
            }
        };

        $configuration = new CacheConfiguration();
        $pool = $configuration->cacheItemPool($container);
        self::assertInstanceOf(CacheItemPoolInterface::class, $pool);

        return $pool;
    }

    /**
     * @return array<int, object>
     */
    private static function compositeDrivers(CacheItemPoolInterface $pool): array
    {
        $reflection = new \ReflectionProperty(CacheItemPool::class, 'driver');
        $reflection->setAccessible(true);
        $composite = $reflection->getValue($pool);
        self::assertInstanceOf(Composite::class, $composite);

        $driversProperty = new \ReflectionProperty(Composite::class, 'drivers');
        $driversProperty->setAccessible(true);

        return $driversProperty->getValue($composite);
    }

    private static function readEphemeralMaxLifetime(Ephemeral $driver): int
    {
        $reader = \Closure::bind(static fn (Ephemeral $d): int => $d->maxLifetimeSeconds, null, Ephemeral::class);
        self::assertInstanceOf(\Closure::class, $reader);

        return $reader($driver);
    }

    /**
     * @param array<string, mixed> $cache application.cache 的用户配置
     */
    private function createConfig(array $cache = []): Config
    {
        $config = Config::create(['application' => ['cache' => $cache]]);
        $configuration = new CacheConfiguration();
        $configuration->setConfig($config);
        $configuration->getDefinitions();

        return $config;
    }
}
