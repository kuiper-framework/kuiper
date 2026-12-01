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
use PHPUnit\Framework\TestCase;

/**
 * 命名上下文：未设置实体类时读取实体信息必须报错，而不是静默返回空.
 */
class NamingContextTest extends TestCase
{
    public function testGetEntityClassThrowsWhenNotSet(): void
    {
        $context = new NamingContext();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('entity class is not set');

        $context->getEntityClass();
    }

    public function testGetEntityClassShortNameThrowsWhenNotSet(): void
    {
        // 原断言固化了与 getEntityClass() 不一致的异常类型（RuntimeException）
        // 与文案（首字母大写），现统一为 LogicException
        $context = new NamingContext();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('entity class is not set');

        $context->getEntityClassShortName();
    }

    public function testEntityClassIsReturnedAfterSet(): void
    {
        $context = new NamingContext();
        $reflection = new \ReflectionClass(NamingContext::class);

        $context->setEntityClass($reflection);

        $this->assertSame($reflection, $context->getEntityClass());
        $this->assertSame('NamingContext', $context->getEntityClassShortName());
    }

    public function testAnnotationValueDefaultsToNull(): void
    {
        $context = new NamingContext();

        $this->assertNull($context->getAnnotationValue());
    }

    public function testAnnotationValueIsStored(): void
    {
        $context = new NamingContext();

        $context->setAnnotationValue('tbl');

        $this->assertSame('tbl', $context->getAnnotationValue());
    }

    public function testPropertyNameDefaultsToNull(): void
    {
        $context = new NamingContext();

        $this->assertNull($context->getPropertyName());
    }

    public function testPropertyNameIsStored(): void
    {
        $context = new NamingContext();

        $context->setPropertyName('fooBar');

        $this->assertSame('fooBar', $context->getPropertyName());
    }
}
