# 数据库测试

## 测试概述

数据库层的测试分三类：

- **实体映射与转换**: 纯内存测试（元数据解析、转换器），无需数据库
- **SQL 生成**: SQLite 内存库验证生成的 SQL 与执行结果（框架自身测试即用此法）
- **仓储行为**: SQLite 内存库跑真实 CRUD 流程

框架自身测试（`db/tests/`）大量使用 SQLite（`ConnectionSqliteTest` / `AbstractCrudRepositorySqliteTest` / `QueryBuilderSqliteTest` / `StatementSqliteTest`），业务项目可以照搬这套方法——不依赖 MySQL 环境的单测比集成环境测试快一个量级。

## 用 SQLite 内存库测仓储

```php
<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\User;
use App\Repository\UserRepository;
use kuiper\db\Connection;
use kuiper\db\DateTimeFactory;
use kuiper\db\QueryBuilder;
use kuiper\db\SingleConnectionPool;
use kuiper\db\converter\AttributeConverterRegistry;
use kuiper\db\metadata\MetaModelFactory;
use kuiper\db\metadata\NamingStrategy;
use kuiper\event\NullEventDispatcher;
use kuiper\reflection\ReflectionDocBlockFactory;
use PHPUnit\Framework\TestCase;

class UserRepositoryTest extends TestCase
{
    private UserRepository $repository;

    protected function setUp(): void
    {
        // 内存 SQLite：每个测试一个全新库
        $connection = new Connection('sqlite::memory:', 'user', '');
        $connection->connectToDatabase();
        $connection->exec('CREATE TABLE users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_name TEXT NOT NULL,
            email TEXT NOT NULL,
            created_at TEXT,
            updated_at TEXT
        )');

        $builder = new QueryBuilder(new SingleConnectionPool($connection), new \Aura\SqlQuery\QueryFactory('sqlite'));
        $builder->setEventDispatcher(new NullEventDispatcher());

        $metaModelFactory = new MetaModelFactory(
            AttributeConverterRegistry::createDefault(new DateTimeFactory()),
            new NamingStrategy(''),
            ReflectionDocBlockFactory::getInstance()
        );

        $this->repository = new UserRepository($builder, $metaModelFactory, new DateTimeFactory());
    }

    public function testInsertAndFindBack(): void
    {
        $user = new User();
        $user->setUserName('alice');
        $user->setEmail('alice@example.com');

        $inserted = $this->repository->insert($user);

        $found = $this->repository->findById($inserted->getId());
        $this->assertNotNull($found);
        $this->assertSame('alice', $found->getUserName());
    }
}
```

要点：

- `sqlite::memory:` 每条连接一个独立库，测试间天然隔离
- MetaModel 从仓储类解析（`createFromRepository()`），实体属性改动会直接反映到测试
- MySQL 方言差异（如 `AUTOINCREMENT` 语法）在 SQL 生成测试里用对应方言的 `QueryFactory` 覆盖

## 测试 Criteria 与 SQL 生成

`Criteria` 组合、别名、过滤器等纯对象行为直接断言；SQL 文本用 PlaceholderNormalizer（框架测试工具，见 `db/tests/PlaceholderNormalizerTrait.php`）归一化占位符后比较：

```php
<?php

declare(strict_types=1);

use kuiper\db\Criteria;
use kuiper\db\criteria\Sort;
use PHPUnit\Framework\TestCase;

class UserQueryTest extends TestCase
{
    public function testComposesConditions(): void
    {
        $criteria = Criteria::create()
            ->where('status', 'ACTIVE')
            ->in('dept_id', [1, 2])
            ->orderBy(['id' => Sort::DESC])
            ->limit(10);

        // getBindValues() 只收录等值条件；getNamedBindValues() 收录全部具名条件
        $this->assertSame('ACTIVE', $criteria->getBindValues()['status']);
        $this->assertSame([1, 2], $criteria->getNamedBindValues()['dept_id']);
        $this->assertSame(10, $criteria->getLimit());
    }
}
```

