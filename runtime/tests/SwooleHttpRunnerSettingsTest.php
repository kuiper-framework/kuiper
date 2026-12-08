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

namespace kuiper\runtime\tests;

use kuiper\runtime\SwooleHttpRunner;
use PHPUnit\Framework\TestCase;

/**
 * SwooleHttpRunner 的服务器设置构建（环境变量 → swoole settings）.
 *
 * 不启动真实 server：只断言 serverSettings() 的输出，避免单测里阻塞在
 * Swoole\Http\Server::start()。
 */
class SwooleHttpRunnerSettingsTest extends TestCase
{
    /**
     * @var array<string, array{0: string|false, 1: string|false}>
     */
    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'SWOOLE_WORKER_NUM',
            'SWOOLE_ENABLE_COROUTINE',
            'SWOOLE_MAX_REQUEST',
            'SWOOLE_LOG_LEVEL',
            'SWOOLE_PACKAGE_MAX_LENGTH',
        ] as $key) {
            $this->envBackup[$key] = [$_ENV[$key] ?? false, $_SERVER[$key] ?? false];
            unset($_ENV[$key], $_SERVER[$key]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => [$envValue, $serverValue]) {
            if (false === $envValue) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $envValue;
            }
            if (false === $serverValue) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $serverValue;
            }
        }
        parent::tearDown();
    }

    public function testDefaultSettingsMatchSwooleRunnerDefaults(): void
    {
        $settings = SwooleHttpRunner::serverSettings();

        $this->assertSame(4, $settings['worker_num']);
        // 默认开启协程：对齐 v0.8 与 Swoole HTTP server 自身默认（TODO #44）
        $this->assertTrue($settings['enable_coroutine']);
        $this->assertSame(0, $settings['max_request']);
        $this->assertSame(4, $settings['log_level']);
    }

    public function testCoroutineCanBeExplicitlyDisabled(): void
    {
        $_ENV['SWOOLE_ENABLE_COROUTINE'] = 'false';

        $this->assertFalse(SwooleHttpRunner::serverSettings()['enable_coroutine']);
    }

    public function testCoroutineAcceptsBooleanLiterals(): void
    {
        $_ENV['SWOOLE_ENABLE_COROUTINE'] = '1';
        $this->assertTrue(SwooleHttpRunner::serverSettings()['enable_coroutine']);

        $_ENV['SWOOLE_ENABLE_COROUTINE'] = 'off';
        $this->assertFalse(SwooleHttpRunner::serverSettings()['enable_coroutine']);
    }

    public function testInvalidCoroutineValueThrows(): void
    {
        $_ENV['SWOOLE_ENABLE_COROUTINE'] = 'maybe';

        $this->expectException(\InvalidArgumentException::class);
        SwooleHttpRunner::serverSettings();
    }

    public function testPackageMaxLengthIsOmittedWhenEnvNotSet(): void
    {
        $this->assertArrayNotHasKey('package_max_length', SwooleHttpRunner::serverSettings());
    }

    public function testPackageMaxLengthIsPassedThroughWhenEnvSet(): void
    {
        $_ENV['SWOOLE_PACKAGE_MAX_LENGTH'] = '20971520';

        $this->assertSame(20971520, SwooleHttpRunner::serverSettings()['package_max_length']);
    }
}
