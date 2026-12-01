<?php

declare(strict_types=1);

namespace kuiper\integration\db;

use Aura\SqlQuery\QueryFactory;
use kuiper\db\attribute\Convert;
use kuiper\db\attribute\CreationTimestamp;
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
use kuiper\db\event\StatementQueriedEvent;
use kuiper\db\metadata\MetaModelFactory;
use kuiper\db\metadata\NamingStrategy;
use kuiper\db\QueryBuilder;
use kuiper\db\SingleConnectionPool;
use kuiper\db\StatementInterface;
use kuiper\reflection\ReflectionDocBlockFactory;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

#[Entity]
#[Table('integration_users')]
class IntegrationUser
{
    #[Id]
    #[GeneratedValue('AUTO')]
    public ?int $id = null;

    #[NaturalId]
    public string $name = '';

    public int $status = 0;

    #[Convert(\kuiper\db\converter\JsonConverter::class)]
    public array $meta = [];

    #[CreationTimestamp]
    #[Convert(DateConverter::class)]
    public ?\DateTimeImmutable $createdAt = null;

    #[UpdateTimestamp]
    public ?\DateTimeInterface $updatedAt = null;
}

#[Repository(IntegrationUser::class)]
class IntegrationUserRepository extends \kuiper\db\AbstractCrudRepository
{
}

/**
 * 记录派发事件的桩 dispatcher.
 */
class SpyEventDispatcher implements EventDispatcherInterface
{
    /** @var list<object> */
    public array $events = [];

    public function dispatch(object $event): object
    {
        $this->events[] = $event;

        return $event;
    }
}

/**
 * MySQL / PostgreSQL 双库集成测试的共享用例.
 *
 * 真实执行（非 mock）：连接、事务、QueryBuilder 生成 SQL 的执行，
 * 以及 AbstractCrudRepository 的 CRUD 全路径（含 v0.9 的主键校验行为）。
 *
 * 环境变量（不设置时用默认值，连不上数据库则整类 skip）：
 * - KUIPER_TEST_MYSQL_DSN / _USER / _PASS
 * - KUIPER_TEST_PGSQL_DSN / _USER / _PASS
 */
abstract class AbstractDatabaseIntegrationTestCase extends TestCase
{
    protected SingleConnectionPool $pool;

    protected SpyEventDispatcher $dispatcher;

    protected function setUp(): void
    {
        $connection = new Connection($this->getDsn(), $this->getUsername(), $this->getPassword());
        try {
            $connection->connectToDatabase();
        } catch (\PDOException $e) {
            $this->markTestSkipped(sprintf(
                '%s 不可用（%s）。可用 docker compose -f tests/integration/db/docker-compose.yml up -d 启动测试库，'
                .'或通过 KUIPER_TEST_* 环境变量指定连接',
                $this->getDriver(),
                $e->getMessage()
            ));
        }

        $this->pool = new SingleConnectionPool($connection);
        $this->dispatcher = new SpyEventDispatcher();
        $this->createTables($this->pool->take()->getPdo());
    }

    protected function tearDown(): void
    {
        if (isset($this->pool)) {
            $this->pool->take()->disconnect();
        }
    }

    /**
     * PDO 驱动名（mysql / pgsql），同时用于 aura/sqlquery 方言选择.
     */
    abstract protected function getDriver(): string;

    abstract protected function getDsn(): string;

    abstract protected function getUsername(): string;

    abstract protected function getPassword(): string;

    /**
     * 每次测试前重建干净表结构.
     */
    abstract protected function createTables(\PDO $pdo): void;

    protected function createUserRepository(): IntegrationUserRepository
    {
        return new IntegrationUserRepository($this->createBuilder(), $this->createMetaModelFactory(), new DateTimeFactory());
    }

    protected function createBuilder(): QueryBuilder
    {
        $builder = new QueryBuilder($this->pool, new QueryFactory($this->getDriver()));
        $builder->setEventDispatcher($this->dispatcher);

        return $builder;
    }

