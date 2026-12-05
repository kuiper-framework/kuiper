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

namespace kuiper\task\redis;

use function DI\factory;
use function DI\get;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\ConditionalOnClass;
use kuiper\di\attribute\Configuration;
use kuiper\di\ComponentCollection;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;

use function kuiper\helper\env;

use kuiper\logger\LoggerFactoryInterface;
use kuiper\task\attribute\TaskProcessor;
use kuiper\task\ConsumerInterface;
use kuiper\task\DispatcherInterface;
use kuiper\task\PutOptions;
use kuiper\task\QueueInterface;
use kuiper\task\QueueStatInterface;
use kuiper\task\TaskDrivers;
use kuiper\task\TaskEventListener;
use kuiper\task\telemetry\TaskTelemetry;
use Predis\ClientInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * redis 驱动装配.
 *
 * {@see TaskDrivers} 解析为 `redis` 时接管 QueueInterface：env
 * `TASK_DRIVER=redis` 显式启用（任务落 redis 结构，与 SERVER_MODE
 * 无关）；投递走 HTTP worker / 消费走 task-worker 命令进程.
 *
 * 依赖策略：ext-redis / predis/predis 均为 suggest（0.9「依赖缺失不
 * 装配」哲学）——但显式选了 `TASK_DRIVER=redis` 属配置承诺，两者都
 * 缺失时装配期抛异常指引安装；bean 方法另带
 * {@see ConditionalOnClass}（\Redis 与 Predis\Client 任一存在，或关系）
 * 防御其他装配路径在依赖缺失时反射本配置类.
 *
 * 连接策略（对照 kuiper/cache 的 RedisFactory 模式，不依赖 cache 包——
 * task 的 composer 依赖保持无环，cache 会传递引入 swoole）：
 *  1. env `TASK_REDIS_DSN`（完整 DSN）或 `TASK_REDIS_HOST` 等显式配置
 *     → 自建连接（ext-redis 优先，未装扩展时回落 predis）；
 *  2. 未配置时容器已有 `\Redis` bean（kuiper/cache 装配的 redis 连接，
 *     含 otel TracingRedis 等子类）→ 复用，task 队列与缓存共享连接；
 *  3. 都没有 → 自建默认 `redis://127.0.0.1:6379`.
 *
 * 解析为其他驱动时零定义——swoole / file / beanstalkd / db 四配置类
 * 按驱动解析结果恰好互补、互不重叠.
 */
#[Configuration]
class RedisTaskConfiguration implements DefinitionConfiguration, ConfigAwareInterface
{
    use ConfigAwareTrait;

    /**
     * redis DSN 环境变量（完整连接串，支持 redis://:password@host:port/db
     * 与 rediss:// TLS；设置后覆盖分项配置与容器 \Redis bean 复用）.
     */
    public const ENV_REDIS_DSN = 'TASK_REDIS_DSN';

    /**
     * redis 服务地址环境变量（默认 127.0.0.1）.
     */
    public const ENV_REDIS_HOST = 'TASK_REDIS_HOST';

    /**
     * redis 服务端口环境变量（默认 6379）.
     */
    public const ENV_REDIS_PORT = 'TASK_REDIS_PORT';

    /**
     * redis 密码环境变量（Redis 6 ACL 用户名暂不支持，用 DSN 的
     * user:password 形态）.
     */
    public const ENV_REDIS_PASSWORD = 'TASK_REDIS_PASSWORD';

    /**
     * redis database 序号环境变量（默认 0）.
     */
    public const ENV_REDIS_DATABASE = 'TASK_REDIS_DATABASE';

    /**
     * 队列键前缀环境变量（默认 kuiper:task:，多应用共用实例时区分键空间）.
     */
    public const ENV_REDIS_PREFIX = 'TASK_REDIS_PREFIX';

    /**
     * 消费的 tube 列表环境变量（逗号分隔，默认 default）.
     */
    public const ENV_REDIS_TUBES = 'TASK_REDIS_TUBES';

    /**
     * 自建连接的建连超时秒数（装配/投递失败快速暴露，不等系统 TCP 超时）.
     */
    private const CONNECT_TIMEOUT_SECONDS = 2.0;

