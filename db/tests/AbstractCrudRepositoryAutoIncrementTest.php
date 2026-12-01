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
use kuiper\db\attribute\Entity;
use kuiper\db\attribute\GeneratedValue;
use kuiper\db\attribute\Id;
use kuiper\db\attribute\NaturalId;
use kuiper\db\attribute\Repository;
use kuiper\db\attribute\Table;
use kuiper\db\Connection;
use kuiper\db\converter\AttributeConverterRegistry;
use kuiper\db\DateTimeFactory;
use kuiper\db\metadata\MetaModelFactory;
use kuiper\db\metadata\NamingStrategy;
use kuiper\db\QueryBuilder;
use kuiper\db\SingleConnectionPool;
use kuiper\db\StatementInterface;
use kuiper\reflection\ReflectionDocBlockFactory;
use PHPUnit\Framework\TestCase;

#[Entity]
#[Table('auto_users')]
class SqliteAutoUser
{
    /**
     * 主键声明为非空 int，默认值 0 只是「尚未赋值」，不是业务赋值.
     */
    #[Id]
    #[GeneratedValue('AUTO')]
    public int $id = 0;

    #[NaturalId]
    public string $name = '';
}

#[Repository(SqliteAutoUser::class)]
class SqliteAutoUserRepository extends AbstractCrudRepository
{
}

#[Entity]
#[Table('auto_logs')]
class SqliteAutoLog
{
    /**
     * 主键声明为非空 int，默认值 0 只是「尚未赋值」；该实体没有自然唯一键.
     */
    #[Id]
    #[GeneratedValue('AUTO')]
    public int $id = 0;

    public string $message = '';
}

#[Repository(SqliteAutoLog::class)]
class SqliteAutoLogRepository extends AbstractCrudRepository
{
}

/**
 * 自增主键：属性声明为 `public int $id = 0;` 时，0 表示主键尚未生成，
 * 插入时不能把 0 写进数据库，应由数据库自增并把真实 id 回填到实体上.
 */
class AbstractCrudRepositoryAutoIncrementTest extends TestCase
{
    private SingleConnectionPool $pool;

