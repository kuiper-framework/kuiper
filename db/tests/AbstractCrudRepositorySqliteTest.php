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
use kuiper\db\AbstractCrudRepository;
use kuiper\db\attribute\Convert;
use kuiper\db\attribute\CreationTimestamp;
use kuiper\db\attribute\Embeddable;
use kuiper\db\attribute\Entity;
use kuiper\db\attribute\GeneratedValue;
use kuiper\db\attribute\Id;
use kuiper\db\attribute\NaturalId;
use kuiper\db\attribute\Repository;
use kuiper\db\attribute\Table;
use kuiper\db\attribute\UpdateTimestamp;
use kuiper\db\Connection;
use kuiper\db\converter\AttributeConverterRegistry;
use kuiper\db\converter\DateConverter;
use kuiper\db\converter\DateTimeConverter;
use kuiper\db\DateTimeFactory;
use kuiper\db\metadata\MetaModelFactory;
use kuiper\db\metadata\NamingStrategy;
use kuiper\db\QueryBuilder;
use kuiper\db\SingleConnectionPool;
use kuiper\db\StatementInterface;
use kuiper\reflection\ReflectionDocBlockFactory;
use PHPUnit\Framework\TestCase;

#[Entity]
#[Table('crud_users')]
class SqliteUser
{
    #[Id]
    #[GeneratedValue('AUTO')]
    public ?int $id = null;

    #[NaturalId]
    public string $name = '';

    public int $status = 0;

    #[Convert(\kuiper\db\converter\JsonConverter::class)]
    public array $meta = [];
}

#[Repository(SqliteUser::class)]
class SqliteUserRepository extends AbstractCrudRepository
{
}

#[Entity]
#[Table('crud_logs')]
class SqliteLog
{
    #[Id]
    #[GeneratedValue('AUTO')]
    public ?int $id = null;

    #[CreationTimestamp]
    #[Convert(DateConverter::class)]
    public ?\DateTimeImmutable $createdAt = null;

    #[UpdateTimestamp]
    public ?\DateTimeInterface $updatedAt = null;

    public string $message = '';
}

#[Repository(SqliteLog::class)]
class SqliteLogRepository extends AbstractCrudRepository
{
}

#[Embeddable]
class SqliteEmbedAddress
{
    /**
     * 非空 typed property 且没有默认值，未赋值时处于「未初始化」状态.
     */
    public string $city;

    public string $street = '';
}

#[Entity]
#[Table('crud_embed_users')]
class SqliteEmbedUser
{
    #[Id]
    #[GeneratedValue('AUTO')]
    public ?int $id = null;

    public SqliteEmbedAddress $address;
}

#[Repository(SqliteEmbedUser::class)]
class SqliteEmbedUserRepository extends AbstractCrudRepository
{
}

/**
 * AbstractCrudRepository 的真实 SQL 路径：插入/批量插入/查找/统计/更新/删除（SQLite 内存库）.
 *
 * 说明：命名占位符与 "?" 位置占位符两种绑定方式都在 SQLite 上真实执行，
 * 覆盖数组条件、Criteria 条件与批量更新的 CASE WHEN 路径。
 */
class AbstractCrudRepositorySqliteTest extends TestCase
{
    private SingleConnectionPool $pool;

