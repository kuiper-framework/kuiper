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
use PHPUnit\Framework\TestCase;

class PoolConfigTest extends TestCase
{
    public function testDefaultValues(): void
    {
        $config = new PoolConfig();

        $this->assertEquals(1, $config->getMinConnections());
        $this->assertEquals(10, $config->getMaxConnections());
        $this->assertEquals(10.0, $config->getConnectTimeout());
        $this->assertEquals(3.0, $config->getWaitTimeout());
        $this->assertEquals(-1, $config->getHeartbeat());
        $this->assertEquals(-1, $config->getMaxIdleTime());
        $this->assertEquals(300, $config->getAgedTimeout());
    }

    public function testCustomValues(): void
    {
        $config = new PoolConfig([
            'min_connections' => 5,
            'max_connections' => 100,
            'connect_timeout' => 30.0,
            'wait_timeout' => 10.0,
            'heartbeat' => 60.0,
            'max_idle_time' => 300.0,
            'aged_timeout' => 3600.0,
        ]);

        $this->assertEquals(5, $config->getMinConnections());
        $this->assertEquals(100, $config->getMaxConnections());
        $this->assertEquals(30.0, $config->getConnectTimeout());
        $this->assertEquals(10.0, $config->getWaitTimeout());
        $this->assertEquals(60.0, $config->getHeartbeat());
        $this->assertEquals(300.0, $config->getMaxIdleTime());
        $this->assertEquals(3600.0, $config->getAgedTimeout());
    }

    public function testInvalidMaxConnections(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('maxConnections must be between 1 and 10000');

        new PoolConfig(['max_connections' => 0]);
    }

    public function testInvalidMaxConnectionsTooLarge(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('maxConnections must be between 1 and 10000');

        new PoolConfig(['max_connections' => 10001]);
    }

    public function testInvalidMinConnections(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('minConnections must be between 0 and 1000');

        new PoolConfig(['min_connections' => -1]);
    }

    public function testInvalidWaitTimeout(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        // 原断言固化了提示语与校验器不符的缺陷：校验器拒绝 0（>0），提示语却写 "between 0 and 300"
        $this->expectExceptionMessage('waitTimeout must be greater than 0 and at most 300 seconds');

        new PoolConfig(['wait_timeout' => 0]);
    }

    public function testInvalidAgedTimeout(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        // 原断言固化了提示语与校验器不符的缺陷：校验器拒绝 0（>0），提示语却写 "between 0 and 86400"
        $this->expectExceptionMessage('agedTimeout must be -1 or between 1 and 86400 seconds');

        new PoolConfig(['aged_timeout' => -2]);
    }

    public function testMinConnectionsGreaterThanMax(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('minConnections (100) cannot be greater than maxConnections (10)');

        new PoolConfig([
            'min_connections' => 100,
            'max_connections' => 10,
        ]);
    }

    public function testUnknownOptionThrowsException(): void
    {
        // 原实现静默忽略未知键（如漏写 s 的 max_connection），配置错误在生产不可见
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown pool option: "maxConnection"');

        new PoolConfig([
            'max_connection' => 5,
        ]);
    }

    public function testHealthCheckTypeMismatchThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('healthCheck must implement');

        new PoolConfig([
            'health_check' => 'not-a-health-check',
        ]);
    }

    public function testValidNegativeTimeValues(): void
    {        $config = new PoolConfig([
            'heartbeat' => -1,
            'max_idle_time' => -1,
            'aged_timeout' => -1,
        ]);

        $this->assertEquals(-1, $config->getHeartbeat());
        $this->assertEquals(-1, $config->getMaxIdleTime());
        $this->assertEquals(-1, $config->getAgedTimeout());
    }

    public function testSetHealthCheck(): void
    {
        $healthCheck = $this->createMock(\kuiper\swoole\pool\ConnectionHealthCheckInterface::class);
        $config = new PoolConfig(['health_check' => $healthCheck]);

        $this->assertSame($healthCheck, $config->getHealthCheck());
    }

    public function testHealthCheckSetter(): void
    {
        $config = new PoolConfig();
        $this->assertNull($config->getHealthCheck());

        $healthCheck = $this->createMock(\kuiper\swoole\pool\ConnectionHealthCheckInterface::class);
        $config->setHealthCheck($healthCheck);

        $this->assertSame($healthCheck, $config->getHealthCheck());
    }

    public function testSnakeCaseOptions(): void
    {
        $config = new PoolConfig([
            'max_connections' => 50,
            'wait_timeout' => 5.0,
            'aged_timeout' => 1800.0,
        ]);

        $this->assertEquals(50, $config->getMaxConnections());
        $this->assertEquals(5.0, $config->getWaitTimeout());
        $this->assertEquals(1800.0, $config->getAgedTimeout());
    }

    public function testKebabCaseOptions(): void
    {
        $config = new PoolConfig([
            'max-connections' => 50,
            'wait-timeout' => 5.0,
        ]);

        $this->assertEquals(50, $config->getMaxConnections());
        $this->assertEquals(5.0, $config->getWaitTimeout());
    }
}