    protected function setUp(): void
    {
        $this->pool = new SingleConnectionPool(new Connection('sqlite::memory:'));
        $this->pool->take()->getPdo()->exec(
            'CREATE TABLE auto_users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT
            )'
        );
        $this->pool->take()->getPdo()->exec(
            'CREATE TABLE auto_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                message TEXT
            )'
        );
    }

    private function createRepository(): SqliteAutoUserRepository
    {
        $builder = new QueryBuilder($this->pool, new QueryFactory('sqlite'));
        $builder->setEventDispatcher(new \kuiper\event\NullEventDispatcher());

        $registry = AttributeConverterRegistry::createDefault();

        return new SqliteAutoUserRepository(
            $builder,
            new MetaModelFactory($registry, new NamingStrategy(''), ReflectionDocBlockFactory::getInstance()),
            new DateTimeFactory()
        );
    }

    private function createLogRepository(): SqliteAutoLogRepository
    {
        $builder = new QueryBuilder($this->pool, new QueryFactory('sqlite'));
        $builder->setEventDispatcher(new \kuiper\event\NullEventDispatcher());

        $registry = AttributeConverterRegistry::createDefault();

        return new SqliteAutoLogRepository(
            $builder,
            new MetaModelFactory($registry, new NamingStrategy(''), ReflectionDocBlockFactory::getInstance()),
            new DateTimeFactory()
        );
    }

    public function testInsertBackfillsGeneratedIdWhenEntityStillHoldsDeclaredDefault(): void
    {
        $repository = $this->createRepository();
        $user = new SqliteAutoUser();
        $user->name = 'foo';

        $repository->insert($user);

        $this->assertGreaterThan(0, $user->id);
        $this->assertSame(
            [['id' => $user->id, 'name' => 'foo']],
            $repository->query(fn (StatementInterface $stmt) => $stmt->where('name = :name', ['name' => 'foo']))
        );
    }

    public function testInsertDoesNotWriteTheDeclaredDefaultId(): void
    {
        $repository = $this->createRepository();
        $user = new SqliteAutoUser();
        $user->name = 'foo';

        $repository->insert($user);

        $this->assertStringNotContainsString('id', (string) $repository->getLastStatement()->getStatement());
        $this->assertSame(
            [['id' => 1, 'name' => 'foo']],
            $repository->query(fn (StatementInterface $stmt) => $stmt->where('1 = 1'))
        );
    }

    public function testExplicitIdIsInsertedAsIs(): void
    {
        $repository = $this->createRepository();
        $user = new SqliteAutoUser();
        $user->id = 42;
        $user->name = 'foo';

        $repository->insert($user);

        $this->assertSame(42, $user->id);
        $this->assertSame(
            [['id' => 42, 'name' => 'foo']],
            $repository->query(fn (StatementInterface $stmt) => $stmt->where('1 = 1'))
        );
    }

    public function testSaveInsertsWhenIdIsStillTheDeclaredDefault(): void
    {
        $repository = $this->createRepository();
        $user = new SqliteAutoUser();
        $user->name = 'foo';

        $repository->save($user);

        $this->assertGreaterThan(0, $user->id);
        $this->assertSame(
            1,
            $repository->count(fn (StatementInterface $stmt) => $stmt->where('name = :name', ['name' => 'foo']))
        );
    }

    public function testSaveUpdatesWhenIdWasAssigned(): void
    {
        $repository = $this->createRepository();
        $user = new SqliteAutoUser();
        $user->name = 'foo';
        $repository->insert($user);

        $user->name = 'bar';
        $repository->save($user);

        $this->assertSame(
            [['id' => $user->id, 'name' => 'bar']],
            $repository->query(fn (StatementInterface $stmt) => $stmt->where('1 = 1'))
        );
    }

    public function testBatchInsertAssignsConsecutiveGeneratedIds(): void
    {
        $repository = $this->createRepository();
        $a = new SqliteAutoUser();
        $a->name = 'a';
        $b = new SqliteAutoUser();
        $b->name = 'b';

        $repository->batchInsert([$a, $b]);

        $this->assertSame(1, $a->id);
        $this->assertSame(2, $b->id);
        $this->assertSame(
            [['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']],
            $repository->query(fn (StatementInterface $stmt) => $stmt->where('1 = 1')->orderBy(['id' => 'ASC']))
        );
    }

    public function testBatchInsertRejectsMixedAssignedAndUnassignedIds(): void
    {
        // 原实现按「自增值连续」回填：显式 id 会推进数据库自增计数器，
        // 生成值不连续，回填到实体的 id 是错的，后续 update()/delete() 会操作错误记录
        $repository = $this->createRepository();
        $a = new SqliteAutoUser();
        $a->name = 'a';
        $b = new SqliteAutoUser();
        $b->id = 100;
        $b->name = 'b';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('mixed assigned and unassigned primary keys');

        $repository->batchInsert([$a, $b]);
    }

    public function testUpdateRejectsEntityWhoseIdIsStillTheDeclaredDefault(): void
    {
        $repository = $this->createRepository();
        $user = new SqliteAutoUser();
        $user->name = 'foo';

        // 手工插入 id = 0 的行：旧实现会生成 WHERE id = 0 并改到这一行
        try {
            $repository->update($user);
            $this->fail('update() must reject an entity whose id is still the declared default');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('is not assigned', $e->getMessage());
            $this->assertStringContainsString(SqliteAutoUser::class, $e->getMessage());
        }

        // 手工插入 id = 0 的行：旧实现会生成 WHERE id = 0 并改到这一行
        $this->pool->take()->getPdo()->exec("INSERT INTO auto_users (id, name) VALUES (0, 'zero')");

        try {
            $repository->update($user);
            $this->fail('update() must reject an entity whose id is still the declared default');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('is not assigned', $e->getMessage());
            $this->assertStringContainsString(SqliteAutoUser::class, $e->getMessage());
        }

        // 不能生成 WHERE id = 0 的更新语句，id 为 0 的行必须原样不动
        $this->assertSame(
            [['id' => 0, 'name' => 'zero']],
            $repository->query(fn (StatementInterface $stmt) => $stmt->where('1 = 1'))
        );
    }

    public function testUpdateRejectsEntityWhoseIdIsStillTheDeclaredDefaultWithoutNaturalId(): void
    {
        $repository = $this->createLogRepository();
        $log = new SqliteAutoLog();
        $log->message = 'foo';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Primary key of '.SqliteAutoLog::class.' is not assigned');

        $repository->update($log);
    }

    public function testUpdateUpdatesTheRowWhenIdWasAssigned(): void
    {
        $repository = $this->createRepository();
        $user = new SqliteAutoUser();
        $user->name = 'foo';
        $repository->insert($user);

        $user->name = 'bar';
        $repository->update($user);

        $this->assertSame(
            [['id' => $user->id, 'name' => 'bar']],
            $repository->query(fn (StatementInterface $stmt) => $stmt->where('1 = 1'))
        );
    }

    public function testUpdateUsesTheExplicitlyAssignedId(): void
    {
        $repository = $this->createRepository();
        $user = new SqliteAutoUser();
        $user->id = 42;
        $user->name = 'foo';
        $repository->insert($user);

        $user->name = 'bar';
        $repository->update($user);

        $this->assertSame(
            [['id' => 42, 'name' => 'bar']],
            $repository->query(fn (StatementInterface $stmt) => $stmt->where('1 = 1'))
        );
    }

    public function testDeleteRejectsEntityWhoseIdIsStillTheDeclaredDefault(): void
    {
        $repository = $this->createRepository();
        // 手工插入 id = 0 的行：旧实现会生成 WHERE id = 0 并把它删掉
        $this->pool->take()->getPdo()->exec("INSERT INTO auto_users (id, name) VALUES (0, 'zero')");

        $entity = new SqliteAutoUser();
        $entity->name = 'zero';

        try {
            $repository->delete($entity);
            $this->fail('delete() must reject an entity whose id is still the declared default');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('is not assigned', $e->getMessage());
        }

        $this->assertSame(
            [['id' => 0, 'name' => 'zero']],
            $repository->query(fn (StatementInterface $stmt) => $stmt->where('1 = 1'))
        );
    }

    public function testDeleteAllRejectsEntityWhoseIdIsStillTheDeclaredDefault(): void
    {
        $repository = $this->createRepository();
        $this->pool->take()->getPdo()->exec("INSERT INTO auto_users (id, name) VALUES (0, 'zero')");

        $entity = new SqliteAutoUser();
        $entity->name = 'zero';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is not assigned');

        $repository->deleteAll([$entity]);
    }

    public function testBatchUpdateRejectsEntityWhoseIdIsStillTheDeclaredDefault(): void
    {
        $repository = $this->createRepository();
        $persisted = new SqliteAutoUser();
        $persisted->name = 'foo';
        $repository->insert($persisted);

        $unset = new SqliteAutoUser();
        $unset->name = 'bar';
        $persisted->name = 'changed';

        try {
            $repository->batchUpdate([$persisted, $unset]);
            $this->fail('batchUpdate() must reject an entity whose id is still the declared default');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('is not assigned', $e->getMessage());
        }

        // 批量更新必须整体失败，不能只更新了一半
        $this->assertSame(
            [['id' => $persisted->id, 'name' => 'foo']],
            $repository->query(fn (StatementInterface $stmt) => $stmt->where('1 = 1'))
        );
    }
}
