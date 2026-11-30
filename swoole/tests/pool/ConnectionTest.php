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

use kuiper\swoole\exception\ConnectionException;
use kuiper\swoole\pool\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ConnectionTest extends TestCase
{
    public function testCloseSuccess(): void
    {
        $resource = new class() {
            public bool $closed = false;

            public function close(): void
            {
                $this->closed = true;
            }
        };

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('debug')
            ->with(
                $this->stringContains('closed successfully'),
                $this->callback(function ($context) {
                    return isset($context['connection_id'])
                        && isset($context['resource_class'])
                        && isset($context['method']);
                })
            );

        $connection = new Connection(1, $resource);
        $connection->setLogger($logger);
        $connection->close();

        $this->assertTrue($resource->closed);
    }

    public function testCloseFailureLogsWarning(): void
    {
        $resource = new class() {
            public function close(): void
            {
                throw new \RuntimeException('Connection reset by peer');
            }
        };

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                $this->stringContains('Failed to close connection'),
                $this->callback(function ($context) {
                    return isset($context['connection_id'])
                        && isset($context['error'])
                        && isset($context['trace']);
                })
            );

        $connection = new Connection(1, $resource);
        $connection->setLogger($logger);

        try {
            $connection->close();
            $this->fail('Expected exception to be thrown');
        } catch (ConnectionException $e) {
            $this->assertStringContainsString('Failed to close connection', $e->getMessage());
        }
    }

    public function testCloseWithMultipleMethods(): void
    {
        $resource = new class() {
            public bool $closed = false;
            public bool $disconnected = false;

            public function close(): void
            {
                throw new \RuntimeException('Close failed');
            }

            public function disconnect(): void
            {
                $this->disconnected = true;
            }
        };

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('debug')
            ->with(
                $this->stringContains('closed successfully'),
                $this->callback(function ($context) {
                    return isset($context['method']) && 'disconnect' === $context['method'];
                })
            );

        $connection = new Connection(1, $resource);
        $connection->setLogger($logger);
        $connection->close();

        $this->assertTrue($resource->disconnected);
    }

    public function testGetResource(): void
    {
        $resource = new \stdClass();
        $resource->test = 'value';

        $connection = new Connection(1, $resource);

        $this->assertSame($resource, $connection->getResource());
        $this->assertEquals('value', $connection->getResource()->test);
    }

    public function testGetCreatedAt(): void
    {
        $before = microtime(true);
        $connection = new Connection(1, new \stdClass());
        $after = microtime(true);

        $this->assertGreaterThanOrEqual($before, $connection->getCreatedAt());
        $this->assertLessThanOrEqual($after, $connection->getCreatedAt());
    }

    public function testCloseNonObjectResource(): void
    {
        $connection = new Connection(1, 'scalar-resource');

        // 应该静默处理非对象资源
        $connection->close();

        $this->assertTrue(true); // No exception thrown
    }

    public function testCloseResourceWithoutCloseMethod(): void
    {
        $resource = new class() {
            // 没有 close 或 disconnect 方法
        };

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())
            ->method('warning');

        $connection = new Connection(1, $resource);
        $connection->setLogger($logger);
        $connection->close();

        $this->assertTrue(true); // No exception thrown
    }
}
