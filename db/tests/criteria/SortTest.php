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
 * 排序子句：升序不输出方向关键字，降序输出 "column DESC".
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

    public function testAscendingIsRenderedWithoutDirection(): void
    {
        $this->assertSame('created_at', (string) Sort::ascend('created_at'));
    }

    public function testDescendingIsRenderedWithDirection(): void
    {
        $this->assertSame('created_at DESC', (string) Sort::descend('created_at'));
    }
}
