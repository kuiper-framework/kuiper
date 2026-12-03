<?php

namespace kuiper\di\test;

use DI\Attribute\Inject;
use kuiper\di\fixtures\PhpDiBar;
use kuiper\di\fixtures\PhpDiFoo;
use PHPUnit\Framework\TestCase;
use DI\ContainerBuilder as DIContainerBuilder;
use Psr\Container\ContainerInterface;
use function DI\factory;

class PhpDiTest extends TestCase
{
    public function testDefault()
    {
        $builder = new DIContainerBuilder();
        $builder->addDefinitions([
            PhpDiFoo::class => \DI\autowire(PhpDiFoo::class),
        ]);
        $container = $builder->build();
        $obj = $container->get(PhpDiFoo::class);
        $this->assertInstanceOf(PhpDiFoo::class, $obj);
    }

    public function testFactory()
    {
        $builder = new DIContainerBuilder();
        $builder->useAttributes(true);
        $builder->addDefinitions([
            'foo' => factory(function() {
                return (object)['key' => 'value'];
            }),
        ]);
        $container = $builder->build();
        $obj = $container->get('foo');
        $this->assertIsObject($obj);
    }
}