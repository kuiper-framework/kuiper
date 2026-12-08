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

namespace kuiper\cache;

use Composer\Autoload\ClassLoader;
use kuiper\cache\attribute\Cacheable;
use kuiper\cache\fixture\cacheable\CacheableDto;
use kuiper\cache\fixture\cacheable\CacheableNestedDto;
use kuiper\cache\fixture\cacheable\PlainDto;
use kuiper\cache\fixture\cacheable\PlainInnerDto;
use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Composite;
use kuiper\cache\stash\driver\Ephemeral;
use kuiper\cache\stash\driver\RedisDriver;
use kuiper\cache\support\FakeRedis;
use kuiper\cache\support\RecordingLogger;
use kuiper\di\ComponentCollection;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\reflection\analysis\ClassMetadata;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * #[Cacheable] 属性 → ComponentScanner 收集 → RedisDriver 白名单 的
 * 端到端与合并语义用例.
 *
 * 标注类由 ComponentScanner 通过 component_scan 命名空间的 AST 分析
 * 发现（ClassMetadata 携带属性元数据），不依赖 PHP 8.6 的运行时反射
 * 差异；本套用例在 8.2 / 8.4 双版本下均需通过.
 *
 * 全部用例经 buildScannedPool / buildUnitPool 走 FakeRedis（继承 \Redis），
 * 无 redis 扩展时整类 skip（无扩展形态必须绿，TODO #59）。
 */