## 测试类型转换

转换器测试直接构造 `ColumnInterface` 或用注册表断言查找结果（参照 `db/tests/converter/AttributeConverterRegistryTest.php`）。`ColumnInterface` 最简单的构造方式是 stub 类型信息——转换器只读 `getType()`：

```php
<?php

declare(strict_types=1);

use kuiper\db\converter\AttributeConverterRegistry;
use kuiper\db\DateTimeFactory;
use kuiper\db\metadata\ColumnInterface;
use kuiper\reflection\ReflectionType;
use PHPUnit\Framework\TestCase;

class EnumConverterTest extends TestCase
{
    public function testBackedEnumRoundTrip(): void
    {
        $registry = AttributeConverterRegistry::createDefault(new DateTimeFactory());
        $converter = $registry->get(\UnitEnum::class);
        $column = $this->createOrderStatusColumn();

        $columnValue = $converter->convertToDatabaseColumn(OrderStatus::Paid, $column);
        $this->assertSame('paid', $columnValue);

        $enum = $converter->convertToEntityAttribute($columnValue, $column);
        $this->assertSame(OrderStatus::Paid, $enum);
    }

    public function testInvalidValueThrows(): void
    {
        $registry = AttributeConverterRegistry::createDefault(new DateTimeFactory());
        $converter = $registry->get(\UnitEnum::class);

        $this->expectException(\InvalidArgumentException::class);
        $converter->convertToEntityAttribute('deleted', $this->createOrderStatusColumn());
    }

    private function createOrderStatusColumn(): ColumnInterface
    {
        $column = $this->createStub(ColumnInterface::class);
        $column->method('getType')->willReturn(ReflectionType::parse(OrderStatus::class));

        return $column;
    }
}
```

要覆盖「元数据解析 → 转换器选择」的真实链路时，也可以从实体元数据取真实列：`$metaModel->getProperty('status')->getColumns()[0]`（`MetaModel` 的构建见上文仓储测试一节）。

枚举的读写对称语义（PDO 把 int 列读成字符串时的归一化）是转换器最值得测的行为。

## 测试事务

事务语义（提交 / 回滚 / 死锁翻译）用 SQLite 内存库覆盖：

```php
<?php

declare(strict_types=1);

use kuiper\db\PooledTransactionManager;
use kuiper\db\SingleConnectionPool;
use PHPUnit\Framework\TestCase;

class OrderTransactionTest extends TestCase
{
    public function testRollbackOnException(): void
    {
        $connection = /* SQLite 内存连接 */;
        $manager = new PooledTransactionManager(new SingleConnectionPool($connection));

        try {
            $manager->transaction(function () use ($repository): void {
                $repository->insert($order);
                throw new \RuntimeException('boom');
            });
            $this->fail('expected exception');
        } catch (\RuntimeException) {
            // 回滚后查不到插入的数据
            $this->assertNull($repository->findById($orderId));
        }
    }
}
```

## 测试最佳实践

### 1. 单测用 SQLite，集成测用真实方言

SQLite 覆盖业务逻辑（映射、条件组合、事务语义）；MySQL / pgsql 特有行为（方言 SQL、自增回填差异、锁行为）放在连真实库的集成测试里（标注 group 跳过或独立 CI job）。

### 2. 元数据解析失败要显式测试

实体属性写错（`#[Convert]` 未注册、嵌入类缺 `#[Embeddable]`）在首次使用仓储时才抛 `MetaModelException`。给每个实体加一条「元数据能解析」的冒烟测试（`getMetaModel()` 不抛异常），把映射错误拦在部署前。

### 3. 分片查询条件测试锁定「必须含分片键」

分片仓储的核心约束（缺分片键抛异常、分片键多值抛异常）用 `checkShardFields` 的行为测试锁定——这些约束是数据正确性的边界，业务方改查询时最容易踩。

## 下一步

- [CRUD 仓储](crud-repository) - 仓储方法语义
- [类型转换](converters) - 转换器行为
- [分片](sharding) - 路由约束
