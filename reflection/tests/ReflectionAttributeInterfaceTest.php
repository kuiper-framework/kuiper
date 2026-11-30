<?php

declare(strict_types=1);

namespace kuiper\reflection;

use kuiper\reflection\ReflectionAttributeInterface;
use kuiper\reflection\analysis\AttributeMetadata;
use PHPUnit\Framework\TestCase;

class ReflectionAttributeInterfaceTest extends TestCase
{
    public function testAttributeMetadataImplementsInterface(): void
    {
        $attr = new AttributeMetadata('TestAttribute');

        $this->assertInstanceOf(ReflectionAttributeInterface::class, $attr);
    }

    public function testInterfaceHasRequiredMethods(): void
    {
        $interface = new \ReflectionClass(ReflectionAttributeInterface::class);

        $this->assertTrue($interface->hasMethod('getName'));
        $this->assertTrue($interface->hasMethod('getArguments'));
        $this->assertTrue($interface->hasMethod('toArray'));
        $this->assertTrue($interface->hasMethod('fromArray'));
    }

    public function testInterfaceMethodsArePublic(): void
    {
        $interface = new \ReflectionClass(ReflectionAttributeInterface::class);

        $getName = $interface->getMethod('getName');
        $this->assertTrue($getName->isPublic());

        $getArguments = $interface->getMethod('getArguments');
        $this->assertTrue($getArguments->isPublic());

        $toArray = $interface->getMethod('toArray');
        $this->assertTrue($toArray->isPublic());

        $fromArray = $interface->getMethod('fromArray');
        $this->assertTrue($fromArray->isPublic());
        $this->assertTrue($fromArray->isStatic());
    }
}
