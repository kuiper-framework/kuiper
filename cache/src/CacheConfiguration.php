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

use DI\Attribute\Inject;
use kuiper\cache\attribute\Cacheable;
use kuiper\cache\stash\CacheItemPool;
use kuiper\cache\stash\driver\Composite;
use kuiper\cache\stash\driver\Ephemeral;
use kuiper\cache\stash\driver\FileDriver;
use kuiper\cache\stash\driver\RedisDriver;
use kuiper\di\attribute\Bean;
use kuiper\di\ComponentCollection;
use kuiper\di\ContainerBuilderAwareTrait;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;

use function kuiper\helper\env;

use kuiper\swoole\coroutine\Coroutine;
use kuiper\swoole\pool\ConnectionProxyGenerator;
use kuiper\swoole\pool\PoolFactoryInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

class CacheConfiguration implements DefinitionConfiguration, ConfigAwareInterface
{
    use ContainerBuilderAwareTrait;
    use ConfigAwareTrait;

    public function getDefinitions(): array
    {
        // 用户原始的 redis 节点必须在 mergeWhenAbsent 之前捕获：合并之后框架默认值
        // 会把 enabled 子键填进用户节点，两者再也无法区分（见 applyRedisEnabledPolicy）
        $userRedis = $this->config->get('application.cache.redis');
        $userRedis = is_array($userRedis) ? $userRedis : null;

        $this->config->mergeWhenAbsent([
            'application' => [
                'cache' => [
                    'implementation' => env('CACHE_IMPLEMENTATION'),
                    'namespace' => env('CACHE_NAMESPACE'),
                    'lifetime' => (int) env('CACHE_LIFETIME', '0'),
                    'memory' => [
                        'enabled' => 'true' === env('CACHE_MEMORY_ENABLED'),
                        // L1 内存层条目的最大生存期（秒），0 表示不截断；
                        // 过期时间仍由池的默认 TTL 控制
                        'lifetime' => (int) env('CACHE_MEMORY_LIFETIME', '0'),
                        'max_items' => (int) env('CACHE_MEMORY_MAX_ITEMS', '1000'),
                        'serialize' => 'true' === env('CACHE_MEMORY_SERIALIZE'),
                    ],
                    'file' => [
                        'enabled' => 'true' === env('CACHE_FILE_ENABLED', 'false'),
                        'dir' => env('CACHE_FILE_DIR', FileDriver::defaultDir()),
                    ],
                    'metadata' => [
                        'enabled' => 'true' === env('CACHE_METADATA_ENABLED', 'true'),
                        'dir' => env('CACHE_METADATA_FILE_DIR', sys_get_temp_dir().'/kuiper-metadata-cache-'.(getmyuid() ?: 'anon')),
                    ],
                    // Redis 缓存驱动（L3）：与 memory/file 一样通过 enabled 子键控制挂载；
                    // null 表示不挂载 Redis 驱动（连接信息见 application.redis）
                    'redis' => [
                        'enabled' => 'true' === env('CACHE_REDIS_ENABLED', 'false'),
                    ],
                ],
                'redis' => [
                    'host' => env('REDIS_HOST', 'localhost'),
                    'port' => (int) env('REDIS_PORT', '6379'),
                    'password' => env('REDIS_PASSWORD', env('REDIS_PASS')),
                    'database' => (int) env('REDIS_DATABASE', '0'),
                ],
            ],
        ]);

        // Redis 挂载语义归一化（显式 enabled > 环境变量 > 节点存在性）
        $this->applyRedisEnabledPolicy($userRedis);

        // implementation 既可以来自环境变量默认值，也可以由应用配置显式指定
        $this->applyImplementation($this->config->getString('application.cache.implementation', ''));

        return [];
    }

    /**
     * 归一化 Redis 驱动的挂载语义。
     *
     * mergeWhenAbsent 只在节点缺失时写默认值：用户一旦显式配置了
     * application.cache.redis（例如 allowed_classes 白名单），环境变量开关就被跳过，
     * CACHE_REDIS_ENABLED=false 关不掉已挂载的 Redis L3 驱动。这里按固定优先级归一化：
     *
     * 1. 用户显式写的 enabled 子键（最明确的意图）
     * 2. CACHE_REDIS_ENABLED 显式设置的值
     * 3. 节点存在性（旧行为：显式配置节点即挂载，环境变量未设置时保持不变）
     *
     * @param array<mixed, mixed>|null $userRedis 用户原始配置（mergeWhenAbsent 之前捕获）
     */
    private function applyRedisEnabledPolicy(?array $userRedis): void
    {
        $envValue = env('CACHE_REDIS_ENABLED');
        $envEnabled = null === $envValue ? null : ('true' === $envValue);
        $userEnabled = null;
        if (null !== $userRedis && array_key_exists('enabled', $userRedis)) {
            $userEnabled = $this->config->getBool('application.cache.redis.enabled');
        }

        $enabled = $userEnabled ?? $envEnabled ?? (null !== $userRedis);

        if (null === $userRedis) {
            $this->config->set('application.cache.redis', $enabled ? ['enabled' => true] : null);

            return;
        }

        $userRedis['enabled'] = $enabled;
        $this->config->set('application.cache.redis', $userRedis);
    }

