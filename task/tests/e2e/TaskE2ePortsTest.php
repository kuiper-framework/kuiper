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

namespace kuiper\task\e2e;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * e2e 端口基准解析：KUIPER_TASK_E2E_PORT_BASE 未设置时默认 18193
 * （5 个偏移端口与历史硬编码值一致），合法值按偏移推导，
 * 非法值（非数字/越界）显式抛异常不静默回退.
 */
class TaskE2ePortsTest extends TestCase
{
    private string|false $originalEnv;

    protected function setUp(): void
    {
        $this->originalEnv = getenv(TaskE2ePorts::ENV);
    }

    protected function tearDown(): void
    {
        if (false === $this->originalEnv) {
            putenv(TaskE2ePorts::ENV);
        } else {
            putenv(TaskE2ePorts::ENV.'='.$this->originalEnv);
        }
    }

    public function testUnsetEnvKeepsLegacyPorts(): void
    {
        putenv(TaskE2ePorts::ENV);

        self::assertSame(18193, TaskE2ePorts::base(), '默认基准与历史硬编码一致');
        self::assertSame(
            [18193, 18194, 18195, 18196, 18197],
            array_map(static fn (int $offset): int => TaskE2ePorts::port($offset), range(0, 4)),
            '未设置环境变量时 5 个端口不变'
        );
        self::assertSame(TaskE2ePorts::DEFAULT_BASE, TaskE2ePorts::parseBase(false));
    }

    public function testCustomBaseOffsets(): void
    {
        putenv(TaskE2ePorts::ENV.'=28193');

        self::assertSame(28193, TaskE2ePorts::base());
        self::assertSame(
            [28193, 28194, 28195, 28196, 28197],
            array_map(static fn (int $offset): int => TaskE2ePorts::port($offset), range(0, 4)),
            '合法基准按偏移推导 5 个端口'
        );
    }

    public function testBoundaryBases(): void
    {
        putenv(TaskE2ePorts::ENV.'=1024');
        self::assertSame(1024, TaskE2ePorts::port(0), '下界 1024 可用');
        self::assertSame(1028, TaskE2ePorts::port(4));

        putenv(TaskE2ePorts::ENV.'=65531');
        self::assertSame(65531, TaskE2ePorts::port(0), '上界 65531（base+4=65535）可用');
        self::assertSame(65535, TaskE2ePorts::port(4));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidBaseProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'letters' => ['abc'];
        yield 'trailing garbage' => ['18193abc'];
        yield 'leading space' => [' 18193'];
        yield 'trailing space' => ['18193 '];
        yield 'negative' => ['-1'];
        yield 'decimal' => ['18193.5'];
        yield 'scientific' => ['1e4'];
        yield 'hex' => ['0x47A1'];
        yield 'zero' => ['0'];
        yield 'privileged' => ['80'];
        yield 'above range' => ['65532'];
        yield 'overflow' => ['99999999999999999999'];
    }

    #[DataProvider('invalidBaseProvider')]
    public function testInvalidBaseThrows(string $raw): void
    {
        putenv(TaskE2ePorts::ENV.'='.$raw);

        try {
            TaskE2ePorts::base();
            self::fail("非法值 {$raw} 应抛 InvalidArgumentException");
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString(TaskE2ePorts::ENV, $e->getMessage(), '异常信息指明环境变量名');
            self::assertStringContainsString(var_export($raw, true), $e->getMessage(), '异常信息带原始值');
        }

        $this->expectException(\InvalidArgumentException::class);
        TaskE2ePorts::parseBase($raw);
    }

    public function testOffsetOutOfRangeThrows(): void
    {
        putenv(TaskE2ePorts::ENV);

        $this->expectException(\InvalidArgumentException::class);
        TaskE2ePorts::port(5);
    }

    public function testNegativeOffsetThrows(): void
    {
        putenv(TaskE2ePorts::ENV);

        $this->expectException(\InvalidArgumentException::class);
        TaskE2ePorts::port(-1);
    }

    public function testBindFailureHintOnlyForPortInUse(): void
    {
        self::assertSame('', TaskE2ePorts::bindFailureHint('Fatal error: Uncaught RuntimeException'));
        self::assertStringContainsString(
            TaskE2ePorts::ENV,
            TaskE2ePorts::bindFailureHint('Failed to listen on 127.0.0.1:18193 (reason: Address already in use)')
        );
    }

    public function testUnavailableReasonForOccupiedPort(): void
    {
        $errno = 0;
        $errstr = '';
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($socket, "无法起临时监听：$errstr");
        $address = (string) stream_socket_get_name($socket, false);
        [, $port] = explode(':', $address);

        try {
            $reason = TaskE2ePorts::unavailableReason('127.0.0.1', (int) $port);
            self::assertNotNull($reason, '端口已被占用时给出原因');
            self::assertStringContainsString(TaskE2ePorts::ENV, $reason, '原因里指明换端口的环境变量');
        } finally {
            fclose($socket);
        }
    }
}
