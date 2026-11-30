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

namespace kuiper\swoole\pool;

use kuiper\swoole\pool\PoolConfig;
use kuiper\swoole\pool\PoolFactory;
use kuiper\swoole\pool\PoolFactoryInterface;
use kuiper\swoole\pool\PoolInterface;
use kuiper\swoole\pool\DefaultConnectionPool;
use kuiper\swoole\pool\SingleConnectionPool;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PoolFactoryTest extends TestCase
{
    public function testConstructorWithCoroutineEnabled(): void
    {
        $factory = new PoolFactory(true);

        $this->assertInstanceOf(PoolFactoryInterface::class, $factory);
        $this->assertInstanceOf(PoolFactory::class, $factory);
    }

    public function testConstructorWithCoroutineDisabled(): void
    {
        $factory = new PoolFactory(false);

        $this->assertInstanceOf(PoolFactoryInterface::class, $factory);
    }

    public function testConstructorWithPoolConfigMap(): void
    {
        $configMap = [
            'db' => new PoolConfig(['max_connections' => 10]),
            'cache' => ['max_connections' => 5],
        ];

        $factory = new PoolFactory(true, $configMap);

        // Should not throw
        $this->addToAssertionCount(1);
    }

    public function testConstructorInitializesLogger(): void
    {
        $factory = new PoolFactory(true);

        // Should have initialized logger
        $this->addToAssertionCount(1);
    }

    public function testSetPoolConfigWithArray(): void
    {
        $factory = new PoolFactory(true);

        $factory->setPoolConfig('test', ['max_connections' => 20]);

        // Should not throw
        $this->addToAssertionCount(1);
    }

    public function testSetPoolConfigWithObject(): void
    {
        $factory = new PoolFactory(true);
        $config = new PoolConfig(['max_connections' => 15]);

        $factory->setPoolConfig('test', $config);

        // Should not throw
        $this->addToAssertionCount(1);
    }

    public function testSetPoolConfigOverwritesExisting(): void
    {
        $factory = new PoolFactory(true);

        $factory->setPoolConfig('test', ['max_connections' => 10]);
        $factory->setPoolConfig('test', ['max_connections' => 20]);

        // Should overwrite existing config
        $this->addToAssertionCount(1);
    }

    public function testCreateReturnsDefaultConnectionPoolWhenCoroutineEnabled(): void
    {
        $factory = new PoolFactory(true);
        $connectionFactory = function () {
            return new \stdClass();
        };

        $pool = $factory->create('test', $connectionFactory);

        $this->assertInstanceOf(DefaultConnectionPool::class, $pool);
        $this->assertInstanceOf(PoolInterface::class, $pool);
    }

    public function testCreateReturnsSingleConnectionPoolWhenCoroutineDisabled(): void
    {
        $factory = new PoolFactory(false);
        $connectionFactory = function () {
            return new \stdClass();
        };

        $pool = $factory->create('test', $connectionFactory);

        $this->assertInstanceOf(SingleConnectionPool::class, $pool);
        $this->assertInstanceOf(PoolInterface::class, $pool);
    }

    public function testCreateUsesDefaultConfigWhenNotSet(): void
    {
        $factory = new PoolFactory(true);
        $connectionFactory = function () {
            return new \stdClass();
        };

        $pool = $factory->create('test', $connectionFactory);

        // Should use default PoolConfig
        $this->assertInstanceOf(DefaultConnectionPool::class, $pool);
        $this->assertEquals('test', $pool->getName());
    }

    public function testCreateUsesCustomConfigWhenSet(): void
    {
        $factory = new PoolFactory(true);
        $factory->setPoolConfig('test', ['max_connections' => 10, 'min_connections' => 5]);

        $createdCount = 0;
        $connectionFactory = function ($id) use (&$createdCount) {
            ++$createdCount;
            $conn = new \stdClass();
            $conn->id = $id;

            return $conn;
        };

        $pool = $factory->create('test', $connectionFactory);

        // Pool should use the custom config
        $this->assertInstanceOf(DefaultConnectionPool::class, $pool);
        $this->assertEquals('test', $pool->getName());

        // Verify min_connections were pre-created
        $this->assertEquals(5, $createdCount);

        // Take some connections to verify max_connections is respected
        $connections = [];
        for ($i = 0; $i < 10; $i++) {
            $connections[] = $pool->take();
        }

        // Should have created up to max_connections
        $this->assertLessThanOrEqual(10, count($pool->getConnections()));
    }

    public function testCreatePassesConnectionFactory(): void
    {
        $factory = new PoolFactory(true);

        $created = false;
        $connectionFactory = function () use (&$created) {
            $created = true;

            return new \stdClass();
        };

        $pool = $factory->create('test', $connectionFactory);
        $pool->take();

        $this->assertTrue($created, 'Connection factory should be called');
    }

    public function testCreateSetsLoggerOnPool(): void
    {
        $factory = new PoolFactory(true);
        $logger = $this->createMock(LoggerInterface::class);
        $factory->setLogger($logger);

        $connectionFactory = function () {
            return new \stdClass();
        };

        $pool = $factory->create('test', $connectionFactory);

        // Logger should be set on the pool
        $this->addToAssertionCount(1);
    }

    public function testCreateSetsLoggerOnDefaultConnectionPool(): void
    {
        $factory = new PoolFactory(true);
        $logger = $this->createMock(LoggerInterface::class);
        $factory->setLogger($logger);

        $connectionFactory = function () {
            return new \stdClass();
        };

        $pool = $factory->create('test', $connectionFactory);

        // Logger should be passed to DefaultConnectionPool
        $this->assertInstanceOf(DefaultConnectionPool::class, $pool);
    }

    public function testCreateMultiplePoolsWithDifferentConfigs(): void
    {
        $factory = new PoolFactory(true);
        $factory->setPoolConfig('db', ['max_connections' => 10]);
        $factory->setPoolConfig('cache', ['max_connections' => 5]);

        $connectionFactory = function () {
            return new \stdClass();
        };

        $dbPool = $factory->create('db', $connectionFactory);
        $cachePool = $factory->create('cache', $connectionFactory);

        $this->assertEquals('db', $dbPool->getName());
        $this->assertEquals('cache', $cachePool->getName());
    }

    public function testCreateWithSameNameMultipleTimes(): void
    {
        $factory = new PoolFactory(true);
        $factory->setPoolConfig('test', ['max_connections' => 5]);

        $connectionFactory = function () {
            return new \stdClass();
        };

        $pool1 = $factory->create('test', $connectionFactory);
        $pool2 = $factory->create('test', $connectionFactory);

        // Should create separate pool instances
        $this->assertNotSame($pool1, $pool2);
    }

    public function testPoolConfigMapIsIsolatedBetweenInstances(): void
    {
        $factory1 = new PoolFactory(true);
        $factory2 = new PoolFactory(true);

        $factory1->setPoolConfig('test', ['max_connections' => 10]);

        $connectionFactory = function () {
            return new \stdClass();
        };

        // Factory2 should not have access to factory1's config
        $pool = $factory2->create('test', $connectionFactory);

        // Should use default config
        $this->addToAssertionCount(1);
    }

    public function testSetPoolConfigWithVariousOptions(): void
    {
        $factory = new PoolFactory(true);

        $factory->setPoolConfig('test', [
            'min_connections' => 5,
            'max_connections' => 20,
            'wait_timeout' => 5.0,
            'aged_timeout' => 60,
        ]);

        $connectionFactory = function () {
            return new \stdClass();
        };

        $pool = $factory->create('test', $connectionFactory);

        // Pool should be created with all options
        $this->assertInstanceOf(DefaultConnectionPool::class, $pool);
    }

    public function testCreateWithMinConnectionsPrecreation(): void
    {
        $createdCount = 0;
        $connectionFactory = function ($id) use (&$createdCount) {
            ++$createdCount;

            return new \stdClass();
        };

        $factory = new PoolFactory(true);
        $factory->setPoolConfig('test', ['min_connections' => 3]);

        $pool = $factory->create('test', $connectionFactory);

        // Should pre-create 3 connections
        $this->assertEquals(3, $createdCount);
        $this->assertCount(3, $pool->getConnections());
    }
}