    public function getDefinitions(): array
    {
        if (TaskDrivers::DRIVER_REDIS !== TaskDrivers::resolve()) {
            return [];
        }
        if (!\extension_loaded('redis') && !class_exists(\Predis\Client::class)) {
            throw new \InvalidArgumentException('TASK_DRIVER=redis requires the ext-redis extension or predis/predis: run "composer require predis/predis"');
        }

        // TaskEventListener 经 application.listeners 通道挂进事件总线，
        // 消费侧走事件总线时应用可挂 TaskEvent 监听器前置拦截
        // （与文件 / beanstalkd / db 驱动同模式）
        $listeners = (array) $this->config->get('application.listeners', []);
        if (!in_array(TaskEventListener::class, $listeners, true)) {
            $listeners[] = TaskEventListener::class;
            $this->config->set('application.listeners', $listeners);
        }

        return [
            QueueInterface::class => factory([$this, 'createRedisQueue']),
            // 同一 RedisQueue 实例充当分发器、消费者与状态查询
            DispatcherInterface::class => get(QueueInterface::class),
            ConsumerInterface::class => get(QueueInterface::class),
            QueueStatInterface::class => get(QueueInterface::class),
        ];
    }

    /**
     * redis 队列 bean：连接复用 / 自建 + 键前缀 / tube 配置.
     */
    #[Bean]
    #[ConditionalOnClass([\Redis::class, \Predis\Client::class])]
    public function createRedisQueue(ContainerInterface $container): RedisQueue
    {
        $connection = $this->resolveConnection($container);
        $prefix = $this->resolvePrefix();
        $tubes = $this->resolveTubes();

        // TaskTelemetry::create() 按 class_exists 探测 kuiper/otel（suggest
        // 可选依赖）——未安装时 null，驱动内全部调用零开销
        $queue = new RedisQueue($connection, $prefix, $tubes, null, TaskTelemetry::create());
        $queue->setContainer($container);
        $logger = $this->resolveQueueLogger($container);
        $queue->setLogger($logger);

        // 扫描 #[TaskProcessor] 标注，批量注册任务 → 处理器分发表
        // （与其他驱动同一套处理器体系）
        foreach (ComponentCollection::getComponents(TaskProcessor::class) as $component) {
            /** @var TaskProcessor $attribute */
            $attribute = $component->getComponentAttribute();
            $queue->registerProcessor($component->getComponentClass()->getName(), $attribute->getName());
        }

        // 装配期能力日志：驱动选择透明化（能力矩阵见组件文档）
        $logger->notice('[RedisQueue] task driver redis ready', [
            'prefix' => $prefix,
            'tubes' => implode(',', $tubes),
            'connection' => get_class($connection),
            'capabilities' => $queue->capabilities()->describe(),
        ]);

        return $queue;
    }

    /**
     * 连接解析：显式 env 配置优先 → 容器 \Redis bean 复用 → 默认本机.
     */
    private function resolveConnection(ContainerInterface $container): \Redis|ClientInterface
    {
        $dsn = env(self::ENV_REDIS_DSN);
        if (\is_string($dsn) && '' !== $dsn) {
            return $this->buildConnection($dsn, []);
        }
        $host = env(self::ENV_REDIS_HOST);
        if (\is_string($host) && '' !== $host) {
            return $this->buildConnection(null, [
                'host' => $host,
                'port' => env(self::ENV_REDIS_PORT),
                'password' => env(self::ENV_REDIS_PASSWORD),
                'database' => env(self::ENV_REDIS_DATABASE),
            ]);
        }
        // 未显式配置时复用容器里的 \Redis bean（kuiper/cache 装配的
        // redis 连接；TracingRedis 等子类 instanceof \Redis 成立，一并复用）
        if ($container->has(\Redis::class)) {
            $bean = $container->get(\Redis::class);
            if ($bean instanceof \Redis) {
                return $bean;
            }
        }

        return $this->buildConnection(null, []);
    }

