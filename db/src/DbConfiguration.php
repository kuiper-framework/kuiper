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

namespace kuiper\db;

use Aura\SqlQuery\QueryFactory;
use Carbon\Carbon;
use DI\Attribute\Inject;

use function DI\autowire;

use kuiper\db\converter\AttributeConverterRegistry;
use kuiper\db\converter\DateConverter;
use kuiper\db\converter\DateTimeConverter;
use kuiper\db\event\listener\LogStatementQuery;
use kuiper\db\metadata\MetaModelFactory;
use kuiper\db\metadata\MetaModelFactoryInterface;
use kuiper\db\metadata\NamingStrategy;
use kuiper\db\metadata\NamingStrategyInterface;
use kuiper\db\otel\TraceDbQuery;
use kuiper\di\attribute\Bean;
use kuiper\di\attribute\ConditionalOnClass;
use kuiper\di\attribute\ConditionalOnMissingClass;
use kuiper\di\attribute\ConditionalOnProperty;
use kuiper\di\attribute\Configuration;
use kuiper\di\ContainerBuilderAwareTrait;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;

use function kuiper\helper\env;

use kuiper\logger\LoggerFactoryInterface;
use kuiper\otel\Telemetry;
use kuiper\otel\TelemetryMetrics;
use kuiper\swoole\Application;
use kuiper\swoole\pool\PoolFactoryInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Swoole\Coroutine\Channel;

#[Configuration]
#[ConditionalOnClass(QueryFactory::class)]
class DbConfiguration implements DefinitionConfiguration, ConfigAwareInterface
{
    use ConfigAwareTrait;
    use ContainerBuilderAwareTrait;

    public function getDefinitions(): array
    {
        $this->registerOtelListener();

        // v0.9 没有 Swoole Application 生命周期，默认值直接合并进配置
        $this->config->mergeWhenAbsent([
            'application' => [
                'database' => [
                    'driver' => env('DB_DRIVER', 'mysql'),
                    'host' => env('DB_HOST', 'localhost'),
                    'port' => (int) env('DB_PORT', '3306'),
                    'user' => env('DB_USER'),
                    'password' => env('DB_PASSWORD', env('DB_PASS')),
                    'name' => env('DB_NAME'),
                    'charset' => env('DB_CHARSET', 'utf8mb4'),
                    'table_prefix' => env('DB_TABLE_PREFIX'),
                    'logging' => 'true' === env('DB_LOGGING'),
                ],
            ],
        ]);

        return [
            // QueryFactory 由下方 #[Bean] queryFactory() 按 application.database.driver 创建
            QueryBuilderInterface::class => autowire(QueryBuilder::class),
            MetaModelFactoryInterface::class => autowire(MetaModelFactory::class),
            TransactionManagerInterface::class => autowire(PooledTransactionManager::class),
        ];
    }

