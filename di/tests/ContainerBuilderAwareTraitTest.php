<?php

declare(strict_types=1);

namespace kuiper\di\tests;

use kuiper\di\ContainerBuilderAwareInterface;
use kuiper\di\ContainerBuilderAwareTrait;
use kuiper\di\ContainerBuilderInterface;
use PHPUnit\Framework\TestCase;

class ContainerBuilderAwareTraitTest extends TestCase
{
    public function testSetContainerBuilder(): void
    {
        $testObject = $this->createTestObject();
        $containerBuilder = $this->createMock(ContainerBuilderInterface::class);

        $testObject->setContainerBuilder($containerBuilder);

        $this->assertSame($containerBuilder, $this->getContainerBuilder($testObject));
    }

    public function testSetContainerBuilderCanOverride(): void
    {
        $testObject = $this->createTestObject();
        $containerBuilder1 = $this->createMock(ContainerBuilderInterface::class);
        $containerBuilder2 = $this->createMock(ContainerBuilderInterface::class);

        $testObject->setContainerBuilder($containerBuilder1);
        $this->assertSame($containerBuilder1, $this->getContainerBuilder($testObject));

        $testObject->setContainerBuilder($containerBuilder2);
        $this->assertSame($containerBuilder2, $this->getContainerBuilder($testObject));
    }

    public function testInitialValueIsNull(): void
    {
        $testObject = $this->createTestObject();

        $this->assertNull($this->getContainerBuilder($testObject));
    }

    public function testTraitWithInterface(): void
    {
        $testObject = new class () implements ContainerBuilderAwareInterface {
            use ContainerBuilderAwareTrait;
        };

        $this->assertInstanceOf(ContainerBuilderAwareInterface::class, $testObject);
    }

    private function createTestObject(): object
    {
        return new class () {
            use ContainerBuilderAwareTrait;
        };
    }

    private function getContainerBuilder(object $object): ?ContainerBuilderInterface
    {
        return (function () {
            return $this->containerBuilder;
        })->call($object);
    }
}