    protected function createMetaModelFactory(): MetaModelFactory
    {
        $registry = AttributeConverterRegistry::createDefault();
        $dateTimeFactory = new DateTimeFactory();
        // 与 DbConfiguration::attributeConverterRegistry 保持一致的注册方式
        $registry->register(\DateTimeInterface::class, new DateTimeConverter($dateTimeFactory));
        $registry->register(DateConverter::class, new DateConverter($dateTimeFactory));

        return new MetaModelFactory($registry, new NamingStrategy(''), ReflectionDocBlockFactory::getInstance());
    }

    protected static function makeUser(string $name, int $status = 0, array $meta = []): IntegrationUser
    {
        $user = new IntegrationUser();
        $user->name = $name;
        $user->status = $status;
        $user->meta = $meta;

        return $user;
    }

    /* ------------------------------------------------------------
     * Connection / PDO 层
     * ---------------------------------------------------------- */

    public function testPdoRoundTripPersistsRow(): void
    {
        $pdo = $this->pool->take()->getPdo();
        $stmt = $pdo->prepare('INSERT INTO integration_users (name, status) VALUES (:name, :status)');
        $stmt->execute(['name' => 'direct', 'status' => 7]);

        $row = $pdo->query('SELECT name, status FROM integration_users')->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $this->assertSame('direct', $row['name']);
        $this->assertEquals(7, $row['status']);
    }

    public function testTransactionCommitPersistsAndRollbackReverts(): void
    {
        $connection = $this->pool->take();
        $pdo = $connection->getPdo();

        $connection->beginTransaction();
        $pdo->exec("INSERT INTO integration_users (name, status) VALUES ('tx-commit', 1)");
        $connection->commit();
        $this->assertSame(1, (int) $pdo->query("SELECT count(*) FROM integration_users WHERE name = 'tx-commit'")->fetchColumn());

        $connection->beginTransaction();
        $pdo->exec("INSERT INTO integration_users (name, status) VALUES ('tx-rollback', 1)");
        $connection->rollBack();
        $this->assertSame(0, (int) $pdo->query("SELECT count(*) FROM integration_users WHERE name = 'tx-rollback'")->fetchColumn());
    }

    /* ------------------------------------------------------------
     * QueryBuilder 层：生成 SQL 真实执行
     * ---------------------------------------------------------- */

    public function testQueryBuilderInsertSelectUpdateDeleteRoundTrip(): void
    {
        $builder = $this->createBuilder();

        $insert = $builder->insert('integration_users')->cols(['name' => 'qb', 'status' => 1]);
        $this->assertTrue($insert->execute());

        $rows = $builder->from('integration_users')
            ->select('name', 'status')
            ->where('name = :name', ['name' => 'qb'])
            ->query()
            ->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $rows);
        $this->assertSame('qb', $rows[0]['name']);
        $this->assertEquals(1, $rows[0]['status']);

        $builder->update('integration_users')
            ->cols(['status' => 9])
            ->where('name = :name', ['name' => 'qb'])
            ->execute();
        $updated = $builder->from('integration_users')
            ->select('status')
            ->where('name = :name', ['name' => 'qb'])
            ->query()
            ->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertEquals(9, $updated[0]['status']);

        $builder->delete('integration_users')
            ->where('name = :name', ['name' => 'qb'])
            ->execute();
        $this->assertCount(0, $builder->from('integration_users')->select('*')->query()->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function testQueryBuilderDispatchesSqlEvents(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('events', 1));
        $repository->findAllBy(fn (StatementInterface $stmt) => $stmt->where('name = :name', ['name' => 'events']));

        $queried = array_filter($this->dispatcher->events, fn (object $e): bool => $e instanceof StatementQueriedEvent);
        $this->assertNotEmpty($queried, '查询路径应派发 StatementQueriedEvent');
    }

    /* ------------------------------------------------------------
     * AbstractCrudRepository CRUD 全路径
     * ---------------------------------------------------------- */

    public function testInsertAssignsAutoIncrementId(): void
    {
        $repository = $this->createUserRepository();
        $user = $repository->insert(self::makeUser('foo', 1));

        $this->assertNotNull($user->id);
        $this->assertGreaterThan(0, $user->id);
        $this->assertTrue($repository->existsById($user->id));
    }

    public function testInsertRoundTripsJsonColumn(): void
    {
        $repository = $this->createUserRepository();
        $user = $repository->insert(self::makeUser('json', 1, ['role' => 'admin', 'tags' => ['a', 'b']]));

        $found = $repository->findById($user->id);
        $this->assertNotNull($found);
        $this->assertSame(['role' => 'admin', 'tags' => ['a', 'b']], $found->meta);
    }