    #[Bean]
    public function namingStrategy(#[Inject('application.database.table_prefix')] ?string $tablePrefix): NamingStrategyInterface
    {
        return new NamingStrategy($tablePrefix ?? '');
    }

    #[Bean]
    public function connection(
        EventDispatcherInterface $eventDispatcher,
    ): ConnectionInterface {
        return $this->createConnection($eventDispatcher);
    }

    #[Bean]
    #[ConditionalOnMissingClass(Channel::class)]
    public function connectionPool(ConnectionInterface $connection): ConnectionPoolInterface
    {
        return new SingleConnectionPool($connection);
    }

    #[Bean]
    #[ConditionalOnClass(Channel::class)]
    public function swooleConnectionPool(
        PoolFactoryInterface $poolFactory,
        EventDispatcherInterface $eventDispatcher,
    ): ConnectionPoolInterface {
        return new ConnectionPool($poolFactory->create('db', function () use ($eventDispatcher): ConnectionInterface {
            return $this->createConnection($eventDispatcher);
        }));
    }

    private function createConnection(EventDispatcherInterface $eventDispatcher): ConnectionInterface
    {
        $config = (array) $this->config->get('application.database', []);
        $user = $config['user'] ?? 'root';
        $password = $config['password'] ?? '';
        $connection = new Connection(
            $this->buildDsn($config),
            is_string($user) ? $user : 'root',
            is_string($password) ? $password : ''
        );
        $connection->setEventDispatcher($eventDispatcher);

        return $connection;
    }

    #[Bean]
    public function attributeConverterRegistry(DateTimeFactoryInterface $dateTimeFactory): AttributeConverterRegistry
    {
        $registry = AttributeConverterRegistry::createDefault();
        $dateTimeConverter = new DateTimeConverter($dateTimeFactory);
        // 类型名用于按属性类型查找，类名用于 #[Convert(DateTimeConverter::class)] 显式标注
        $registry->register(\DateTimeInterface::class, $dateTimeConverter);
        $registry->register(DateTimeConverter::class, $dateTimeConverter);
        $registry->register(DateConverter::class, new DateConverter($dateTimeFactory));

        return $registry;
    }

    #[Bean]
    #[ConditionalOnMissingClass(Carbon::class)]
    public function dateTimeFactory(): DateTimeFactoryInterface
    {
        return new DateTimeFactory();
    }

    #[Bean]
    #[ConditionalOnClass(Carbon::class)]
    public function carbonDateTimeFactory(): DateTimeFactoryInterface
    {
        return new CarbonDateTimeFactory();
    }

    #[Bean]
    public function queryFactory(#[Inject('application.database.driver')] ?string $driver): QueryFactory
    {
        return new QueryFactory($driver ?? 'mysql');
    }

    #[Bean]
    #[ConditionalOnProperty('application.database.logging', hasValue: true)]
    public function logQueryEventListener(LoggerFactoryInterface $loggerFactory): LogStatementQuery
    {
        $listener = new LogStatementQuery();
        $listener->setLogger($loggerFactory->create(LogStatementQuery::class));

        return $listener;
    }

    /**
     * @param array<mixed> $config
     */
    protected function buildDsn(array $config): string
    {
        $driver = $config['driver'] ?? 'mysql';
        $name = $config['name'] ?? 'test';
        $host = $config['host'] ?? 'localhost';
        $port = $config['port'] ?? 3306;
        $dsn = sprintf(
            '%s:dbname=%s;host=%s;port=%d;',
            is_scalar($driver) ? (string) $driver : 'mysql',
            is_scalar($name) ? (string) $name : 'test',
            is_scalar($host) ? (string) $host : 'localhost',
            is_numeric($port) ? (int) $port : 3306
        );
        if (isset($config['charset'])) {
            $charset = $config['charset'];
            $dsn .= 'charset='.(is_scalar($charset) ? (string) $charset : '');
        }

        return $dsn;
    }

    /**
     * OpenTelemetry 的 DB 查询埋点（可选集成）.
     *
     * 埋点类与 otel 包同属被观测方：未安装 kuiper/otel 时整个 Bean 与监听器都不注册，
     * 因此 db 包不需要硬依赖 otel（只在 suggest 中声明）。
     */
    #[Bean]
    #[ConditionalOnClass(Telemetry::class)]
    public function traceDbQuery(Telemetry $telemetry, TelemetryMetrics $metrics): TraceDbQuery
    {
        return new TraceDbQuery($telemetry, $metrics);
    }

    /**
     * 开启 DB 埋点时把监听器挂到事件总线（application.listeners）.
     */
    private function registerOtelListener(): void
    {
        if (!class_exists(Telemetry::class)) {
            return;
        }
        if ('true' !== env('OTEL_ENABLED', 'false') || 'true' !== env('OTEL_INSTRUMENTATION_DB_ENABLED', 'true')) {
            return;
        }
        /** @var array<mixed> $listeners */
        $listeners = $this->config->get('application.listeners', []);
        $listeners = is_array($listeners) ? $listeners : [];
        if (!in_array(TraceDbQuery::class, $listeners, true)) {
            $listeners[] = TraceDbQuery::class;
            $this->config->set('application.listeners', $listeners);
        }
    }
}
