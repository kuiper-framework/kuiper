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

namespace kuiper\db\tests\metadata;

use kuiper\db\metadata\NamingContext;
use kuiper\db\metadata\NamingStrategy;
use PHPUnit\Framework\TestCase;

class NamingStrategyEntityFixture
{
    public string $fooBar = '';
}

/**
 * 命名策略：表名加前缀 + 实体短名 snake_case，列名由属性名 snake_case 得到.
 */
class NamingStrategyTest extends TestCase
{
    public function testTableNameIsSnakeCasedEntityShortName(): void
    {
        $strategy = new NamingStrategy();

        $this->assertSame('naming_strategy_entity_fixture', $strategy->toTableName($this->createContext()));
    }

    public function testTablePrefixIsPrepended(): void
    {
        $strategy = new NamingStrategy('pre_');

        $this->assertSame('pre_naming_strategy_entity_fixture', $strategy->toTableName($this->createContext()));
    }

    public function testAnnotationValueOverridesEntityShortName(): void
    {
        $strategy = new NamingStrategy('pre_');
        $context = $this->createContext();
        $context->setAnnotationValue('custom_table');

        $this->assertSame('pre_custom_table', $strategy->toTableName($context));
    }

    public function testColumnNameIsSnakeCasedPropertyName(): void
    {
        $strategy = new NamingStrategy();
        $context = new NamingContext();
        $context->setPropertyName('fooBar');

        $this->assertSame('foo_bar', $strategy->toColumnName($context));
    }

    public function testColumnAnnotationValueOverridesPropertyName(): void
    {
        $strategy = new NamingStrategy();
        $context = new NamingContext();
        $context->setPropertyName('fooBar');
        $context->setAnnotationValue('custom_column');

        $this->assertSame('custom_column', $strategy->toColumnName($context));
    }

    public function testColumnNameWithoutPropertyNameIsRejected(): void
    {
        // 原断言固化了「缺失属性名静默产出空列名」：空列名会生成非法 SQL
        $strategy = new NamingStrategy();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('property name is not set');

        $strategy->toColumnName(new NamingContext());
    }

    private function createContext(): NamingContext
    {
        $context = new NamingContext();
        $context->setEntityClass(new \ReflectionClass(NamingStrategyEntityFixture::class));

        return $context;
    }
}