    public function testInsertFillsTimestamps(): void
    {
        $repository = $this->createUserRepository();
        $user = $repository->insert(self::makeUser('ts'));

        $this->assertInstanceOf(\DateTimeImmutable::class, $user->createdAt);
        $this->assertInstanceOf(\DateTimeInterface::class, $user->updatedAt);

        $found = $repository->findById($user->id);
        $this->assertNotNull($found);
        $this->assertInstanceOf(\DateTimeImmutable::class, $found->createdAt);
        $this->assertInstanceOf(\DateTimeInterface::class, $found->updatedAt);
    }

    public function testSaveInsertsWhenIdUnsetAndUpdatesWhenAssigned(): void
    {
        $repository = $this->createUserRepository();

        $user = $repository->save(self::makeUser('save', 1));
        $this->assertNotNull($user->id);

        $user->status = 42;
        $repository->save($user);

        $found = $repository->findById($user->id);
        $this->assertNotNull($found);
        $this->assertSame(42, $found->status);
        $this->assertSame(1, $repository->count(fn (StatementInterface $stmt) => $stmt->where('1=1')));
    }

    public function testBatchInsertAssignsSequentialIds(): void
    {
        $repository = $this->createUserRepository();
        [$a, $b, $c] = $repository->batchInsert([
            self::makeUser('batch-a', 1),
            self::makeUser('batch-b', 2),
            self::makeUser('batch-c', 3),
        ]);

        $this->assertNotNull($a->id);
        $this->assertNotNull($b->id);
        $this->assertNotNull($c->id);
        $this->assertSame($a->id + 1, $b->id);
        $this->assertSame($a->id + 2, $c->id);

        $this->assertSame(3, $repository->count(fn (StatementInterface $stmt) => $stmt->where('1=1')));
        $this->assertSame('batch-c', $repository->findById($c->id)?->name);
    }

    public function testBatchUpdateRewritesAllRows(): void
    {
        $repository = $this->createUserRepository();
        $users = $repository->batchInsert([
            self::makeUser('bu-a', 1),
            self::makeUser('bu-b', 2),
        ]);
        foreach ($users as $i => $user) {
            $user->status = 100 + $i;
        }
        $repository->batchUpdate($users);

        foreach ($users as $i => $user) {
            $found = $repository->findById($user->id);
            $this->assertNotNull($found);
            $this->assertSame(100 + $i, $found->status);
        }
    }

    public function testFindFirstByFindAllByAndCount(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('a', 1));
        $repository->insert(self::makeUser('b', 1));
        $repository->insert(self::makeUser('c', 2));

        $found = $repository->findFirstBy(
            fn (StatementInterface $stmt) => $stmt->where('status = :status', ['status' => 2])
        );
        $this->assertInstanceOf(IntegrationUser::class, $found);
        $this->assertSame('c', $found->name);

        $this->assertNull(
            $repository->findFirstBy(fn (StatementInterface $stmt) => $stmt->where('status = :status', ['status' => 99]))
        );

        $all = $repository->findAllBy(fn (StatementInterface $stmt) => $stmt->where('status = :status', ['status' => 1]));
        $this->assertCount(2, $all);
        $this->assertContainsOnlyInstancesOf(IntegrationUser::class, $all);

