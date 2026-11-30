<?php

declare(strict_types=1);

namespace kuiper\di\tests;

use DI\Definition\ObjectDefinition;
use DI\Definition\ObjectDefinition\MethodInjection;
use DI\Definition\ObjectDefinition\PropertyInjection;
use DI\Definition\Reference;
use kuiper\di\ComponentDefinition;
use PHPUnit\Framework\TestCase;

class ComponentDefinitionTest extends TestCase
{
    public function testMergesAutowiringDefinition(): void
    {
        $definition = new ComponentDefinition('demo.Service');
        $autowired = new ObjectDefinition('demo.Service');
        $autowired->setConstructorInjection(MethodInjection::constructor([
            0 => new Reference('demo.Dependency'),
        ]));
        $autowired->addPropertyInjection(new PropertyInjection('logger', new Reference('logger')));
        $autowired->setLazy(true);

        $definition->setExtendedDefinition($autowired);

        $this->assertNotNull($definition->getConstructorInjection());
        $this->assertArrayHasKey('logger', $definition->getPropertyInjections());
        $this->assertTrue($definition->isLazy());
    }

    public function testIgnoresNonObjectDefinition(): void
    {
        $definition = new ComponentDefinition('demo.Service');
        $definition->setExtendedDefinition(new Reference('other'));

        $this->assertNull($definition->getConstructorInjection());
        $this->assertSame([], $definition->getPropertyInjections());
    }
}
