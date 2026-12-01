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
use kuiper\event\NullEventDispatcher;
use PHPUnit\Framework\TestCase;

/**
 * QueryBuilder 生成的 SQL 语句（不连接真实数据库）.
 */
class QueryBuilderTest extends TestCase
{
    use PlaceholderNormalizerTrait;

    private function createBuilder(): QueryBuilder
    {
        $builder = new QueryBuilder(
            new SingleConnectionPool(new Connection('sqlite::memory:')),
            new QueryFactory('mysql')
        );
        $builder->setEventDispatcher(new NullEventDispatcher());

        return $builder;
    }

    private function sql($statement): string
    {
        return $this->normalizePlaceholders((string) $statement);
    }

    public function testSelectBuildsSql(): void
    {
        $statement = $this->createBuilder()
            ->from('users')
            ->select('id', 'name')
            ->where('status = ?', 1)
            ->in('group_id', [1, 2])
            ->limit(10);

        $sql = $this->sql($statement);

        $this->assertStringContainsString('FROM', $sql);
        $this->assertStringContainsString('`users`', $sql);
        $this->assertStringContainsString('id', $sql);
        $this->assertStringContainsString('status = ?', $sql);
        $this->assertStringContainsString('group_id IN (?,?)', $sql);
        $this->assertStringContainsString('LIMIT 10', $sql);
    }

    public function testOrderByWithMapIncludesColumnAndDirection(): void
    {
        // 修复点：['created_at' => 'DESC'] 不能只生成 ORDER BY DESC
        $sql = $this->sql(
            $this->createBuilder()->from('users')->select('id')->orderBy(['created_at' => 'DESC'])
        );

        $this->assertStringContainsString('ORDER BY', $sql);
        $this->assertStringContainsString('created_at', $sql);
        $this->assertStringContainsString('DESC', $sql);
    }

    public function testOrderByWithFlatString(): void
    {
        $sql = $this->sql(
            $this->createBuilder()->from('users')->select('id')->orderBy(['name ASC'])
        );

        $this->assertStringContainsString('ORDER BY', $sql);
        $this->assertStringContainsString('name', $sql);
        $this->assertStringContainsString('ASC', $sql);
    }

    public function testInsertBuildsSql(): void
    {
        $statement = $this->createBuilder()
            ->insert('users')
            ->cols(['name' => 'foo', 'status' => 1]);

        $sql = $this->sql($statement);

        $this->assertStringContainsString('INSERT INTO', $sql);
        $this->assertStringContainsString('name', $sql);
    }

    public function testUpdateBuildsSql(): void
    {
        $statement = $this->createBuilder()
            ->update('users')
            ->cols(['status' => 2])
            ->where('id = ?', 10);

        $sql = $this->sql($statement);

        $this->assertStringContainsString('UPDATE', $sql);
        $this->assertStringContainsString('`users`', $sql);
        $this->assertStringContainsString('id = ?', $sql);
    }

    public function testDeleteBuildsSql(): void
    {
        $statement = $this->createBuilder()
            ->delete('users')
            ->where('id = ?', 10);

        $sql = $this->sql($statement);

        $this->assertStringContainsString('DELETE FROM', $sql);
        $this->assertStringContainsString('`users`', $sql);
        $this->assertStringContainsString('id = ?', $sql);
    }

    public function testTableAliasApplied(): void
    {
        $sql = $this->sql(
            $this->createBuilder()
                ->from('orders')
                ->tableAlias('o')
                ->select('o.id')
        );

        $this->assertStringContainsString('o', $sql);
    }
}
