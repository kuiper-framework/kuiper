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

namespace kuiper\swoole\coroutine;

use kuiper\swoole\coroutine\Channel;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * kuiper\swoole\coroutine\Channel（Swoole\Coroutine\Channel 封装）：
 * 带超时的 push / pop 行为.
 *
 * 需要 Swoole 扩展；Channel 只能在协程内使用（push/pop 会抛出
 * "API must be called in the coroutine"），因此用例都在协程里执行。
 *
 */
#[RequiresPhpExtension('swoole')]
class ChannelTest extends TestCase
{
    public function testPushAndPopInFifoOrder(): void
    {
        $result = $this->inCoroutine(static function (Channel $channel): array {
            $channel->push('first');
            $channel->push('second');

            return [$channel->pop(), $channel->pop()];
        });

        $this->assertSame(['first', 'second'], $result);
    }

    public function testSizeReflectsPendingItems(): void
    {
        $result = $this->inCoroutine(static function (Channel $channel): array {
            $sizes = [$channel->size()];
            $channel->push('a');
            $sizes[] = $channel->size();
            $channel->pop();
            $sizes[] = $channel->size();

            return $sizes;
        });

        $this->assertSame([0, 1, 0], $result);
    }

    public function testPushReturnsTrueWhenSpaceAvailable(): void
    {
        $result = $this->inCoroutine(static fn (Channel $channel): bool => $channel->push('a'));

        $this->assertTrue($result);
    }

    public function testPushReturnsFalseWhenChannelIsFullAndTimeoutExpires(): void
    {
        $result = $this->inCoroutine(static function (Channel $channel): bool {
            $channel->push('a');
            $channel->push('b');
            // 容量为 2，已满：带超时的 push 必须返回 false 而不是阻塞
            return $channel->push('c', 0.1);
        });

        $this->assertFalse($result);
    }

    public function testPopReturnsFalseWhenEmptyAndTimeoutExpires(): void
    {
        $elapsed = $this->inCoroutine(static function (Channel $channel): float {
            $start = microtime(true);
            $channel->pop(0.2);

            return microtime(true) - $start;
        });

        $this->assertGreaterThanOrEqual(0.15, $elapsed);
        $this->assertLessThan(2.0, $elapsed);
    }

    public function testPopWithTimeoutReturnsFalseOnEmptyChannel(): void
    {
        $result = $this->inCoroutine(static fn (Channel $channel): mixed => $channel->pop(0.1));

        $this->assertFalse($result);
    }

    public function testPopWithTimeoutReturnsQueuedItem(): void
    {
        $result = $this->inCoroutine(static function (Channel $channel): mixed {
            $channel->push('payload');

            return $channel->pop(0.5);
        });

        $this->assertSame('payload', $result);
    }

    /**
     * 在协程内执行回调（Channel 的 push/pop 只能在协程上下文中调用）.
     *
     * Swoole 禁区：协程内不能再嵌套 Coroutine\run()（Fatal Unable to call
     * Event::wait()）。协程形态（tests/run-with-coroutine.php）下整个
     * PHPUnit 已在协程内，直接执行回调；仅普通形态新起协程。
     */
    private function inCoroutine(callable $callback): mixed
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is not loaded');
        }

        $run = static function () use ($callback, &$result): void {
            $channel = new Channel(2);
            $result = $callback($channel);
            // 及时释放，避免协程结束时仍有未消费的 channel 引用
            unset($channel);
        };

        if (Coroutine::isEnabled()) {
            $run();

            return $result;
        }

        \Swoole\Coroutine\run($run);

        return $result;
    }
}
