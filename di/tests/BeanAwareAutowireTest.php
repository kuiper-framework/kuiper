<?php

namespace kuiper\di;

use kuiper\di\fixtures\BeanAwareFoo;
use kuiper\TestCase;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use kuiper\helper\ConfigInterface;

class BeanAwareAutowireTest extends TestCase
{
    public function testAutowire()
    {
        $classLoader = require __DIR__.'/../../vendor/autoload.php';
        $config = $this->createMock(ConfigInterface::class);
        $builder = new ContainerBuilder($classLoader, $config);
        $builder->addBeanAwareInjection(BeanAwareInjection::create(LoggerAwareInterface::class));
        $builder->addDefinitions([
            LoggerInterface::class => \DI\create(NullLogger::class)
        ]);
        $container = $builder->build();
        $foo = $container->get(BeanAwareFoo::class);
        $this->assertNotNull($foo->getLogger());
    }
}