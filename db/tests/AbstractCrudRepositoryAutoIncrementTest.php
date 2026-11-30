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
use kuiper\db\Connection;
use kuiper\db\DateTimeFactory;
use kuiper\db\QueryBuilder;
use kuiper\db\SingleConnectionPool;
use kuiper\db\StatementInterface;
use kuiper\db\attribute\Entity;
use kuiper\db\attribute\GeneratedValue;
use kuiper\db\attribute\Id;
use kuiper\db\attribute\NaturalId;
use kuiper\db\attribute\Repository;
use kuiper\db\attribute\Table;
use kuiper\db\converter\AttributeConverterRegistry;
use kuiper\db\metadata\MetaModelFactory;
use kuiper\db\metadata\NamingStrategy;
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
}