    /**
     * CACHE_IMPLEMENTATION 简写：逗号分隔的驱动列表（memory,file,redis），
     * 等价于开启对应驱动的 CACHE_*_ENABLED；未列出的驱动保持各自环境变量/配置不变。
     *
     * 简写里的 redis 只负责「确保挂载」，不负责「覆盖配置」：
     * 已经显式配置过 application.cache.redis（allowed_classes 白名单等子键）
     * 时原样保留——否则用户手工配的白名单会被整块清空，与通配白名单、
     * #[Cacheable] 自动收集的语义直接冲突（配了白名单又用简写，白名单凭空消失）。
     * 未配置过 redis 节点时才挂载空数组（沿用 application.redis 的连接参数）。
     */
    private function applyImplementation(?string $implementation): void
    {
        if (null === $implementation || '' === trim($implementation)) {
            return;
        }
        foreach (explode(',', $implementation) as $driver) {
            $driver = trim($driver);
            if ('redis' === $driver) {
                // 简写只负责「确保挂载」，不覆盖配置：已经显式配置过
                // application.cache.redis（allowed_classes 白名单等子键）时原样保留，
                // 否则用户手工配的白名单会被整块清空，与通配白名单、
                // #[Cacheable] 自动收集的语义直接冲突（配了白名单又用简写，白名单凭空消失）。
                // 用户显式 enabled=false 时尊重关闭意图（明确配置优先于简写）。
                $redis = $this->config->get('application.cache.redis');
                $explicitlyDisabled = is_array($redis)
                    && array_key_exists('enabled', $redis)
                    && false === $redis['enabled'];
                if (!$explicitlyDisabled) {
                    $redis = is_array($redis) ? $redis : [];
                    $redis['enabled'] = true;
                    $this->config->set('application.cache.redis', $redis);
                }
            } elseif ('file' === $driver || 'memory' === $driver) {
                $this->config->set('application.cache.'.$driver.'.enabled', true);
            }
        }
    }

