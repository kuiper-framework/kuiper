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

use kuiper\swoole\pool\TcpConnectionHealthCheck;
use PHPUnit\Framework\TestCase;

class TcpConnectionHealthCheckTest extends TestCase
{
    public function testNonObjectResource(): void
    {
        $checker = new TcpConnectionHealthCheck();

        $this->assertFalse($checker->isHealthy(null));
        $this->assertFalse($checker->isHealthy('string'));
        $this->assertFalse($checker->isHealthy(123));
        $this->assertFalse($checker->isHealthy(['array']));
    }

    /**
     * Swoole\Client 不存在时无法 mock；守卫写法与包内其余用例统一，
     * 声明在方法级 docblock 里。
     *
     * @requires extension swoole
     */
    public function testSwooleClientConnected(): void
    {
        $client = $this->createMock(\Swoole\Client::class);
        $client->method('isConnected')->willReturn(true);

        $checker = new TcpConnectionHealthCheck();

        $this->assertTrue($checker->isHealthy($client));
    }

    /**
     * Swoole\Client 不存在时无法 mock；守卫写法与包内其余用例统一，
     * 声明在方法级 docblock 里。
     *
     * @requires extension swoole
     */
    public function testSwooleClientDisconnected(): void
    {
        $client = $this->createMock(\Swoole\Client::class);
        $client->method('isConnected')->willReturn(false);

        $checker = new TcpConnectionHealthCheck();

        $this->assertFalse($checker->isHealthy($client));
    }

    public function testPdoConnectionHealthy(): void
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('getAttribute')->willReturn('MySQL server info');

        $checker = new TcpConnectionHealthCheck();

        $this->assertTrue($checker->isHealthy($pdo));
    }

    public function testPdoConnectionUnhealthy(): void
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('getAttribute')
            ->willThrowException(new \PDOException('MySQL server has gone away'));

        $checker = new TcpConnectionHealthCheck();

        $this->assertFalse($checker->isHealthy($pdo));
    }

    public function testResourceWithIsConnectedMethod(): void
    {
        $resource = new class() {
            private bool $connected = true;

            public function isConnected(): bool
            {
                return $this->connected;
            }
        };

        $checker = new TcpConnectionHealthCheck();

        $this->assertTrue($checker->isHealthy($resource));
    }

    public function testResourceWithPingMethod(): void
    {
        $resource = new class() {
            public function ping(): string
            {
                return '+PONG';
            }
        };

        $checker = new TcpConnectionHealthCheck();

        $this->assertTrue($checker->isHealthy($resource));
    }

    public function testResourceWithPingMethodReturningFalse(): void
    {
        $resource = new class() {
            public function ping(): bool
            {
                return false;
            }
        };

        $checker = new TcpConnectionHealthCheck();

        $this->assertFalse($checker->isHealthy($resource));
    }

    public function testUnknownResourceType(): void
    {
        $resource = new class() {
            // No standard methods
        };

        $checker = new TcpConnectionHealthCheck();

        // Unknown resource types default to true (assume healthy)
        $this->assertTrue($checker->isHealthy($resource));
    }

    public function testRedisLikeResource(): void
    {
        // Use a real Redis-like object instead of mock
        $redis = new class() {
            public function ping(): string
            {
                return 'PONG';
            }
        };

        $checker = new TcpConnectionHealthCheck();

        $this->assertTrue($checker->isHealthy($redis));
    }
}
