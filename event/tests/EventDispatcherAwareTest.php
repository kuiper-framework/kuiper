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

namespace kuiper\event\tests;

use kuiper\di\ContainerBuilder;
use kuiper\event\EventConfiguration;
use kuiper\event\EventDispatcherAwareInterface;
use kuiper\event\EventDispatcherAwareTrait;
use kuiper\event\LazyEventDispatcher;
use kuiper\helper\Config;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * EventDispatcherAwareInterface / EventDispatcherAwareTrait:
 * 组件可以拿到容器里的事件分发器.
 */
class EventDispatcherAwareTest extends TestCase
{
    public function testDispatcherIsNullByDefault(): void
    {
        $bean = new AwareBean();

        $this->assertNull($bean->getEventDispatcher());
    }

    public function testSetEventDispatcherStoresTheDispatcher(): void
    {
        $bean = new AwareBean();
        $dispatcher = new EventDispatcherAwareTestDispatcher();

        $bean->setEventDispatcher($dispatcher);

        $this->assertSame($dispatcher, $bean->getEventDispatcher());
    }

    public function testAwareBeanImplementsTheAwareInterface(): void
    {
        $this->assertInstanceOf(EventDispatcherAwareInterface::class, new AwareBean());
    }

    public function testContainerInjectsTheDispatcherIntoAwareBeans(): void
    {
        // 进程已注册的 composer 自动加载器：monorepo 根 bootstrap 或拆包仓
        // vendor/bin/phpunit 都会加载，双布局兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
        $builder = new ContainerBuilder($classLoader, Config::create());
        $builder->addConfiguration(new EventConfiguration());
        $builder->addDefinitions([
            AwareBean::class => \DI\autowire(),
        ]);
        $container = $builder->build();

        $bean = $container->get(AwareBean::class);

        $this->assertInstanceOf(EventDispatcherInterface::class, $bean->getEventDispatcher());
        $this->assertInstanceOf(LazyEventDispatcher::class, $bean->getEventDispatcher());
    }

    public function testInjectedDispatcherIsTheSameInstanceAsTheContainerBinding(): void
    {
        // 进程已注册的 composer 自动加载器：monorepo 根 bootstrap 或拆包仓
        // vendor/bin/phpunit 都会加载，双布局兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
        $builder = new ContainerBuilder($classLoader, Config::create());
        $builder->addConfiguration(new EventConfiguration());
        $builder->addDefinitions([
            AwareBean::class => \DI\autowire(),
        ]);
        $container = $builder->build();

        $bean = $container->get(AwareBean::class);

        $this->assertSame($container->get(EventDispatcherInterface::class), $bean->getEventDispatcher());
    }
}

class AwareBean implements EventDispatcherAwareInterface
{
    use EventDispatcherAwareTrait;

    public function getEventDispatcher(): ?EventDispatcherInterface
    {
        return $this->eventDispatcher;
    }
}

class EventDispatcherAwareTestDispatcher implements EventDispatcherInterface
{
    public function dispatch(object $event): object
    {
        return $event;
    }
}