        $this->assertSame(2, $repository->count(fn (StatementInterface $stmt) => $stmt->where('status = :status', ['status' => 1])));
    }

    public function testQueryReturnsRawAssocRows(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('raw', 3));

        $rows = $repository->query(
            fn (StatementInterface $stmt) => $stmt->where('name = :name', ['name' => 'raw'])
        );

        $this->assertCount(1, $rows);
        $this->assertSame('raw', $rows[0]['name']);
        // pgsql 的 int 列默认返回 string，这里只做弱比较
        $this->assertEquals(3, $rows[0]['status']);
    }

    public function testUpdateByWithArrayAndCallableUpdate(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('a', 1));
        $repository->insert(self::makeUser('b', 1));
        $repository->insert(self::makeUser('c', 2));

        $repository->updateBy(
            fn (StatementInterface $stmt) => $stmt->where('name in (:a, :b)', ['a' => 'a', 'b' => 'b']),
            ['status' => 42]
        );
        $this->assertSame(2, $repository->count(fn (StatementInterface $stmt) => $stmt->where('status = :status', ['status' => 42])));

        $repository->updateBy(
            fn (StatementInterface $stmt) => $stmt->where('name = :name', ['name' => 'c']),
            fn (StatementInterface $stmt) => $stmt->set('status', 7)
        );
        $this->assertSame(7, $repository->findFirstBy(fn (StatementInterface $stmt) => $stmt->where('name = :name', ['name' => 'c']))?->status);
    }

    public function testDeleteAllByAndDeleteFirstBy(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('a', 1));
        $repository->insert(self::makeUser('b', 1));
        $repository->insert(self::makeUser('c', 2));

        $repository->deleteFirstBy(fn (StatementInterface $stmt) => $stmt->where('status = :status', ['status' => 1]));
        $this->assertSame(1, $repository->count(fn (StatementInterface $stmt) => $stmt->where('status = :status', ['status' => 1])));

        $repository->deleteAllBy(fn (StatementInterface $stmt) => $stmt->where('status = :status', ['status' => 1]));
        $this->assertSame(0, $repository->count(fn (StatementInterface $stmt) => $stmt->where('status = :status', ['status' => 1])));
    }

    public function testFindAllByIdExistsByIdAndDeleteById(): void
    {
        $repository = $this->createUserRepository();
        $a = $repository->insert(self::makeUser('id-a', 1));
        $b = $repository->insert(self::makeUser('id-b', 2));

        $found = $repository->findAllById([$a->id, $b->id]);
        $this->assertCount(2, $found);

        $this->assertTrue($repository->existsById($a->id));
        $this->assertFalse($repository->existsById(999999));

        $repository->deleteById($a->id);
        $this->assertNull($repository->findById($a->id));

        // 空入参不应触发查询
        $this->assertSame([], $repository->findAllById([]));
        $repository->deleteAllById([]);
        $this->assertSame(1, $repository->count(fn (StatementInterface $stmt) => $stmt->where('1=1')));
    }

    public function testFindByNaturalIdAndFindAllByNaturalId(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('nat-a', 1));
        $repository->insert(self::makeUser('nat-b', 2));

        $example = new IntegrationUser();
        $example->name = 'nat-a';
        $found = $repository->findByNaturalId($example);
        $this->assertInstanceOf(IntegrationUser::class, $found);
        $this->assertSame(1, $found->status);

        $other = new IntegrationUser();
        $other->name = 'nat-b';
        $all = $repository->findAllByNaturalId([$example, $other]);
        $this->assertCount(2, $all);

        $missing = new IntegrationUser();
        $missing->name = 'nope';
        $this->assertSame([], $repository->findAllByNaturalId([$missing]));
    }

    public function testUpdateAndDeleteWithUnassignedPrimaryKeyThrow(): void
    {
        $repository = $this->createUserRepository();
        $repository->insert(self::makeUser('guard', 1));

        $orphan = self::makeUser('orphan', 1);

        try {
            $repository->update($orphan);
            $this->fail('update() 主键未赋值应抛 InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsStringIgnoringCase('not assigned', $e->getMessage());
        }

        try {
            $repository->delete($orphan);
            $this->fail('delete() 主键未赋值应抛 InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsStringIgnoringCase('not assigned', $e->getMessage());
        }

        // 抛异常的语句不应已经写入数据
        $this->assertSame(1, $repository->count(fn (StatementInterface $stmt) => $stmt->where('1=1')));
    }

    public function testUpdatePersistsChangesAndDeleteRemovesRow(): void
    {
        $repository = $this->createUserRepository();
        $user = $repository->insert(self::makeUser('lifecycle', 1, ['v' => 1]));

        $user->status = 5;
        $user->meta = ['v' => 2];
        $repository->update($user);

        $found = $repository->findById($user->id);
        $this->assertNotNull($found);
        $this->assertSame(5, $found->status);
        $this->assertSame(['v' => 2], $found->meta);

        $repository->delete($user);
        $this->assertNull($repository->findById($user->id));
    }
}
