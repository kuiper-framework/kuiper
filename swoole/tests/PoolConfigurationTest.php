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
use kuiper\swoole\pool\PoolFactory;
use kuiper\swoole\pool\PoolFactoryInterface;
use kuiper\swoole\pool\PoolInterface;
use kuiper\swoole\pool\SingleConnectionPool;
use PHPUnit\Framework\TestCase;

/**
 * PoolConfiguration：DI 定义必须提供 PoolFactoryInterface，且默认不启用协程连接池.
 */
class PoolConfigurationTest extends TestCase
{
    public function testDefinitionsRegisterPoolFactoryInterface(): void
    {
        $definitions = (new PoolConfiguration())->getDefinitions();

        $this->assertArrayHasKey(PoolFactoryInterface::class, $definitions);
        $this->assertInstanceOf(FactoryDefinitionHelper::class, $definitions[PoolFactoryInterface::class]);
    }

    public function testFactoryProducesPoolFactoryWithCoroutineDisabled(): void
    {
        $factory = $this->createPoolFactory();

        $this->assertInstanceOf(PoolFactory::class, $factory);
        $this->assertInstanceOf(PoolFactoryInterface::class, $factory);
    }

    public function testCreatedPoolIsSingleConnectionPool(): void
    {
        $factory = $this->createPoolFactory();

        $pool = $factory->create('test-pool', static fn () => new \stdClass());

        $this->assertInstanceOf(PoolInterface::class, $pool);
        $this->assertInstanceOf(SingleConnectionPool::class, $pool);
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
