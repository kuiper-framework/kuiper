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
 * @requires extension swoole
 */
class CoroutineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is not loaded');
        }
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

    public function testIsEnabledWhenDisabled(): void
    {
        // By default, coroutine is disabled
        $this->assertFalse(Coroutine::isEnabled());
    }

    public function testGetCoroutineIdWhenDisabled(): void
    {
        // When disabled, should return NOT_COROUTINE_ID (0)
        $this->assertEquals(0, Coroutine::getCoroutineId());
    }

    public function testGetContextWhenDisabled(): void
    {
        $context = Coroutine::getContext();

        $this->assertInstanceOf(\ArrayObject::class, $context);
        $this->assertEquals(new \ArrayObject(), $context);
    }

    public function testGetContextPersistsWhenDisabled(): void
    {
        $context1 = Coroutine::getContext();
        $context1['test'] = 'value';

        $context2 = Coroutine::getContext();

        $this->assertSame($context1, $context2);
        $this->assertEquals('value', $context2['test']);
    }

    public function testClearContextWhenDisabled(): void
    {
        $context = Coroutine::getContext();
        $context['test'] = 'value';

        Coroutine::clearContext();

        $newContext = Coroutine::getContext();

        $this->assertNotSame($context, $newContext);
        $this->assertArrayNotHasKey('test', $newContext->getArrayCopy());
    }

    public function testDeferWhenDisabled(): void
    {
        $executed = false;

        Coroutine::defer(function () use (&$executed) {
            $executed = true;
        });

        // In non-coroutine mode, defer registers a shutdown function
        // We cannot test execution here, but we verify it doesn't throw
        $this->assertFalse($executed);
    }

    public function testSetHookFlags(): void
    {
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
        $this->expectExceptionMessage('Swoole extension is not loaded');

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
        \Swoole\Coroutine\run(function () {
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
        \Swoole\Coroutine\run(function () {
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
        \Swoole\Coroutine\run(function () {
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
        \Swoole\Coroutine\run(function () {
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
