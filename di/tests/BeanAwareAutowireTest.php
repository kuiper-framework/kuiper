<?php

namespace kuiper\di;

use kuiper\di\fixtures\BeanAwareFoo;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use kuiper\helper\ConfigInterface;

class BeanAwareAutowireTest extends TestCase
{
    public function testAutowire()
    {
        // 优先取进程已注册的 composer 自动加载器（monorepo 根 bootstrap 或
        // 拆包仓 vendor/bin/phpunit 都会加载），不手工拼接 vendor 路径，
        // monorepo 与拆包仓布局双兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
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