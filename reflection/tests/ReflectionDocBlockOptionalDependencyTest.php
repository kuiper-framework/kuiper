<?php

declare(strict_types=1);

namespace kuiper\reflection\tests;

use kuiper\reflection\ReflectionDocBlockFactory;
use PHPUnit\Framework\TestCase;

/**
 * docblock 中引用了未安装的可选依赖时，必须回退到原生类型而不是让元数据构建失败。
 */
class ReflectionDocBlockOptionalDependencyTest extends TestCase
{
    public function testMissingDocBlockClassFallsBackToNativeType(): void
    {
        $factory = ReflectionDocBlockFactory::getInstance();
        $method = new \ReflectionMethod(OptionalDependencyFixture::class, 'setItems');

        $docBlock = $factory->createMethodDocBlock($method);
        $types = $docBlock->getParameterTypes();

        $this->assertArrayHasKey('items', $types);
        $this->assertTrue($types['items']->isArray());
    }

    public function testKnownDocBlockClassIsStillResolved(): void
    {
        $factory = ReflectionDocBlockFactory::getInstance();
        $method = new \ReflectionMethod(OptionalDependencyFixture::class, 'setKnown');

        $docBlock = $factory->createMethodDocBlock($method);
        $types = $docBlock->getParameterTypes();

        $this->assertArrayHasKey('items', $types);
        $this->assertTrue($types['items']->isArray());
        $element = $types['items']->getValueType();
        $this->assertStringContainsString('OptionalDependencyItem', $element->getName());
    }
}

class OptionalDependencyFixture
{
    /**
     * @param \Kuiper\Missing\Optional\Dep[] $items
     */
    public function setItems(array $items): void
    {
    }

    /**
     * @param OptionalDependencyItem[] $items
     */
    public function setKnown(array $items): void
    {
    }
}

class OptionalDependencyItem
{
}
