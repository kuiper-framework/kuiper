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

namespace kuiper\db\tests;

use Aura\SqlQuery\QueryFactory;
use kuiper\db\DbConfiguration;
use kuiper\db\converter\DateTimeConverter;
use kuiper\db\metadata\NamingStrategy;
use kuiper\db\metadata\NamingStrategyInterface;
use kuiper\db\otel\TraceDbQuery;
use kuiper\helper\Config;
use kuiper\otel\Telemetry;
use kuiper\otel\TelemetryMetrics;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use PHPUnit\Framework\TestCase;

/**
 * 数据库配置：application.database.* 默认值来自 DB_* 环境变量，
 * 命名策略带表前缀，QueryFactory 按 driver 分支.
 */
class DbConfigurationTest extends TestCase
{
    /**
     * @var array<string, string|false>
     */
    private array $envBackup = [];

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            if (false === $value) {
                unset($_ENV[$name], $_SERVER[$name]);
                putenv($name);
            } else {
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;
                putenv($name.'='.$value);
            }
        }
        $this->envBackup = [];
    }

    /**
     * OTel 埋点 Bean 不依赖 LoggerInterface 绑定：未注册 LoggerConfiguration
     * 的容器编译期拿不到 logger，必须以 NullLogger 兜底（此前硬依赖会让
     * 这类应用容器编译失败）.
     */
    public function testTraceDbQueryBeanWorksWithoutLoggerBinding(): void
    {
        $telemetry = new Telemetry(false, null, null, null, TraceContextPropagator::getInstance());

        $configuration = new DbConfiguration();
        $listener = $configuration->traceDbQuery($telemetry, new TelemetryMetrics($telemetry), null);

        $this->assertInstanceOf(TraceDbQuery::class, $listener);

        $readLogger = \Closure::bind(static fn ($obj) => $obj->logger, null, TraceDbQuery::class);
        $this->assertInstanceOf(\Psr\Log\NullLogger::class, $readLogger($listener));
    }

    public function testDefinitionsMapCoreInterfaces(): void
    {
        $definitions = $this->createConfiguration()->getDefinitions();

        $this->assertArrayHasKey(\kuiper\db\QueryBuilderInterface::class, $definitions);
        $this->assertArrayHasKey(\kuiper\db\metadata\MetaModelFactoryInterface::class, $definitions);
        $this->assertArrayHasKey(\kuiper\db\TransactionManagerInterface::class, $definitions);
    }

    public function testDefaultDatabaseConfigIsMerged(): void
    {
        $this->clearDbEnv();

        $config = Config::create([]);
        $configuration = new DbConfiguration();
        $configuration->setConfig($config);
        $configuration->getDefinitions();

        $database = $config->get('application.database');

        $this->assertSame('mysql', $database['driver']);
        $this->assertSame('localhost', $database['host']);
        $this->assertSame(3306, $database['port']);
        $this->assertSame('utf8mb4', $database['charset']);
        $this->assertFalse($database['logging']);
    }

    public function testDatabaseConfigIsReadFromEnvironment(): void
    {
        $this->setDbEnv([
            'DB_DRIVER' => 'pgsql',
            'DB_HOST' => '10.0.0.1',
            'DB_PORT' => '5433',
            'DB_NAME' => 'mydb',
            'DB_USER' => 'me',
            'DB_PASSWORD' => 'secret',
            'DB_TABLE_PREFIX' => 'pfx_',
            'DB_LOGGING' => 'true',
        ]);

        $config = Config::create([]);
        $configuration = new DbConfiguration();
        $configuration->setConfig($config);
        $configuration->getDefinitions();

        $database = $config->get('application.database');

        $this->assertSame('pgsql', $database['driver']);
        $this->assertSame('10.0.0.1', $database['host']);
        $this->assertSame(5433, $database['port']);
        $this->assertSame('mydb', $database['name']);
        $this->assertSame('me', $database['user']);
        $this->assertSame('secret', $database['password']);
        $this->assertSame('pfx_', $database['table_prefix']);
        $this->assertTrue($database['logging']);
    }

    public function testExistingConfigIsNotOverwrittenByDefaults(): void
    {
        $this->setDbEnv(['DB_DRIVER' => 'pgsql']);

        $config = Config::create(['application' => ['database' => ['driver' => 'mysql']]]);
        $configuration = new DbConfiguration();
        $configuration->setConfig($config);
        $configuration->getDefinitions();

        $this->assertSame('mysql', $config->get('application.database.driver'));
    }

    public function testNamingStrategyBeanUsesTablePrefix(): void
    {
        $strategy = $this->createConfiguration()->namingStrategy('pre_');

        $this->assertInstanceOf(NamingStrategyInterface::class, $strategy);
        $this->assertInstanceOf(NamingStrategy::class, $strategy);

        $context = new \kuiper\db\metadata\NamingContext();
        $context->setEntityClass(new \ReflectionClass(DbConfigurationTestEntity::class));

        $this->assertSame('pre_db_configuration_test_entity', $strategy->toTableName($context));
    }

    public function testNamingStrategyBeanDefaultsToEmptyPrefix(): void
    {
        $strategy = $this->createConfiguration()->namingStrategy(null);

        $context = new \kuiper\db\metadata\NamingContext();
        $context->setEntityClass(new \ReflectionClass(DbConfigurationTestEntity::class));

        $this->assertSame('db_configuration_test_entity', $strategy->toTableName($context));
    }

    public function testQueryFactoryUsesMysqlByDefault(): void
    {
        $factory = $this->createConfiguration()->queryFactory(null);

        $this->assertInstanceOf(QueryFactory::class, $factory);
        $this->assertInstanceOf(\Aura\SqlQuery\Mysql\Select::class, $factory->newSelect());
    }

    public function testQueryFactoryFollowsDriver(): void
    {
        $configuration = $this->createConfiguration();

        $this->assertInstanceOf(\Aura\SqlQuery\Mysql\Select::class, $configuration->queryFactory('mysql')->newSelect());
        $this->assertInstanceOf(\Aura\SqlQuery\Pgsql\Select::class, $configuration->queryFactory('pgsql')->newSelect());
        $this->assertInstanceOf(\Aura\SqlQuery\Sqlite\Select::class, $configuration->queryFactory('sqlite')->newSelect());
    }

    public function testAttributeConverterRegistryRegistersDateTimeConverterByTypeAndClassName(): void
    {
        // #[Convert(DateTimeConverter::class)] 按类名查注册表，转换器需同时注册在自身类名下
        $registry = $this->createConfiguration()->attributeConverterRegistry(new \kuiper\db\DateTimeFactory());

        $this->assertInstanceOf(DateTimeConverter::class, $registry->get(\DateTimeInterface::class));
        $this->assertInstanceOf(DateTimeConverter::class, $registry->get(DateTimeConverter::class));
    }

    public function testDsnIsBuiltFromDatabaseConfig(): void
    {
        $dsn = $this->invokeBuildDsn([
            'driver' => 'mysql',
            'name' => 'testdb',
            'host' => '127.0.0.1',
            'port' => 3307,
            'charset' => 'utf8mb4',
        ]);

        $this->assertSame('mysql:dbname=testdb;host=127.0.0.1;port=3307;charset=utf8mb4', $dsn);
    }

    public function testDsnFallsBackToDefaultValues(): void
    {
        $this->assertSame('mysql:dbname=test;host=localhost;port=3306;', $this->invokeBuildDsn([]));
    }

    public function testDsnIgnoresNonScalarValues(): void
    {
        $dsn = $this->invokeBuildDsn([
            'driver' => null,
            'name' => null,
            'host' => null,
            'port' => 'not-a-port',
        ]);

        $this->assertSame('mysql:dbname=test;host=localhost;port=3306;', $dsn);
    }

    public function testDsnWithoutCharsetHasNoCharsetSegment(): void
    {
        $dsn = $this->invokeBuildDsn(['driver' => 'pgsql', 'name' => 'db', 'host' => 'h', 'port' => 5432]);

        $this->assertSame('pgsql:dbname=db;host=h;port=5432;', $dsn);
    }

    private function createConfiguration(): DbConfiguration
    {
        $configuration = new DbConfiguration();
        $configuration->setConfig(Config::create([]));

        return $configuration;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function invokeBuildDsn(array $config): string
    {
        $method = new \ReflectionMethod(DbConfiguration::class, 'buildDsn');
        $method->setAccessible(true);

        return $method->invoke($this->createConfiguration(), $config);
    }

    /**
     * @param array<string, string> $values
     */
    private function setDbEnv(array $values): void
    {
        foreach ($values as $name => $value) {
            $this->envBackup[$name] ??= $_ENV[$name] ?? false;
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
            putenv($name.'='.$value);
        }
    }

    private function clearDbEnv(): void
    {
        foreach (['DB_DRIVER', 'DB_HOST', 'DB_PORT', 'DB_USER', 'DB_PASSWORD', 'DB_PASS', 'DB_NAME', 'DB_CHARSET', 'DB_TABLE_PREFIX', 'DB_LOGGING'] as $name) {
            $this->envBackup[$name] ??= $_ENV[$name] ?? false;
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
        }
    }
}

class DbConfigurationTestEntity
{
}
