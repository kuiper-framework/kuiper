<?php

declare(strict_types=1);

namespace kuiper\di\tests;

use kuiper\di\ComponentTrait;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class ComponentTraitTest extends TestCase
{
    public function testGetComponentClass(): void
    {
        $testObject = new class {
            use ComponentTrait;

            public function __construct()
            {
                $this->componentClass = new ReflectionClass(ComponentTraitTest::class);
            }
        };

        $this->assertSame(ComponentTraitTest::class, $testObject->getComponentClass()->getName());
    }

    public function testSetComponentClass(): void
    {
        $testObject = new class {
            use ComponentTrait;
        };

        $reflectionClass = new ReflectionClass(ComponentTraitTest::class);
        $testObject->setComponentClass($reflectionClass);

        $this->assertSame($reflectionClass, $testObject->getComponentClass());
    }

    public function testTraitWithClass(): void
    {
        $testClass = new class {
            use ComponentTrait;

            public function __construct()
            {
                $this->componentClass = new \ReflectionClass(self::class);
            }
        };

        $this->assertInstanceOf(\ReflectionClass::class, $testClass->getComponentClass());
        $this->assertSame($testClass::class, $testClass->getComponentClass()->getName());
    }

    public function testSetComponentClassCanBeCalledMultipleTimes(): void
    {
        $testObject = new class {
            use ComponentTrait;
        };

        $reflectionClass1 = new ReflectionClass(ComponentTraitTest::class);
        $reflectionClass2 = new ReflectionClass(TestCase::class);

        $testObject->setComponentClass($reflectionClass1);
        $this->assertSame($reflectionClass1, $testObject->getComponentClass());

        $testObject->setComponentClass($reflectionClass2);
        $this->assertSame($reflectionClass2, $testObject->getComponentClass());
    }

    public function testGetComponentClassBeforeSetThrowsError(): void
    {
        $testObject = new class {
            use ComponentTrait;
        };

        $this->expectException(\Error::class);
        $testObject->getComponentClass();
    }
}
