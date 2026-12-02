<?php

declare(strict_types=1);

namespace kuiper\otel\test;

use Composer\Autoload\ClassLoader;
use kuiper\cache\CacheConfiguration;
use kuiper\di\ConfigDefinitionSource;
use kuiper\di\ContainerBuilder;
use kuiper\helper\Config;
use kuiper\otel\OtelConfiguration;
use kuiper\otel\Telemetry;
use kuiper\otel\redis\RedisTracer;
use kuiper\otel\redis\TracingRedis;
use kuiper\swoole\PoolConfiguration;
use kuiper\swoole\coroutine\Coroutine;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * 根因 ④：OTel 未启用时 \Redis Bean 不应崩溃.
 *
 * 修复前 `CacheConfiguration` 用 `$container->has(RedisTracer::class)` 探测埋点器，
 * 而 PHP-DI 的 `has()` 对「可被自动装配解析的类」同样返回 true，随后 `get()`
 * 因 RedisTracer 的标量构造参数（$serverAddress / $serverPort）无法推断而抛
 * `DI\Definition\Exception\InvalidDefinition`——只要应用用了 Redis 缓存驱动，
 * 首次取 \Redis Bean 就会崩。
 *
 * 修复后改由 `OtelConfiguration` 显式写入 `application.redis` 配置节
 * （连接类 + 埋点器类），`CacheConfiguration` 只按配置装配，不再运行时探测。
 */
class RedisBeanInstrumentationTest extends TestCase
{
    private const ENV_NAMES = [
        'OTEL_ENABLED',
        'OTEL_SERVICE_NAME',
        'OTEL_INSTRUMENTATION_REDIS_ENABLED',
        'REDIS_HOST',
        'REDIS_PORT',
    ];

    /**
     * @var array<string, string|null>
     */
    private array $envBackup = [];

    protected function setUp(): void
    {
        if (!extension_loaded('redis')) {
            self::markTestSkipped('需要 redis 扩展');
        }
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
        Telemetry::setInstance(null);
    }

    /**
     * OTel 未启用（默认）时：\Redis Bean 必须能正常取到，且不启用埋点.
     */
    public function testRedisBeanResolvesWhenOtelDisabled(): void
    {
        $container = $this->createContainer([
            'class' => FakeRedisConnection::class,
        ]);

        $redis = $container->get(\Redis::class);

        self::assertInstanceOf(\Redis::class, $redis);
        self::assertNotInstanceOf(TracingRedis::class, $redis);
    }

    /**
     * OTel 启用但 Redis 埋点关闭时：连接依然可用，只是不产生 span.
     */
    public function testRedisBeanResolvesWhenRedisInstrumentationDisabled(): void
    {
        $container = $this->createContainer(
            [
                'class' => FakeRedisConnection::class,
            ],
            [
                'OTEL_ENABLED' => 'true',
                'OTEL_SERVICE_NAME' => 'kuiper-test',
                'OTEL_INSTRUMENTATION_REDIS_ENABLED' => 'false',
            ]
        );

        $redis = $container->get(\Redis::class);

        self::assertInstanceOf(\Redis::class, $redis);
        self::assertNotInstanceOf(TracingRedis::class, $redis);
        // 未启用埋点时不应写入任何埋点相关配置（零开销）
        self::assertNull($container->get('application.redis')['tracer'] ?? null);
    }

    /**
     * OTel 启用且 Redis 埋点开启时：连接类与埋点器由配置显式声明.
     */
    public function testRedisTracingIsWiredThroughConfig(): void
    {
        $container = $this->createContainer(
            [],
            [
                'OTEL_ENABLED' => 'true',
                'OTEL_SERVICE_NAME' => 'kuiper-test',
                'OTEL_INSTRUMENTATION_REDIS_ENABLED' => 'true',
            ]
        );

        /** @var array<string, mixed> $redisConfig */
        $redisConfig = $container->get('application.redis');

        self::assertSame(TracingRedis::class, $redisConfig['class'] ?? null);
        self::assertSame(RedisTracer::class, $redisConfig['tracer'] ?? null);
        // 埋点器 Bean 确实被注册（能按类名取到，且不是自动装配的产物）
        self::assertInstanceOf(RedisTracer::class, $container->get(RedisTracer::class));
    }

