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

namespace kuiper\swoole;

use DI\Definition\FactoryDefinition;
use DI\Definition\Helper\FactoryDefinitionHelper;
use kuiper\swoole\coroutine\Coroutine;
use kuiper\swoole\pool\DefaultConnectionPool;
use kuiper\swoole\pool\PoolFactory;
use kuiper\swoole\pool\PoolFactoryInterface;
use kuiper\swoole\pool\PoolInterface;
use kuiper\swoole\pool\SingleConnectionPool;
use PHPUnit\Framework\TestCase;

/**
 * PoolConfiguration：DI 定义必须提供 PoolFactoryInterface，且池实现随 Swoole 可用性选择.
 */
class PoolConfigurationTest extends TestCase
{
    public function testDefinitionsRegisterPoolFactoryInterface(): void
    {
        $definitions = (new PoolConfiguration())->getDefinitions();

        $this->assertArrayHasKey(PoolFactoryInterface::class, $definitions);
        $this->assertInstanceOf(FactoryDefinitionHelper::class, $definitions[PoolFactoryInterface::class]);
    }

    public function testFactoryProducesPoolFactory(): void
    {
        $factory = $this->createPoolFactory();

        $this->assertInstanceOf(PoolFactory::class, $factory);
        $this->assertInstanceOf(PoolFactoryInterface::class, $factory);
    }

    public function testCreatedPoolMatchesRuntimeEnvironment(): void
    {
        $factory = $this->createPoolFactory();

        $pool = $factory->create('test-pool', static fn () => new \stdClass());

        $this->assertInstanceOf(PoolInterface::class, $pool);
        // 原断言无条件要求 SingleConnectionPool，固化了"即使 Swoole 可用也只拿到
        // 单连接池、DefaultConnectionPool 永远不会被 DI 使用"的缺陷；
        // 修复后池实现随运行环境（当前是否处于协程）选择——判据必须与
        // DefaultConnectionPool 内部通道实现的判据一致，装了扩展的非协程
        // FPM 拿到 DefaultConnectionPool 会退化为 SplQueueChannel 忙等阻塞 worker
        $expectedClass = Coroutine::isEnabled() ? DefaultConnectionPool::class : SingleConnectionPool::class;
        $this->assertInstanceOf($expectedClass, $pool);
    }

    public function testPoolNameIsKept(): void
    {
        $factory = $this->createPoolFactory();

        $pool = $factory->create('my-pool', static fn () => new \stdClass());

        $this->assertSame('my-pool', $pool->getName());
    }

    private function createPoolFactory(): PoolFactoryInterface
    {
        $definitions = (new PoolConfiguration())->getDefinitions();
        $helper = $definitions[PoolFactoryInterface::class];
        \assert($helper instanceof FactoryDefinitionHelper);

        $definition = $helper->getDefinition(PoolFactoryInterface::class);
        \assert($definition instanceof FactoryDefinition);

        $callable = $definition->getCallable();
        \assert(is_callable($callable));

        $factory = $callable();
        \assert($factory instanceof PoolFactoryInterface);

        return $factory;
    }
}