    /**
     * @param array<mixed> $redisConfig
     */
    #[Bean]
    public function redis(ContainerInterface $container, #[Inject('application.redis')] ?array $redisConfig): \Redis
    {
        if (!isset($redisConfig)) {
            $redisConfig = [];
        }
        // OTel Redis 埋点启用时，OtelConfiguration 会把 application.redis.class 写成
        // TracingRedis::class，并把埋点器类名写进 application.redis.tracer；
        // 这里只按配置装配——不做运行时探测（探测 RedisTracer Bean 会在 OTel
        // 未启用时抛 InvalidDefinition：PHP-DI 的 has() 对可自动装配的类也返回 true）
        // tracer 类名由 otel 包的配置写入（application.redis.tracer），
        // 本包不感知具体埋点器接口，避免依赖 otel
        $tracerClass = $redisConfig['tracer'] ?? null;
        unset($redisConfig['tracer']);
        $redisTracer = null;
        if (is_string($tracerClass) && '' !== $tracerClass) {
            $tracer = $container->get($tracerClass);
            $redisTracer = is_object($tracer) ? $tracer : null;
        }
        $connect = static function () use ($redisConfig, $redisTracer): \Redis {
            $connection = RedisFactory::createConnection(RedisFactory::buildDsn($redisConfig), $redisConfig);
            if (!$connection instanceof \Redis) {
                // redis bean 只支持单个 \Redis 连接：集群（RedisCluster/RedisArray）
                // 与 predis 连接（未装 ext-redis 时的兜底）都不在此装配，需要时请
                // 直接使用 RedisFactory::createConnection 自行装配
                throw new \RuntimeException(sprintf('redis bean requires a single \\Redis connection, got %s; Redis cluster and predis connections are not supported by this bean', get_debug_type($connection)));
            }
            if (null !== $redisTracer) {
                // 由带埋点的连接类（如 otel 的 TracingRedis）提供 setTracer
                if (!method_exists($connection, 'setTracer')) {
                    throw new \RuntimeException(sprintf('Redis 连接类 "%s" 不支持设置 tracer', get_class($connection)));
                }
                $connection->setTracer($redisTracer);
            }

            return $connection;
        };
        if (Coroutine::isEnabled()) {
            $poolFactory = $container->get(PoolFactoryInterface::class);
            if (!$poolFactory instanceof PoolFactoryInterface) {
                throw new \RuntimeException('PoolFactoryInterface is not available');
            }

            return ConnectionProxyGenerator::create($poolFactory, \Redis::class, $connect);
        }

        return $connect();
    }

    #[Bean('memoryCache')]
    public function memoryCache(Ephemeral $driver): CacheItemPoolInterface
    {
        return new CacheItemPool($driver);
    }

    #[Bean('metadataCache')]
    public function metadataCache(ContainerInterface $container): CacheItemPoolInterface
    {
        /** @var array<string, mixed> $options */
        $options = $container->get('application.cache.metadata');

        // 如果元数据缓存未启用，则返回内存缓存
        if (!isset($options['enabled']) || !$options['enabled']) {
            $memoryCache = $container->get('memoryCache');
            if (!$memoryCache instanceof CacheItemPoolInterface) {
                throw new \RuntimeException('memoryCache bean is not available');
            }

            return $memoryCache;
        }

        return new CacheItemPool(new FileDriver($options));
    }

    /**
     * @param array<mixed> $config
     */
    #[Bean]
    public function stashEphemeralDriver(#[Inject('application.cache.memory')] ?array $config): Ephemeral
    {
        $config = $config ?? [];
        // application.cache.memory 配置键（snake_case）与 Ephemeral 选项键名
        // 同风格，直接透传即可——不再做 camelCase 改名（改名会让驱动把
        // canonical 键当成 deprecated 别名触发 E_USER_DEPRECATED）
        // 'enabled' 是装配开关、'lifetime' 是配置面键名，都不是驱动选项：
        // Ephemeral 对未知选项显式抛异常，装配层必须先摘掉这两个键
        unset($config['enabled']);
        // L1 条目最大生存期（秒）：显式配置 > 0 时生效，否则不截断，
        // 由池的默认 TTL 控制过期（原实现 *= 2 的魔法使默认 1 秒配置
        // 把 L1 条目截断为 2 秒，缓存形同虚设）
        $lifetime = $config['lifetime'] ?? 0;
        unset($config['lifetime']);
        if (is_numeric($lifetime) && (int) $lifetime > 0 && !isset($config['max_lifetime'])) {
            // 'lifetime' 是装配面键名，换算为驱动选项 'max_lifetime'（原样，无倍数）；
            // 显式配置过 max_lifetime 时以显式配置为准
            $config['max_lifetime'] = (int) $lifetime;
        }

        return new Ephemeral($config);
    }

    /**
     * @param array<mixed> $config
     */
    #[Bean]
    public function stashFileDriver(#[Inject('application.cache.file')] ?array $config): FileDriver
    {
        $config = $config ?? [];
        // 兜底目录必须按 uid 隔离：共享 /tmp 上的 kuiper-cache 目录其他本地
        // 用户可读缓存内容（与 FileDriver 自身的默认值保持一致）
        $config['dir'] = $config['dir'] ?? FileDriver::defaultDir();

        // 注意：条目的过期时间由 CacheItem 的 expiration 决定（池的默认 TTL 在
        // getItem() 时注入），FileDriver 不再消费 'ttl' 选项——该选项此前从未生效
        return new FileDriver($config);
    }

    #[Bean]
    public function cacheItemPool(ContainerInterface $container): CacheItemPoolInterface
    {
        /** @var array<string, mixed> $options */
        $options = $container->get('application.cache');
        // logger 可选：未注册 LoggerConfiguration 的容器没有该绑定（has() 对
        // 未绑定接口返回 false）。Bean 方法不能把 LoggerInterface 作为第二参数：
        // PHP-DI 的工厂约定下第二参数会收到 RequestedEntry（定义本身）
        $logger = null;
        if ($container->has(LoggerInterface::class)) {
            $candidate = $container->get(LoggerInterface::class);
            $logger = $candidate instanceof LoggerInterface ? $candidate : null;
        }
        $drivers = [];

        // 1. 进程内内存缓存 (L1)
        $memoryOptions = $options['memory'] ?? null;
        if (is_array($memoryOptions) && ($memoryOptions['enabled'] ?? false)) {
            $memoryDriver = $container->get(Ephemeral::class);
            if ($memoryDriver instanceof Ephemeral) {
                $drivers[] = $memoryDriver;
            }
        }

        // 2. 文件缓存 (L2)
        $fileOptions = $options['file'] ?? null;
        if (is_array($fileOptions) && ($fileOptions['enabled'] ?? false)) {
            $fileDriver = $container->get(FileDriver::class);
            if ($fileDriver instanceof FileDriver) {
                $drivers[] = $fileDriver;
            }
        }

        // 3. Redis 缓存 (L3)：enabled 子键控制挂载（未归一化的手工容器按节点存在即挂载）
        $redisOptions = $options['redis'] ?? null;
        if (is_array($redisOptions) && ($redisOptions['enabled'] ?? true)) {
            $redis = $container->get(\Redis::class);
            $redisOptions = $options['redis'];
            // Redis 是信任边界，默认禁止反序列化出任意类（白名单需显式
            // 配置，或业务类标注 #[Cacheable] 自动收录）
            $allowedClasses = $this->resolveAllowedClasses($redisOptions, $this->collectCacheableClasses($container));
            $prefix = $options['namespace'] ?? '';
            if ($redis instanceof \Redis) {
                $redisDriver = new RedisDriver([
                    'redis' => $redis,
                    'prefix' => is_string($prefix) ? $prefix : '',
                    'allowed_classes' => $allowedClasses,
                ]);
                if (null !== $logger) {
                    $redisDriver->setLogger($logger);
                }
                $drivers[] = $redisDriver;
            }
        }

        // 如果没有启用任何缓存，使用默认的 Ephemeral
        if (empty($drivers)) {
            $defaultDriver = $container->get(Ephemeral::class);
            if ($defaultDriver instanceof Ephemeral) {
                $drivers[] = $defaultDriver;
            }
        }

        $composite = new Composite(['drivers' => $drivers]);
        // Composite/RedisDriver 的读写失败、__PHP_Incomplete_Class 降级都依赖
        // logger 才可见：装配期注入，否则新增日志永不触发
        if (null !== $logger) {
            $composite->setLogger($logger);
        }
        $cacheItemPool = new CacheItemPool($composite);
        $rawLifetime = $options['lifetime'] ?? 0;
        $lifetime = is_numeric($rawLifetime) ? (int) $rawLifetime : 0;
        if ($lifetime > 0) {
            $cacheItemPool->setDefaultTtl($lifetime);
        }

        return $cacheItemPool;
    }

    /**
     * 收集 component_scan 命名空间里带 #[Cacheable] 标注的类名.
     *
     * 扫描结果在 ComponentCollection 里（ContainerBuilder::build() 装配的
     * value 绑定）；手工构建的容器（单元测试、未走标准装配路径）没有该
     * 绑定，视为空列表——行为与未开启自动收集完全一致.
     *
     * @return list<string> 类名列表
     */
    private function collectCacheableClasses(ContainerInterface $container): array
    {
        if (!$container->has(ComponentCollection::class)) {
            return [];
        }
        $collection = $container->get(ComponentCollection::class);
        if (!$collection instanceof ComponentCollection) {
            return [];
        }

        $classes = [];
        foreach ($collection->get(Cacheable::class, \ReflectionAttribute::IS_INSTANCEOF) as $component) {
            $classes[] = $component->getComponentClass()->getName();
        }

        return $classes;
    }

    /**
     * allowed_classes 三源合并：手动配置（false / true / 数组，数组条目
     * 可为精确类名或 "*" 结尾的通配前缀，精确与通配可混用）∪ 扫描到的
     * #[Cacheable] 类名.
     *
     * 合并语义：
     * - 显式 true 仍优先：允许一切，扫描结果无意义；
     * - 显式 false（含缺省）且无扫描结果：保持默认 false（信任边界不放开）；
     * - 其余情况白名单 = 手动条目 + 扫描类名（AllowedClassesResolver 支持
     *   精确与通配混用）；手动 false + 有扫描结果时白名单即扫描类名
     *   （标注类自动放行，不必再配白名单）。
     *
     * 手动数组的归一化与 RedisDriver::setOptions 一致：list 取字符串元素，
     * map（类名 => bool）取键名；条目的合法性（空串 / 裸 "*"）仍由驱动
     * 装配期校验.
     *
     * @param mixed        $redisOptions     application.cache.redis 配置
     * @param list<string> $cacheableClasses 扫描到的 #[Cacheable] 类名
     *
     * @return bool|list<string>
     */
    private function resolveAllowedClasses(mixed $redisOptions, array $cacheableClasses): bool|array
    {
        $manual = is_array($redisOptions) ? ($redisOptions['allowed_classes'] ?? false) : false;
        if (true === $manual) {
            return true;
        }
        if (false === $manual && [] === $cacheableClasses) {
            return false;
        }
        $manualEntries = [];
        if (is_array($manual)) {
            $manualEntries = array_is_list($manual)
                ? array_values(array_filter($manual, 'is_string'))
                : array_keys($manual);
        }

        return array_values(array_unique([...$manualEntries, ...$cacheableClasses]));
    }

    #[Bean]
    public function simpleCache(CacheItemPoolInterface $cacheItemPool): CacheInterface
    {
        return new SimpleCache($cacheItemPool);
    }
}
