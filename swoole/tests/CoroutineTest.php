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

use kuiper\swoole\coroutine\Coroutine;
use PHPUnit\Framework\TestCase;

/**
 * Coroutine 门面（kuiper\swoole\coroutine\Coroutine）的启用/禁用语义.
 *
 * 刻意不用类级的扩展 requires 注解：类里混有反向用例
 * （*WithoutSwoole 专测无扩展路径），类级守卫会在无扩展环境整类屏蔽，
 * 反向用例将永不执行。需要扩展的用例在方法级 docblock 里逐个声明
 * requires 注解；WhenDisabled 系列验证的是 isEnabled() 为 false 的
 * fallback 分支，无扩展与有扩展非协程两种环境下语义相同，无需扩展守卫。
 */
class CoroutineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Reset Coroutine state before each test
        $this->resetCoroutineState();
    }

    protected function tearDown(): void
    {
        // Reset Coroutine state after each test
        $this->resetCoroutineState();
    }

    private function resetCoroutineState(): void
    {
        // Clear context and reset hooks
        Coroutine::clearContext();
    }

    /**
     * WhenDisabled 系列用例验证的是「未启用协程」分支（isEnabled() 为 false 时
     * 的 fallback 行为：静态上下文、register_shutdown_function 等）。协程形态
     * （tests/run-with-coroutine.php）下整个 PHPUnit 跑在 Coroutine\run() 内，
     * 扩展必启用，isEnabled() 恒为 true，该分支不可达——若不跳过，断言会
     * 语义反转。这类用例只在普通形态（协程未启用）运行，其协程侧行为由
     * *InCoroutine 系列用例在两种形态下覆盖。
     */
    private function skipInCoroutineForm(): void
    {
        if (Coroutine::isEnabled()) {
            $this->markTestSkipped('协程形态下「未启用协程」分支不可达，本用例仅在普通形态运行');
        }
    }

    /**
     * Swoole 禁区：协程内不能再嵌套 Coroutine\run()（Fatal Unable to call
     * Event::wait()）。协程形态下直接执行回调；普通形态才新起协程。
     */
    private function runInCoroutine(callable $callback): void
    {
        if (Coroutine::isEnabled()) {
            $callback();

            return;
        }

        \Swoole\Coroutine\run($callback);
    }

    public function testIsEnabledWhenDisabled(): void
    {
        $this->skipInCoroutineForm();

        // By default, coroutine is disabled
        $this->assertFalse(Coroutine::isEnabled());
    }

    public function testGetCoroutineIdWhenDisabled(): void
    {
        $this->skipInCoroutineForm();

        // When disabled, should return NOT_COROUTINE_ID (0)
        $this->assertEquals(0, Coroutine::getCoroutineId());
    }

    public function testGetContextWhenDisabled(): void
    {
        $this->skipInCoroutineForm();

        $context = Coroutine::getContext();

        $this->assertInstanceOf(\ArrayObject::class, $context);
        $this->assertEquals(new \ArrayObject(), $context);
    }

    public function testGetContextPersistsWhenDisabled(): void
    {
        $this->skipInCoroutineForm();

        $context1 = Coroutine::getContext();
        $context1['test'] = 'value';

        $context2 = Coroutine::getContext();

        $this->assertSame($context1, $context2);
        $this->assertEquals('value', $context2['test']);
    }

    public function testClearContextWhenDisabled(): void
    {
        $this->skipInCoroutineForm();

        $context = Coroutine::getContext();
        $context['test'] = 'value';

        Coroutine::clearContext();

        $newContext = Coroutine::getContext();

        $this->assertNotSame($context, $newContext);
        $this->assertArrayNotHasKey('test', $newContext->getArrayCopy());
    }

    public function testDeferWhenDisabled(): void
    {
        $this->skipInCoroutineForm();

        $executed = false;

        Coroutine::defer(function () use (&$executed) {
            $executed = true;
        });

        // In non-coroutine mode, defer registers a shutdown function
        // We cannot test execution here, but we verify it doesn't throw
        $this->assertFalse($executed);
    }

    /**
     * @requires extension swoole
     */
    public function testSetHookFlags(): void
    {
        $this->skipInCoroutineForm();

        // This should not throw
        Coroutine::setHookFlags(SWOOLE_HOOK_ALL);

        // After setting flags, coroutine should still be disabled until enable() is called
        $this->assertFalse(Coroutine::isEnabled());
    }

    public function testEnableWithoutSwoole(): void
    {
        if (extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is loaded');
        }

        $this->expectException(\RuntimeException::class);
        // Coroutine::enable() 经 SwooleHelper::requireSwoole() 抛出的消息
        $this->expectExceptionMessage('Swoole extension is required');

        Coroutine::enable();
    }

    /**
     * @requires extension swoole
     */
    public function testEnableWithSwoole(): void
    {
        // This test requires Swoole extension
        // We're testing that enable() doesn't throw when Swoole is loaded
        try {
            Coroutine::enable();
            $this->assertTrue(true); // Didn't throw
        } catch (\Exception $e) {
            $this->fail('enable() should not throw when Swoole is loaded: '.$e->getMessage());
        }
    }

    /**
     * @requires extension swoole
     */
    public function testIsEnabledInCoroutine(): void
    {
        // Test in actual coroutine context
        $this->runInCoroutine(function () {
            Coroutine::enable();
            $this->assertTrue(Coroutine::isEnabled());
            $this->assertGreaterThan(0, Coroutine::getCoroutineId());
        });
    }

    /**
     * @requires extension swoole
     */
    public function testGetContextInCoroutine(): void
    {
        $this->runInCoroutine(function () {
            Coroutine::enable();

            $context = Coroutine::getContext();
            $context['test'] = 'value';

            $this->assertEquals('value', $context['test']);
        });
    }

    /**
     * @requires extension swoole
     */
    public function testDeferInCoroutine(): void
    {
        $this->runInCoroutine(function () {
            Coroutine::enable();

            $executed = false;

            Coroutine::defer(function () use (&$executed) {
                $executed = true;
            });

            // Defer should execute when coroutine ends
            $this->assertFalse($executed);
        });

        // After coroutine ends, defer should have executed
        // Note: We cannot reliably test this in unit test context
    }

    /**
     * @requires extension swoole
     */
    public function testClearContextInCoroutine(): void
    {
        $this->runInCoroutine(function () {
            Coroutine::enable();

            $context = Coroutine::getContext();
            $context['test'] = 'value';

            Coroutine::clearContext();

            // In coroutine mode, clearContext() does nothing
            // The context is managed by Swoole
            $newContext = Coroutine::getContext();
            $this->assertEquals('value', $newContext['test']);
        });
    }
}
