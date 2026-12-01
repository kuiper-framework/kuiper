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

namespace kuiper\db\tests\sharding;

use kuiper\db\sharding\rule\HashRule;
use kuiper\db\sharding\rule\IdentityRule;
use kuiper\db\sharding\Strategy;
use PHPUnit\Framework\TestCase;

/**
 * 分片策略：表名按格式拼充分片编号，库编号取自 db 规则.
 */
class StrategyTest extends TestCase
{
    public function testTableNameUsesDefaultFormat(): void
    {
        $strategy = $this->createStrategy();

        $this->assertSame('orders_01', $strategy->getTable(['user_id' => 5], 'orders'));
    }

    public function testTableNameUsesCustomFormat(): void
    {
        $strategy = new Strategy('%s_%s');
        $strategy->setDbRule(new IdentityRule(0));
        $strategy->setTableRule(new IdentityRule('x'));

        $this->assertSame('orders_x', $strategy->getTable([], 'orders'));
    }

    public function testDbIdIsTakenFromDbRule(): void
    {
        $strategy = $this->createStrategy();

        $this->assertSame(1, $strategy->getDb(['user_id' => 5]));
    }

    public function testGetFieldsReturnsFieldAwareRuleFields(): void
    {
        $strategy = $this->createStrategy();

        $this->assertSame(['user_id'], $strategy->getFields());
    }

    public function testGetFieldsIsSkippedForFieldlessRules(): void
    {
        $strategy = new Strategy();
        $strategy->setDbRule(new IdentityRule(0));
        $strategy->setTableRule(new IdentityRule('x'));

        $this->assertSame([], $strategy->getFields());
    }

    public function testDbIdIsCastToInt(): void
    {
        $strategy = new Strategy();
        $strategy->setDbRule(new IdentityRule('2'));
        $strategy->setTableRule(new IdentityRule(0));

        $this->assertSame(2, $strategy->getDb([]));
    }

    private function createStrategy(): Strategy
    {
        $strategy = new Strategy();
        $strategy->setDbRule(new HashRule('user_id', 2));
        $strategy->setTableRule(new HashRule('user_id', 4));

        return $strategy;
    }
}