    /**
     * 自建连接：ext-redis 优先（同步建连快速失败），未装扩展回落
     * predis（惰性连接）.
     *
     * @param string|null  $dsn     完整 DSN（redis://[:password@]host[:port][/db]，rediss:// TLS）；
     *                              null 时按 $options 分项构建
     * @param array<mixed> $options host / port / password / database 分项
     */
    private function buildConnection(?string $dsn, array $options): \Redis|ClientInterface
    {
        if (null !== $dsn) {
            $parts = parse_url($dsn);
            if (false === $parts || !\is_array($parts)) {
                throw new \InvalidArgumentException(sprintf('Invalid %s "%s": parse_url failed', self::ENV_REDIS_DSN, $dsn));
            }
            $options = [
                'scheme' => \is_string($parts['scheme'] ?? null) ? $parts['scheme'] : 'redis',
                'host' => \is_string($parts['host'] ?? null) ? $parts['host'] : '127.0.0.1',
                'port' => \is_int($parts['port'] ?? null) ? $parts['port'] : null,
                'user' => \is_string($parts['user'] ?? null) ? $parts['user'] : null,
                'password' => \is_string($parts['pass'] ?? null) ? $parts['pass'] : null,
                'database' => \is_string($parts['path'] ?? null) ? (int) ltrim($parts['path'], '/') : 0,
            ];
        }

        $scheme = \is_string($options['scheme'] ?? null) && \in_array($options['scheme'], ['redis', 'rediss'], true)
            ? $options['scheme'] : 'redis';
        $host = \is_string($options['host'] ?? null) && '' !== $options['host'] ? $options['host'] : '127.0.0.1';
        $port = \is_numeric($options['port'] ?? null) ? (int) $options['port'] : 6379;
        $password = \is_scalar($options['password'] ?? null) && '' !== (string) $options['password']
            ? (string) $options['password'] : null;
        $user = \is_string($options['user'] ?? null) && '' !== $options['user'] ? $options['user'] : null;
        $database = \is_numeric($options['database'] ?? null) ? (int) $options['database'] : 0;

        if (\extension_loaded('redis')) {
            $redis = new \Redis();
            $connected = $redis->connect(('rediss' === $scheme ? 'tls://' : '').$host, $port, self::CONNECT_TIMEOUT_SECONDS);
            if (!$connected) {
                throw new \RuntimeException(sprintf('Failed to connect redis %s:%d for task queue', $host, $port));
            }
            if (null !== $password) {
                if (null !== $user) {
                    // Redis 6 ACL：[user, password]
                    $redis->auth([$user, $password]);
                } else {
                    $redis->auth($password);
                }
            }
            if ($database > 0) {
                $redis->select($database);
            }

            return $redis;
        }

        if (class_exists(\Predis\Client::class)) {
            return new \Predis\Client([
                'scheme' => 'rediss' === $scheme ? 'tls' : 'tcp',
                'host' => $host,
                'port' => $port,
                'password' => $password,
                'database' => $database,
            ]);
        }

        throw new \RuntimeException('TASK_DRIVER=redis requires either the ext-redis extension or predis/predis: run "composer require predis/predis"');
    }

    /**
     * @return list<string>
     */
    private function resolveTubes(): array
    {
        $tubes = env(self::ENV_REDIS_TUBES);
        if (\is_string($tubes) && '' !== $tubes) {
            $list = array_values(array_unique(array_filter(array_map('trim', explode(',', $tubes)))));
            if ([] !== $list) {
                return $list;
            }
        }

        return [PutOptions::DEFAULT_TUBE];
    }

    private function resolvePrefix(): string
    {
        $prefix = env(self::ENV_REDIS_PREFIX);
        if (\is_string($prefix) && '' !== $prefix) {
            return $prefix;
        }

        return RedisQueue::DEFAULT_PREFIX;
    }

    private function resolveQueueLogger(ContainerInterface $container): LoggerInterface
    {
        if ($container->has(LoggerFactoryInterface::class)) {
            /** @var LoggerFactoryInterface $loggerFactory */
            $loggerFactory = $container->get(LoggerFactoryInterface::class);

            return $loggerFactory->create(RedisQueue::class);
        }
        if ($container->has(LoggerInterface::class)) {
            /** @var LoggerInterface $logger */
            $logger = $container->get(LoggerInterface::class);

            return $logger;
        }

        return new NullLogger();
    }
}