    /**
     * OTel 启用且 Redis 埋点开启时：\Redis Bean 是带 span 的 TracingRedis，
     * 且命令确实产生 span（需要本地 Redis 服务）.
     */
    public function testTracingRedisProducesSpan(): void
    {
        $this->requireRedisServer();

        $exporter = new InMemoryExporter();
        $telemetry = new Telemetry(
            true,
            TracerProvider::builder()->addSpanProcessor(new SimpleSpanProcessor($exporter))->build(),
            null,
            null,
            TraceContextPropagator::getInstance(),
        );
        Telemetry::setInstance($telemetry);

        $container = $this->createContainer(
            [],
            [
                'OTEL_ENABLED' => 'true',
                'OTEL_SERVICE_NAME' => 'kuiper-test',
                'OTEL_INSTRUMENTATION_REDIS_ENABLED' => 'true',
            ],
            $telemetry
        );

        $redis = $container->get(\Redis::class);
        if (Coroutine::isEnabled()) {
            // 协程形态：bean 是连接池代理（extends \Redis，对 \Redis::class 生成），
            // TracingRedis 由代理内部的连接工厂创建、被代理包装，不再直接 instanceof；
            // 埋点是否生效由下方 span 行为断言覆盖（代理转发 set 到 TracingRedis）
            self::assertNotInstanceOf(TracingRedis::class, $redis);
        } else {
            self::assertInstanceOf(TracingRedis::class, $redis);
        }

        $redis->set('kuiper:otel:test', 'value');

        $spans = $exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame('SET', $spans[0]->getName());
        self::assertSame('redis', $spans[0]->getAttributes()->toArray()['db.system.name']);
    }

    /**
     * @param array<string, mixed> $redisConfig 覆盖 `application.redis` 的配置
     * @param array<string, string> $env        环境变量
     */
    private function createContainer(
        array $redisConfig = [],
        array $env = [],
        ?Telemetry $telemetry = null,
    ): ContainerInterface {
        foreach ($env as $name => $value) {
            $_ENV[$name] = $value;
        }

        $config = Config::create([
            'application' => [
                'redis' => array_replace([
                    'host' => '127.0.0.1',
                    'port' => 6379,
                    'database' => 0,
                ], $redisConfig),
            ],
        ]);

        $builder = new ContainerBuilder(new ClassLoader(), $config);
        $builder->addDefinitions(new ConfigDefinitionSource($config));
        $builder->addConfiguration(new CacheConfiguration());
        $builder->addConfiguration(new OtelConfiguration());
        // 协程形态下 CacheConfiguration 的 redis bean 需要 PoolFactoryInterface
        // 绑定（由 swoole 包的 PoolConfiguration 注册；生产环境走 extra.kuiper.
        // configuration 汇总注册，必然在场）。测试容器必须模拟同一装配，否则
        // 协程形态取 \Redis bean 时抛 InvalidDefinition
        $builder->addConfiguration(new PoolConfiguration());

        $container = $builder->build();
        if (null !== $telemetry) {
            // 用内存导出器替换真实 OTLP 导出器，便于断言 span
            $container->set(Telemetry::class, $telemetry);
        }

        return $container;
    }

    /**
     * 没有本地 Redis 服务时跳过（连接类与埋点行为依赖真实连接）.
     */
    private function requireRedisServer(): void
    {
        $socket = @fsockopen('127.0.0.1', 6379, $errno, $errstr, 0.5);
        if (false === $socket) {
            self::markTestSkipped('需要本地 Redis 服务（127.0.0.1:6379）才能验证 Redis 连接与埋点');
        }
        fclose($socket);
    }
}