    protected function setUp(): void
    {
        $this->pool = new SingleConnectionPool(new Connection('sqlite::memory:'));
        $this->pool->take()->getPdo()->exec(
            'CREATE TABLE crud_users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT,
                status INTEGER DEFAULT 0,
                meta TEXT
            )'
        );
        $this->pool->take()->getPdo()->exec(
            'CREATE TABLE crud_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                created_at TEXT,
                updated_at TEXT,
                message TEXT
            )'
        );
        $this->pool->take()->getPdo()->exec(
            'CREATE TABLE crud_embed_users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                city TEXT,
                street TEXT
            )'
        );
    }

    private function createUserRepository(): SqliteUserRepository
    {
        return new SqliteUserRepository(
            $this->createBuilder(),
            $this->createMetaModelFactory(),
            new DateTimeFactory()
        );
    }

    private function createLogRepository(): SqliteLogRepository
    {
        return new SqliteLogRepository(
            $this->createBuilder(),
            $this->createMetaModelFactory(),
            new DateTimeFactory()
        );
    }

    private function createEmbedRepository(): SqliteEmbedUserRepository
    {
        return new SqliteEmbedUserRepository(
            $this->createBuilder(),
            $this->createMetaModelFactory(),
            new DateTimeFactory()
        );
    }

    private function createBuilder(): QueryBuilder
    {
        $builder = new QueryBuilder($this->pool, new QueryFactory('sqlite'));
        $builder->setEventDispatcher(new \kuiper\event\NullEventDispatcher());

        return $builder;
    }

    private function createMetaModelFactory(): MetaModelFactory
    {
        $registry = AttributeConverterRegistry::createDefault();
        $dateTimeFactory = new DateTimeFactory();
        // 与 DbConfiguration::attributeConverterRegistry 保持一致的注册方式
        $registry->register(\DateTimeInterface::class, new DateTimeConverter($dateTimeFactory));
        $registry->register(DateConverter::class, new DateConverter($dateTimeFactory));

        return new MetaModelFactory($registry, new NamingStrategy(''), ReflectionDocBlockFactory::getInstance());
    }

    private static function makeUser(string $name, int $status = 0, array $meta = []): SqliteUser
    {
        $user = new SqliteUser();
        $user->name = $name;
        $user->status = $status;
        $user->meta = $meta;

        return $user;
    }

    public function testInsertAssignsGeneratedIdAndPersistsTheRow(): void
    {
        $repository = $this->createUserRepository();
        $user = self::makeUser('foo', 1);
        $repository->insert($user);

        $this->assertNotNull($user->id);
        $this->assertGreaterThan(0, $user->id);
        $this->assertSame(
            [['id' => $user->id, 'name' => 'foo', 'status' => 1, 'meta' => '[]']],
            $repository->query(fn (StatementInterface $stmt) => $stmt->where('id = :id', ['id' => $user->id]))
        );
    }

    public function testInsertRoundTripsJsonArrayColumn(): void
    {
        $repository = $this->createUserRepository();
        $user = self::makeUser('rich', 1, ['city' => 'hz', 'tags' => ['a', 'b']]);
        $repository->insert($user);

        $found = $repository->findAllBy(
            fn (StatementInterface $stmt) => $stmt->where('name = :name', ['name' => 'rich'])
        );

        $this->assertCount(1, $found);
        $this->assertSame(['city' => 'hz', 'tags' => ['a', 'b']], $found[0]->meta);
        $this->assertSame('rich', $found[0]->name);
        $this->assertSame(1, $found[0]->status);
    }

    public function testInsertFillsCreationAndUpdateTimestamps(): void
    {
        $repository = $this->createLogRepository();
        $log = new SqliteLog();
        $log->message = 'hello';
        $repository->insert($log);

        $this->assertInstanceOf(\DateTimeImmutable::class, $log->createdAt);
        $this->assertInstanceOf(\DateTimeInterface::class, $log->updatedAt);

        $row = $repository->query(
            fn (StatementInterface $stmt) => $stmt->where('id = :id', ['id' => $log->id])
        )[0];

        $this->assertSame($log->createdAt->format('Y-m-d'), $row['created_at']);
        $this->assertSame($log->updatedAt->format('Y-m-d H:i:s'), $row['updated_at']);
    }

    public function testSaveInsertsWhenIdIsMissing(): void
    {
        $repository = $this->createUserRepository();
        $user = self::makeUser('saved');
        $repository->save($user);

        $this->assertNotNull($user->id);
        $this->assertSame(
            1,
            $repository->count(fn (StatementInterface $stmt) => $stmt->where('name = :name', ['name' => 'saved']))
        );
    }

    public function testBatchInsertPersistsEveryRow(): void
    {
        $repository = $this->createUserRepository();
        $users = [self::makeUser('a'), self::makeUser('b', 2)];
        $repository->batchInsert($users);

        $this->assertSame(2, $repository->count(
            fn (StatementInterface $stmt) => $stmt->where('name in (:a, :b)', ['a' => 'a', 'b' => 'b'])
        ));
        $this->assertSame(
            [
                ['id' => 1, 'name' => 'a', 'status' => 0, 'meta' => '[]'],
                ['id' => 2, 'name' => 'b', 'status' => 2, 'meta' => '[]'],
            ],
            $repository->query(
                fn (StatementInterface $stmt) => $stmt->where('name in (:a, :b)', ['a' => 'a', 'b' => 'b'])
                    ->orderBy(['name' => 'ASC'])
            )
        );
    }

    public function testBatchInsertWithSingleEntityUsesInsertPath(): void
    {
        $repository = $this->createUserRepository();
        $user = self::makeUser('solo');
        $repository->batchInsert([$user]);

        $this->assertNotNull($user->id);
        $this->assertSame(
            1,
            $repository->count(fn (StatementInterface $stmt) => $stmt->where('id = :id', ['id' => $user->id]))
        );
    }

    public function testBatchInsertWithEmptyListReturnsEmptyArray(): void
    {
        $this->assertSame([], $this->createUserRepository()->batchInsert([]));
    }

    public function testFindFirstByReturnsMatchingEntity(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('foo', 1));
        $repository->insert(self::makeUser('bar', 2));

        $found = $repository->findFirstBy(
            fn (StatementInterface $stmt) => $stmt->where('status = :status', ['status' => 2])
        );

        $this->assertInstanceOf(SqliteUser::class, $found);
        $this->assertSame('bar', $found->name);
        $this->assertSame(2, $found->status);
    }

    public function testFindFirstByReturnsNullWhenNothingMatches(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('foo'));

        $this->assertNull(
            $repository->findFirstBy(fn (StatementInterface $stmt) => $stmt->where('status = :status', ['status' => 99]))
        );
    }

    public function testFindAllByReturnsMatchingEntities(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('a', 1));
        $repository->insert(self::makeUser('b', 1));
        $repository->insert(self::makeUser('c', 2));

        $found = $repository->findAllBy(
            fn (StatementInterface $stmt) => $stmt->where('status = :status', ['status' => 1])
        );

        $this->assertCount(2, $found);
        $this->assertContainsOnlyInstancesOf(SqliteUser::class, $found);
    }

    public function testCountCountsMatchingRows(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('a', 1));
        $repository->insert(self::makeUser('b', 1));
        $repository->insert(self::makeUser('c', 2));

        $this->assertSame(2, $repository->count(
            fn (StatementInterface $stmt) => $stmt->where('status = :status', ['status' => 1])
        ));
    }

    public function testQueryReturnsRawAssocRows(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('foo', 3));

        $rows = $repository->query(
            fn (StatementInterface $stmt) => $stmt->where('name = :name', ['name' => 'foo'])
        );

        $this->assertSame([['id' => 1, 'name' => 'foo', 'status' => 3, 'meta' => '[]']], $rows);
    }

    public function testUpdateBySetsColumnsForMatchingRows(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('a', 1));
        $repository->insert(self::makeUser('b', 1));
        $repository->insert(self::makeUser('c', 2));

        // UPDATE 的列占位符按列名生成（:status），WHERE 不能再用同名占位符，否则绑定互相覆盖
        $repository->updateBy(
            fn (StatementInterface $stmt) => $stmt->where('name in (:a, :b)', ['a' => 'a', 'b' => 'b']),
            ['status' => 42]
        );

        $this->assertSame(2, $repository->count(
            fn (StatementInterface $stmt) => $stmt->where('status = :status', ['status' => 42])
        ));
    }

    public function testUpdateByAcceptsCallableUpdate(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('a', 1));

        $repository->updateBy(
            fn (StatementInterface $stmt) => $stmt->where('name = :name', ['name' => 'a']),
            static fn (StatementInterface $stmt) => $stmt->cols(['status' => 7])
        );

        $this->assertSame(
            7,
            $repository->query(fn (StatementInterface $stmt) => $stmt->where('name = :name', ['name' => 'a']))[0]['status']
        );
    }

    public function testUpdateByAcceptsCallableUpdateSettingScalarValues(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('a', 1));
        $repository->insert(self::makeUser('b', 1));
        $repository->insert(self::makeUser('c', 2));

        // updateBy 的 callable 分支调 set()：aura/sqlquery 7.x 把 set() 的值参数收窄为
        // ?string，标量值必须走绑定层而不是内联进 SQL
        $repository->updateBy(
            fn (StatementInterface $stmt) => $stmt->where('name = :name', ['name' => 'a']),
            static fn (StatementInterface $stmt) => $stmt->set('status', 7)
        );
        $repository->updateBy(
            fn (StatementInterface $stmt) => $stmt->where('name = :name', ['name' => 'b']),
            static fn (StatementInterface $stmt) => $stmt->set('status', true)
        );
        $repository->updateBy(
            fn (StatementInterface $stmt) => $stmt->where('name = :name', ['name' => 'c']),
            static fn (StatementInterface $stmt) => $stmt->set('status', null)
        );

        $rows = $repository->query(
            fn (StatementInterface $stmt) => $stmt->where('name in (:a, :b, :c)', ['a' => 'a', 'b' => 'b', 'c' => 'c'])
        );
        $this->assertSame(
            ['a' => 7, 'b' => 1, 'c' => null],
            array_column($rows, 'status', 'name')
        );
    }

    public function testUpdateByWithArrayUpdateBindsBoolAndNullValues(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('a', 1));
        $repository->insert(self::makeUser('b', 1));

        // array 分支的值同样走绑定层：布尔值按 0/1 存，null 存 SQL NULL
        $repository->updateBy(
            fn (StatementInterface $stmt) => $stmt->where('name = :name', ['name' => 'a']),
            ['status' => true]
        );
        $repository->updateBy(
            fn (StatementInterface $stmt) => $stmt->where('name = :name', ['name' => 'b']),
            ['status' => null]
        );

        $rows = $repository->query(
            fn (StatementInterface $stmt) => $stmt->where('name in (:a, :b)', ['a' => 'a', 'b' => 'b'])
        );
        $this->assertSame(
            ['a' => 1, 'b' => null],
            array_column($rows, 'status', 'name')
        );
    }

    public function testUpdateByRejectsInvalidUpdateType(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('a', 1));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected array or callable, got string');

        $repository->updateBy(
            fn (StatementInterface $stmt) => $stmt->where('name = :name', ['name' => 'a']),
            'status = 42'
        );
    }

    public function testDeleteAllByRemovesOnlyMatchingRows(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('a', 1));
        $repository->insert(self::makeUser('b', 1));
        $repository->insert(self::makeUser('c', 2));

        $repository->deleteAllBy(
            fn (StatementInterface $stmt) => $stmt->where('status = :status', ['status' => 1])
        );

        $this->assertSame(1, $repository->count(
            fn (StatementInterface $stmt) => $stmt->where('status = :status', ['status' => 2])
        ));
    }

    public function testDeleteFirstByRemovesASingleRow(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('a', 1));
        $repository->insert(self::makeUser('b', 1));
        $repository->insert(self::makeUser('c', 1));

        $repository->deleteFirstBy(
            fn (StatementInterface $stmt) => $stmt->where('status = :status', ['status' => 1])
        );

        $this->assertSame(2, $repository->count(
            fn (StatementInterface $stmt) => $stmt->where('status = :status', ['status' => 1])
        ));
    }

    public function testFindAllByIdWithEmptyListReturnsEmptyArray(): void
    {
        $this->assertSame([], $this->createUserRepository()->findAllById([]));
    }

    public function testDeleteAllByIdWithEmptyListIsNoOp(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('a'));

        $repository->deleteAllById([]);

        $this->assertSame(1, $repository->count(
            fn (StatementInterface $stmt) => $stmt->where('name = :name', ['name' => 'a'])
        ));
    }

    public function testFindAllByNaturalIdWithEmptyListReturnsEmptyArray(): void
    {
        $this->assertSame([], $this->createUserRepository()->findAllByNaturalId([]));
    }

    public function testBatchUpdateWithEmptyListReturnsEmptyArray(): void
    {
        $this->assertSame([], $this->createUserRepository()->batchUpdate([]));
    }

    public function testBatchSaveWithEmptyListReturnsEmptyArray(): void
    {
        $this->assertSame([], $this->createUserRepository()->batchSave([]));
    }

    public function testInsertRejectsEntityOfAnotherClass(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected entity instance of '.SqliteUser::class.', got stdClass');

        $this->createUserRepository()->insert(new \stdClass());
    }

    public function testUpdateWithoutUniqueKeyIsRejected(): void
    {
        // SqliteLog 没有自然唯一键，id 未设置时无任何唯一键可用
        $repository = $this->createLogRepository();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unique key is not set');

        $repository->update(new SqliteLog());
    }

    public function testDeleteWithoutUniqueKeyIsRejected(): void
    {
        $repository = $this->createLogRepository();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('missing unique key');

        $repository->delete(new SqliteLog());
    }

    public function testFindFirstByRejectsEmptyArrayCondition(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Condition cannot be empty');

        $this->createUserRepository()->findFirstBy([]);
    }

    public function testFindFirstByRejectsScalarCondition(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected primary key, Got integer');

        $this->createUserRepository()->findFirstBy(1);
    }

    public function testGetLastStatementTracksTheLastExecutedStatement(): void
    {
        $repository = $this->createUserRepository();
        $user = self::makeUser('a');
        $repository->insert($user);

        $this->assertInstanceOf(StatementInterface::class, $repository->getLastStatement());
        $this->assertStringContainsString('INSERT INTO', $repository->getLastStatement()->getStatement());
    }

    public function testQueryBuilderAndMetaModelAreExposed(): void
    {
        $repository = $this->createUserRepository();

        $this->assertInstanceOf(QueryBuilder::class, $repository->getQueryBuilder());
        $this->assertSame('crud_users', $repository->getMetaModel()->getTable());
        $this->assertSame(['id', 'name', 'status', 'meta'], $repository->getMetaModel()->getColumnNames());
    }

    public function testFindByIdUsesPrimaryKeyLookup(): void
    {
        $repository = $this->createUserRepository();
        $foo = self::makeUser('foo', 1);
        $bar = self::makeUser('bar', 2);
        $repository->insert($foo);
        $repository->insert($bar);

        $found = $repository->findById($foo->id);

        $this->assertInstanceOf(SqliteUser::class, $found);
        $this->assertSame('foo', $found->name);
        $this->assertSame(1, $found->status);
        $this->assertNull($repository->findById(999));
    }

    public function testFindAllByIdAndDeleteByIdUsePrimaryKeyLookup(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('a', 1));
        $repository->insert(self::makeUser('b', 2));
        $repository->insert(self::makeUser('c', 3));

        $found = $repository->findAllById([1, 3]);

        $this->assertCount(2, $found);
        $this->assertSame(['a', 'c'], array_map(static fn (SqliteUser $user): string => $user->name, $found));

        $repository->deleteById(2);

        $this->assertSame(2, $repository->count(
            fn (StatementInterface $stmt) => $stmt->where('1 = 1')
        ));
    }

    public function testFindFirstByAndCountAcceptArrayConditions(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('a', 1));
        $repository->insert(self::makeUser('b', 2));

        $found = $repository->findFirstBy(['status' => 2]);

        $this->assertInstanceOf(SqliteUser::class, $found);
        $this->assertSame('b', $found->name);
        $this->assertSame(1, $repository->count(['status' => 1]));
    }

    public function testUpdateEntityByUniqueKey(): void
    {
        $repository = $this->createUserRepository();
        $user = self::makeUser('foo', 1);
        $repository->insert($user);

        $user->status = 42;
        $user->name = 'foo2';
        $repository->update($user);

        $rows = $repository->query(
            fn (StatementInterface $stmt) => $stmt->where('id = :id', ['id' => $user->id])
        );

        $this->assertSame([['id' => $user->id, 'name' => 'foo2', 'status' => 42, 'meta' => '[]']], $rows);
    }

    // --- updateByNaturalId：只凭唯一键定位（TODO #57） ---

    public function testUpdateByNaturalIdLocatesRowWithoutPrimaryKey(): void
    {
        $repository = $this->createUserRepository();
        $user = self::makeUser('foo', 1);
        $repository->insert($user);

        // 事件处理器/业务标识场景：实体只有唯一键，没有主键值
        $update = new SqliteUser();
        $update->name = 'foo';
        $update->status = 42;

        // 默认 update() 仍按原语义拒绝主键未赋值的实体（行为不变）
        try {
            $repository->update($update);
            $this->fail('update() must still reject an entity whose primary key is not assigned');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('is not assigned', $e->getMessage());
        }

        // 显式入口按 #[NaturalId] 定位，跳过主键卫语句
        $this->assertSame(1, $repository->updateByNaturalId($update));

        $this->assertSame(
            [['id' => $user->id, 'name' => 'foo', 'status' => 42, 'meta' => '[]']],
            $repository->query(fn (StatementInterface $stmt) => $stmt->where('id = :id', ['id' => $user->id]))
        );
    }

    public function testUpdateByNaturalIdLocatesRowEvenWhenPrimaryKeyIsAssigned(): void
    {
        // 主键与唯一键同时存在时，显式入口仍按唯一键定位（主键只作为普通列不参与 SET）
        $repository = $this->createUserRepository();
        $user = self::makeUser('foo', 1);
        $repository->insert($user);
        $other = self::makeUser('bar', 2);
        $repository->insert($other);

        $update = new SqliteUser();
        $update->id = 999;          // 与唯一键指向的行不一致的主键值
        $update->name = 'foo';
        $update->status = 42;

        $this->assertSame(1, $repository->updateByNaturalId($update));

        $rows = $repository->query(fn (StatementInterface $stmt) => $stmt->where('1 = 1')->orderBy(['id' => 'ASC']));
        $this->assertSame(
            [
                ['id' => $user->id, 'name' => 'foo', 'status' => 42, 'meta' => '[]'],
                ['id' => $other->id, 'name' => 'bar', 'status' => 2, 'meta' => '[]'],
            ],
            $rows
        );
    }

    public function testUpdateByNaturalIdReturnsZeroWhenUniqueKeyMisses(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('foo', 1));

        $update = new SqliteUser();
        $update->name = 'nobody';
        $update->status = 42;

        // 0 行更新可观测（update() 不返回行数，静默失败无法感知）
        $this->assertSame(0, $repository->updateByNaturalId($update));
    }

    public function testUpdateByNaturalIdRejectsEntityWithoutNaturalId(): void
    {
        // SqliteLog 没有 #[NaturalId] 属性，也没有可用的定位键
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Natural id of '.SqliteLog::class.' is not set');

        $this->createLogRepository()->updateByNaturalId(new SqliteLog());
    }

    public function testFindByNaturalId(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('foo', 1));
        $repository->insert(self::makeUser('bar', 2));

        $found = $repository->findByNaturalId(self::makeUser('bar'));

        $this->assertInstanceOf(SqliteUser::class, $found);
        $this->assertSame('bar', $found->name);
        $this->assertSame(2, $found->status);
    }

    public function testFindAllByNaturalId(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('foo', 1));
        $repository->insert(self::makeUser('bar', 2));

        $found = $repository->findAllByNaturalId([self::makeUser('foo'), self::makeUser('bar')]);

        $this->assertCount(2, $found);
        $this->assertSame(['foo', 'bar'], array_map(static fn (SqliteUser $user): string => $user->name, $found));
    }

    public function testBatchUpdatePersistsEveryEntity(): void
    {
        $repository = $this->createUserRepository();
        $a = self::makeUser('a', 1);
        $b = self::makeUser('b', 2);
        $untouched = self::makeUser('c', 3);
        $repository->insert($a);
        $repository->insert($b);
        $repository->insert($untouched);

        // SET 段是 CASE WHEN :i1 THEN :i2（命名占位符），WHERE 段是 in() 生成的 "?" 占位符
        $a->status = 11;
        $b->status = 22;
        $repository->batchUpdate([$a, $b]);

        $rows = $repository->query(
            fn (StatementInterface $stmt) => $stmt->where('1 = 1')->orderBy(['id' => 'ASC'])
        );

        $this->assertSame(
            [
                ['id' => $a->id, 'name' => 'a', 'status' => 11, 'meta' => '[]'],
                ['id' => $b->id, 'name' => 'b', 'status' => 22, 'meta' => '[]'],
                ['id' => $untouched->id, 'name' => 'c', 'status' => 3, 'meta' => '[]'],
            ],
            $rows
        );
    }

    public function testBatchUpdateKeepsNullColumnValuesUntouched(): void
    {
        // 原缺陷：batchUpdate 用 freeze($entity)（ignoreNull=true）收集列，
        // 缺失列被 `?? null` 回填成 NULL 写进 CASE 表达式，未赋值的 nullable
        // 字段会被批量更新静默清空，而单条 update() 的语义是跳过 null 列不改库
        $repository = $this->createLogRepository();
        $a = new SqliteLog();
        $a->message = 'a';
        $b = new SqliteLog();
        $b->message = 'b';
        $repository->batchInsert([$a, $b]);
        $this->assertInstanceOf(\DateTimeImmutable::class, $createdAtB = $b->createdAt);

        // createdAt 置为 null 表示「未赋值」，期望与单条 update 一致：保持列原值
        $b->createdAt = null;
        $a->message = 'a2';
        $repository->batchUpdate([$a, $b]);

        $rows = $repository->query(fn (StatementInterface $stmt) => $stmt->where('1 = 1')->orderBy(['id' => 'ASC']));
        $this->assertSame('a2', $rows[0]['message']);
        $this->assertSame($createdAtB->format('Y-m-d'), $rows[1]['created_at']);
    }

    public function testSaveUpdatesExistingEntity(): void
    {
        $repository = $this->createUserRepository();
        $user = self::makeUser('foo', 1);
        $repository->insert($user);

        $user->status = 7;
        $repository->save($user);

        $this->assertSame(
            7,
            $repository->query(
                fn (StatementInterface $stmt) => $stmt->where('id = :id', ['id' => $user->id])
            )[0]['status']
        );
    }

    public function testUpdateByWithEmbeddableValueTreatsUninitializedChildAsNull(): void
    {
        $repository = $this->createEmbedRepository();
        $user = new SqliteEmbedUser();
        $user->address = new SqliteEmbedAddress();
        $repository->insert($user);

        // 内嵌对象的 city 未赋值：按 null 处理，不能抛 Error
        $repository->updateBy(
            fn (StatementInterface $stmt) => $stmt->where('id = :id', ['id' => $user->id]),
            ['address' => new SqliteEmbedAddress()]
        );

        $row = $repository->query(
            fn (StatementInterface $stmt) => $stmt->where('id = :id', ['id' => $user->id])
        )[0];

        $this->assertNull($row['city']);
        $this->assertSame('', $row['street']);
    }

    public function testUpdateEntityWithEmbeddableHavingUninitializedChild(): void
    {
        $repository = $this->createEmbedRepository();
        $user = new SqliteEmbedUser();
        $user->address = new SqliteEmbedAddress();
        $repository->insert($user);

        $user->address->street = 'Road';
        $repository->update($user);

        $row = $repository->query(
            fn (StatementInterface $stmt) => $stmt->where('id = :id', ['id' => $user->id])
        )[0];

        $this->assertNull($row['city']);
        $this->assertSame('Road', $row['street']);
    }
}
