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

namespace kuiper\task\consumer;

use PHPUnit\Framework\TestCase;

class PoolOptionTest extends TestCase
{
    public function testTubeConfigFromQueryStyleString(): void
    {
        $option = new PoolOption('default');
        $option->setTubeConfig('default=2&important=4');

        self::assertSame([
            ['tube' => 'default', 'concurrency' => 2],
            ['tube' => 'important', 'concurrency' => 4],
        ], $option->getTubeConfig());
    }

    public function testTubeConfigFromJson(): void
    {
        $option = new PoolOption('default');
        $option->setTubeConfig('[{"tube":"default","concurrency":3}]');

        self::assertSame([['tube' => 'default', 'concurrency' => 3]], $option->getTubeConfig());
    }

    public function testTubeConfigFromIntUsesDefaultTube(): void
    {
        $option = new PoolOption('default');
        $option->setTubeConfig(5);

        self::assertSame([['tube' => 'default', 'concurrency' => 5]], $option->getTubeConfig());
    }

    public function testDefaultTubeIsAlwaysRequired(): void
    {
        $option = new PoolOption('default');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('default');
        $option->setTubeConfig('important=4');
    }

    public function testTubeConfigRejectsZeroConcurrency(): void
    {
        $option = new PoolOption('default');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('concurrency');
        $option->setTubeConfig('default=0');
    }

    public function testTubeConfigRejectsEmptyConfig(): void
    {
        $option = new PoolOption('default');

        $this->expectException(\InvalidArgumentException::class);
        $option->setTubeConfig('[]');
    }

    public function testEndpointsAreNormalizedAndValidated(): void
    {
        $option = new PoolOption('default');
        $option->setEndpoints([
            ['host' => 127, 'port' => '11300'], // 类型收窄
            ['host' => '10.0.0.2', 'port' => 11300],
        ]);

        self::assertSame([
            ['host' => '127', 'port' => 11300],
            ['host' => '10.0.0.2', 'port' => 11300],
        ], $option->getEndpoints());
    }

    public function testInvalidEndpointFailsFast(): void
    {
        $option = new PoolOption('default');

        $this->expectException(\InvalidArgumentException::class);
        $option->setEndpoints([['host' => '', 'port' => 11300]]);
    }

    public function testPidfileIncludesAllTubes(): void
    {
        $option = new PoolOption('default');
        $option->setPidPath('/var/run/task-pool');
        $option->setTubeConfig('default=2&important=4');

        self::assertSame('/var/run/task-pool/task-pool-default_important.pid', $option->getPidfile(), '按 tube 名命名：并发调整后 --stop 仍能找到');
    }

    public function testPidfileNullWithoutPidPath(): void
    {
        $option = new PoolOption('default');

        self::assertNull($option->getPidfile(), '未配置 pid 目录时禁用 --stop');
    }

    public function testDefaultsMatchJobQueueProductionValues(): void
    {
        $option = new PoolOption('default');

        self::assertSame(1000, $option->getMaxJobRequest(), '周期重启阈值（防内存泄漏）');
        self::assertSame(10, $option->getDrainTimeout());
        self::assertSame(30, $option->getEndpointRefreshInterval(), 'SRV 重解析周期');
        self::assertSame(1, $option->getSleepInterval());
    }

    public function testSettersValidatePositiveIntegers(): void
    {
        $option = new PoolOption('default');

        $this->expectException(\InvalidArgumentException::class);
        $option->setMaxJobRequest(0);
    }
}