#[RequiresPhpExtension('redis')]
class CacheableAttributeTest extends TestCase
{
    private const FIXTURE_NS = 'kuiper\cache\fixture\cacheable';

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
        // ComponentCollection 是进程级单例：build() 会覆盖全局实例，
        // 测试前后清空避免 fixture 组件泄漏到其它用例
        ComponentCollection::clearInstance();
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            unset($_ENV[$name], $_SERVER[$name]);
            if (null !== $value) {
                $_ENV[$name] = $value;
            }
        }
        ComponentCollection::clearInstance();
    }

    // ===== 端到端：ContainerBuilder + componentScan → cacheItemPool =====

    public function testCacheableDtoIsReadableAfterRoundTrip(): void
    {
        $logger = new RecordingLogger();
        $pool = $this->buildScannedPool(logger: $logger);

        $this->save($pool, 'cacheable-dto', new CacheableDto('c-9', 'roundtrip'));
        $item = $pool->getItem('cacheable-dto');

        self::assertTrue($item->isHit(), '标注 #[Cacheable] 的类必须在扫描后进入白名单');
        $dto = $item->get();
        self::assertInstanceOf(CacheableDto::class, $dto);
        self::assertSame('c-9', $dto->id);
        self::assertFalse($logger->hasRecord('warning', 'Incomplete'));
    }

    public function testUnannotatedDtoIsMissWithWarning(): void
    {
        $logger = new RecordingLogger();
        $pool = $this->buildScannedPool(logger: $logger);

        $this->save($pool, 'plain-dto', new PlainDto('p-9', 'plain'));
        $item = $pool->getItem('plain-dto');

        self::assertFalse($item->isHit(), '未标注类不在白名单：默认 allowed_classes=false 时按 miss 处理');
        self::assertTrue($logger->hasRecord('warning', '__PHP_Incomplete_Class'));
    }

    public function testNestedUnannotatedInnerCausesMiss(): void
    {
        $logger = new RecordingLogger();
        $pool = $this->buildScannedPool(logger: $logger);

        $this->save($pool, 'nested-dto', new CacheableNestedDto(new PlainInnerDto('deep')));
        $item = $pool->getItem('nested-dto');

        // 外层标注但内层未标注：内层不在白名单。typed property 严格性下
        // （PlainInnerDto $inner）__PHP_Incomplete_Class 无法赋给属性，
        // unserialize 直接抛错按 miss 处理；弱类型属性则由驱动的深度
        // incomplete 检测兜底——两条路径都降级为 miss + warning，
        // 自动收集不会连坐放行未标注类
        self::assertFalse($item->isHit());
        self::assertTrue(
            $logger->hasRecord('warning', '__PHP_Incomplete_Class')
            || $logger->hasRecord('warning', 'unserialize failed'),
            '内层未标注类必须触发降级告警'
        );
    }

    /**
     * ComponentScan 元数据缓存命中路径（COMPONENT_SCAN_CACHE 交互）：
     * 第一次 build 填充缓存，第二次 build 从 ClassMetadata::fromArray
     * 重建元数据——属性信息随缓存序列化，标注类仍进白名单.
     */
    public function testScanCacheHitStillCollectsCacheable(): void
    {
        $scanCache = new CacheItemPool(new Ephemeral(['maxItems' => 100]));
        $logger = new RecordingLogger();
        $redis = new FakeRedis();

        $first = $this->buildScannedPool($scanCache, $logger, $redis);
        $this->save($first, 'cacheable-dto', new CacheableDto('c-1', 'first'));
        self::assertTrue($first->getItem('cacheable-dto')->isHit());

        // 第二个 builder 复用同一份扫描缓存与存储：缓存命中时标注类仍被收集
        $second = $this->buildScannedPool($scanCache, $logger, $redis);
        self::assertTrue(
            $second->getItem('cacheable-dto')->isHit(),
            '扫描缓存命中后 #[Cacheable] 类必须仍在白名单'
        );
    }

    // ===== 合并语义矩阵：cacheItemPool 的三源合并 =====

    public function testManualFalseAndNoScanStaysFalse(): void
    {
        $pool = $this->buildUnitPool([]);

        self::assertFalse(self::readAllowedClasses($pool));
    }

    public function testManualTrueWinsOverScan(): void
    {
        $pool = $this->buildUnitPool([CacheableDto::class], ['allowed_classes' => true]);

        // 显式 true 仍优先：允许一切，扫描结果无意义
        self::assertTrue(self::readAllowedClasses($pool));
    }

    public function testManualFalseWithScanUsesScanList(): void
    {
        $pool = $this->buildUnitPool([CacheableDto::class]);

        // 标注类自动放行：不必再手动配白名单
        self::assertSame([CacheableDto::class], self::readAllowedClasses($pool));
    }

    public function testManualListMergedWithScan(): void
    {
        $pool = $this->buildUnitPool(
            [CacheableDto::class],
            ['allowed_classes' => [\DateTimeImmutable::class]]
        );

        self::assertSame(
            [\DateTimeImmutable::class, CacheableDto::class],
            self::readAllowedClasses($pool)
        );
    }

    public function testManualWildcardMergedWithScan(): void
    {
        $pool = $this->buildUnitPool(
            [CacheableDto::class],
            ['allowed_classes' => ['App\Dto\*']]
        );

        // 通配条目原样保留（读取时由 AllowedClassesResolver 展开），
        // 与扫描类名合并进同一份白名单
        self::assertSame(
            ['App\Dto\*', CacheableDto::class],
            self::readAllowedClasses($pool)
        );
    }

    public function testManualMapEntriesMergedWithScan(): void
    {
        $pool = $this->buildUnitPool(
            [CacheableDto::class],
            ['allowed_classes' => [\DateTimeImmutable::class => true]]
        );

        // map 形式（类名 => bool）与 RedisDriver::setOptions 一致地取键名合并
        self::assertSame(
            [\DateTimeImmutable::class, CacheableDto::class],
            self::readAllowedClasses($pool)
        );
    }

    public function testNoComponentCollectionBindingBehavesAsBefore(): void
    {
        // 手工构建的容器没有 ComponentCollection 绑定：无扫描结果，
        // 行为与自动收集引入前完全一致（false）
        $pool = $this->buildUnitPool(null);

        self::assertFalse(self::readAllowedClasses($pool));
    }

    // ===== helpers =====

    /**
     * 端到端：真实 component_scan 命名空间扫描 + CacheConfiguration 装配.
     */
    private function buildScannedPool(?CacheItemPoolInterface $scanCache = null, ?RecordingLogger $logger = null, ?FakeRedis $redis = null): CacheItemPoolInterface
    {
        $logger ??= new RecordingLogger();
        $redis ??= new FakeRedis();
        // 优先取进程已注册的 composer 自动加载器（monorepo 根 bootstrap 或
        // 拆包仓 vendor/bin/phpunit 都会加载），不手工拼接 vendor 路径，
        // monorepo 与拆包仓布局双兼容
        $loaders = ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
        self::assertInstanceOf(ClassLoader::class, $classLoader);

        $builder = new ContainerBuilder($classLoader, Config::create([
            'application' => [
                'cache' => [
                    'memory' => ['enabled' => false],
                    'file' => ['enabled' => false],
                    'redis' => [],
                ],
            ],
        ]));
        $builder->componentScan([self::FIXTURE_NS]);
        if (null !== $scanCache) {
            $builder->setComponentScanCache($scanCache);
        }
        // 覆盖 \Redis（不真实建连）与 logger：用户定义优先于内部装配
        $builder->addDefinitions([
            \Redis::class => \DI\value($redis),
            LoggerInterface::class => \DI\value($logger),
        ]);
        $builder->addConfiguration(new CacheConfiguration());
        $container = $builder->build();

        // #[Bean] 无显式名称时以返回类型（接口名）注册
        $pool = $container->get(CacheItemPoolInterface::class);
        self::assertInstanceOf(CacheItemPoolInterface::class, $pool);

        return $pool;
    }

    /**
     * 单元矩阵：手工 ComponentCollection + 匿名容器直调 cacheItemPool.
     *
     * @param list<class-string>|null   $scannedClasses 扫描收集结果（null = 容器无 ComponentCollection 绑定）
     * @param array<string, mixed>|null $redisOptions   application.cache.redis 配置
     */
    private function buildUnitPool(?array $scannedClasses, ?array $redisOptions = []): CacheItemPoolInterface
    {
        $collection = null;
        if (null !== $scannedClasses) {
            $collection = new ComponentCollection();
            foreach ($scannedClasses as $className) {
                $collection->addComponent(new \kuiper\di\Component(
                    new Cacheable(),
                    self::createClassMetadata($className)
                ));
            }
        }

        $logger = new RecordingLogger();
        $redis = new FakeRedis();
        $cacheOptions = [
            'memory' => ['enabled' => false],
            'file' => ['enabled' => false],
            'redis' => $redisOptions ?? [],
        ];
        $configuration = new CacheConfiguration();
        $container = new class($cacheOptions, $redis, $logger, $collection) implements ContainerInterface {
            /**
             * @param array{memory: array<string, mixed>, file: array<string, mixed>, redis: array<string, mixed>} $values application.cache 配置
             */
            public function __construct(
                private readonly array $values,
                private readonly FakeRedis $redis,
                private readonly RecordingLogger $logger,
                private readonly ?ComponentCollection $collection,
            ) {
            }

            public function get(string $id): mixed
            {
                return match ($id) {
                    'application.cache' => $this->values,
                    \Redis::class => $this->redis,
                    LoggerInterface::class => $this->logger,
                    ComponentCollection::class => $this->collection
                        ?? throw new class("Unknown id $id") extends \Exception implements \Psr\Container\NotFoundExceptionInterface {},
                    default => throw new class("Unknown id $id") extends \Exception implements \Psr\Container\NotFoundExceptionInterface {},
                };
            }

            public function has(string $id): bool
            {
                return 'application.cache' === $id
                    || \Redis::class === $id
                    || LoggerInterface::class === $id
                    || (ComponentCollection::class === $id && null !== $this->collection);
            }
        };

        return $configuration->cacheItemPool($container);
    }

    private static function save(CacheItemPoolInterface $pool, string $key, object $dto): void
    {
        $item = $pool->getItem($key);
        $item->set($dto);
        self::assertTrue($pool->save($item));
    }

    /**
     * 读取装配后的 RedisDriver 白名单（Composite 的 L3 驱动）.
     */
    private static function readAllowedClasses(CacheItemPoolInterface $pool): bool|array
    {
        $reader = \Closure::bind(static fn (CacheItemPool $p) => $p->driver, null, CacheItemPool::class);
        self::assertInstanceOf(\Closure::class, $reader);
        $composite = $reader($pool);
        self::assertInstanceOf(Composite::class, $composite);

        $driversReader = \Closure::bind(static fn (Composite $c) => $c->drivers, null, Composite::class);
        self::assertInstanceOf(\Closure::class, $driversReader);
        /** @var array<int, object> $drivers */
        $drivers = $driversReader($composite);
        $redisDriver = null;
        foreach ($drivers as $driver) {
            if ($driver instanceof RedisDriver) {
                $redisDriver = $driver;
            }
        }
        self::assertNotNull($redisDriver, 'redis 驱动应已装配');

        $allowedReader = \Closure::bind(static fn (RedisDriver $d) => $d->allowedClasses, null, RedisDriver::class);
        self::assertInstanceOf(\Closure::class, $allowedReader);

        return $allowedReader($redisDriver);
    }

    private static function createClassMetadata(string $className): ClassMetadata
    {
        $reflection = new \ReflectionClass($className);
        $fileName = $reflection->getFileName();
        if (false === $fileName) {
            $fileName = 'unknown';
        }
        $parentClass = $reflection->getParentClass();
        $parentClassName = false === $parentClass ? null : $parentClass->getName();

        return new ClassMetadata(
            $reflection->getName(),
            $reflection->getNamespaceName(),
            $fileName,
            $reflection->isInterface() ? 'interface' : ($reflection->isTrait() ? 'trait' : 'class'),
            $parentClassName,
            $reflection->getInterfaceNames(),
            $reflection->getTraitNames(),
            $reflection->isAbstract(),
            $reflection->isFinal(),
            method_exists($reflection, 'isReadOnly') ? $reflection->isReadOnly() : false
        );
    }
}
