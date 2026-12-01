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

namespace kuiper\db\tests\criteria;

use kuiper\db\criteria\Sort;
use PHPUnit\Framework\TestCase;

/**
 * 排序子句：恒定输出 "column ASC|DESC"，direction 必须是 ASC/DESC 白名单值.
 */
class SortTest extends TestCase
{
    public function testAscendHasAscDirection(): void
    {
        $sort = Sort::ascend('created_at');

        $this->assertSame('created_at', $sort->getColumn());
        $this->assertSame(Sort::ASC, $sort->getDirection());
    }

    public function testDescendHasDescDirection(): void
    {
        $sort = Sort::descend('created_at');

        $this->assertSame('created_at', $sort->getColumn());
        $this->assertSame(Sort::DESC, $sort->getDirection());
    }

    public function testOfDefaultsToAscending(): void
    {
        $sort = Sort::of('name');

        $this->assertSame(Sort::ASC, $sort->getDirection());
    }

    public function testOfAcceptsExplicitDirection(): void
    {
        $sort = Sort::of('name', Sort::DESC);

        $this->assertSame(Sort::DESC, $sort->getDirection());
    }

    public function testAscendingIsRenderedWithDirection(): void
    {
        // 原断言固化了升序不输出方向关键字的实现（ASC 时省略），该实现同时让
        // direction 未经白名单校验就原样拼进 ORDER BY，可被外部输入注入 SQL
        $this->assertSame('created_at ASC', (string) Sort::ascend('created_at'));
    }

    public function testOfAcceptsLowercaseDirection(): void
    {
        $sort = Sort::of('name', 'desc');

        $this->assertSame(Sort::DESC, $sort->getDirection());
    }

    public function testOfRejectsInvalidDirection(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Sort::of('name', 'ASC; DROP TABLE users');
    }

    public function testDescendingIsRenderedWithDirection(): void
    {
        $this->assertSame('created_at DESC', (string) Sort::descend('created_at'));
    }
}
