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

use PHPUnit\Framework\TestCase;

class PoolHelperTest extends TestCase
{
    public function testCallReturnsValue(): void
    {
        $expectedConnection = (object) ['id' => 'test-conn'];
        $expectedResult = 'result-value';

        $pool = $this->createMock(PoolInterface::class);
        $pool->expects($this->once())
            ->method('take')
            ->willReturn($expectedConnection);

        $pool->expects($this->once())
            ->method('release')
            ->with($this->identicalTo($expectedConnection));

        $callback = function ($conn) use ($expectedResult) {
            return $expectedResult;
        };

        $result = PoolHelper::call($pool, $callback);

        $this->assertEquals($expectedResult, $result);
    }

    public function testCallPassesConnectionToCallback(): void
    {
        $expectedConnection = (object) ['id' => 'test-conn'];
        $actualConnection = null;

        $pool = $this->createMock(PoolInterface::class);
        $pool->expects($this->once())
            ->method('take')
            ->willReturn($expectedConnection);

        $pool->expects($this->once())
            ->method('release')
            ->with($this->identicalTo($expectedConnection));

        $callback = function ($conn) use (&$actualConnection) {
            $actualConnection = $conn;

            return 'result';
        };

        PoolHelper::call($pool, $callback);

        $this->assertSame($expectedConnection, $actualConnection);
    }

    public function testCallReleasesConnectionOnSuccess(): void
    {
        $expectedConnection = (object) ['id' => 'test-conn'];

        $pool = $this->createMock(PoolInterface::class);
        $pool->expects($this->once())
            ->method('take')
            ->willReturn($expectedConnection);

        $pool->expects($this->once())
            ->method('release')
            ->with($this->identicalTo($expectedConnection));

        $callback = function ($conn) {
            return 'success';
        };

        PoolHelper::call($pool, $callback);
    }

    public function testCallDiscardsConnectionOnException(): void
    {
        $expectedConnection = (object) ['id' => 'test-conn'];
        $exception = new \RuntimeException('Test exception');

        $pool = $this->createMock(PoolInterface::class);
        $pool->expects($this->once())
            ->method('take')
            ->willReturn($expectedConnection);

        $pool->expects($this->once())
            ->method('discard')
            ->with($this->identicalTo($expectedConnection));

        $callback = function ($conn) use ($exception) {
            throw $exception;
        };

        try {
            PoolHelper::call($pool, $callback);
            $this->fail('Expected exception to be thrown');
        } catch (\RuntimeException $e) {
            $this->assertSame($exception, $e);
        }
    }

    public function testCallReleasesConnectionWhenCallbackReturnsNull(): void
    {
        $expectedConnection = (object) ['id' => 'test-conn'];

        $pool = $this->createMock(PoolInterface::class);
        $pool->expects($this->once())
            ->method('take')
            ->willReturn($expectedConnection);

        $pool->expects($this->once())
            ->method('release')
            ->with($this->identicalTo($expectedConnection));

        $callback = function ($conn) {
            return null;
        };

        $result = PoolHelper::call($pool, $callback);

        $this->assertNull($result);
    }

    public function testCallWithMultipleSequentialCalls(): void
    {
        $connection1 = (object) ['id' => 'conn-1'];
        $connection2 = (object) ['id' => 'conn-2'];

        $pool = $this->createMock(PoolInterface::class);
        $pool->expects($this->exactly(2))
            ->method('take')
            ->willReturnOnConsecutiveCalls($connection1, $connection2);

        $pool->expects($this->exactly(2))
            ->method('release')
            ->with($this->callback(function ($conn) use ($connection1, $connection2) {
                return $conn === $connection1 || $conn === $connection2;
            }));

        $callback = function ($conn) {
            return $conn->id;
        };

        $result1 = PoolHelper::call($pool, $callback);
        $result2 = PoolHelper::call($pool, $callback);

        $this->assertEquals('conn-1', $result1);
        $this->assertEquals('conn-2', $result2);
    }

    public function testCallPreservesExceptionType(): void
    {
        $expectedConnection = (object) ['id' => 'test-conn'];

        $pool = $this->createMock(PoolInterface::class);
        $pool->method('take')->willReturn($expectedConnection);
        $pool->method('release')->with($this->identicalTo($expectedConnection));

        $exception = new \InvalidArgumentException('Invalid argument');

        $callback = function ($conn) use ($exception) {
            throw $exception;
        };

        try {
            PoolHelper::call($pool, $callback);
            $this->fail('Expected InvalidArgumentException to be thrown');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame($exception, $e);
            $this->assertEquals('Invalid argument', $e->getMessage());
        }
    }

    public function testCallDiscardsConnectionWhenCallbackThrowsError(): void
    {
        $expectedConnection = (object) ['id' => 'test-conn'];

        $pool = $this->createMock(PoolInterface::class);
        $pool->expects($this->once())
            ->method('take')
            ->willReturn($expectedConnection);

        $pool->expects($this->once())
            ->method('discard')
            ->with($this->identicalTo($expectedConnection));

        $callback = function ($conn) {
            trigger_error('User error', E_USER_WARNING);

            return 'result';
        };

        // Ensure error is converted to exception in test mode
        set_error_handler(function ($errno, $errstr) {
            throw new \ErrorException($errstr, $errno);
        });

        try {
            PoolHelper::call($pool, $callback);
            $this->fail('Expected ErrorException to be thrown');
        } catch (\ErrorException $e) {
            $this->assertStringContainsString('User error', $e->getMessage());
        } finally {
            restore_error_handler();
        }
    }

    public function testCallWithComplexReturnType(): void
    {
        $expectedConnection = (object) ['id' => 'test-conn'];
        $expectedResult = [
            'key' => 'value',
            'nested' => ['a', 'b', 'c'],
            'object' => (object) ['prop' => 123],
        ];

        $pool = $this->createMock(PoolInterface::class);
        $pool->method('take')->willReturn($expectedConnection);
        $pool->method('release')->with($this->identicalTo($expectedConnection));

        $callback = function ($conn) use ($expectedResult) {
            return $expectedResult;
        };

        $result = PoolHelper::call($pool, $callback);

        $this->assertEquals($expectedResult, $result);
    }

    public function testCallWithCallableThatUsesConnection(): void
    {
        $expectedConnection = $this->getMockBuilder(\stdClass::class)
            ->addMethods(['query'])
            ->getMock();

        $expectedConnection->expects($this->once())
            ->method('query')
            ->with('SELECT * FROM users')
            ->willReturn(['user1', 'user2']);

        $pool = $this->createMock(PoolInterface::class);
        $pool->expects($this->once())
            ->method('take')
            ->willReturn($expectedConnection);

        $pool->expects($this->once())
            ->method('release')
            ->with($this->identicalTo($expectedConnection));

        $callback = function ($conn) {
            return $conn->query('SELECT * FROM users');
        };

        $result = PoolHelper::call($pool, $callback);

        $this->assertEquals(['user1', 'user2'], $result);
    }
}
