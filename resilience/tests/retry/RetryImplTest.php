<?php

declare(strict_types=1);

namespace kuiper\resilience\tests\retry;

use kuiper\resilience\core\MockClock;
use kuiper\resilience\core\SimpleCounterFactory;
use kuiper\resilience\retry\exception\MaxRetriesExceededException;
use kuiper\resilience\retry\RetryConfig;
use kuiper\resilience\retry\RetryImpl;
use PHPUnit\Framework\TestCase;

class RetryImplTest extends TestCase
{
    public function testFirstSuccessWithoutRetry(): void
    {
        $retry = $this->createRetry();
        $calls = 0;

        $result = $retry->call(static function () use (&$calls): string {
            ++$calls;

            return 'ok';
        });

        $this->assertSame('ok', $result);
        $this->assertSame(1, $calls);
        $metrics = $retry->getMetrics();
        $this->assertSame(1, $metrics->getNumberOfSuccessfulCallsWithoutRetryAttempt());
        $this->assertSame(0, $metrics->getNumberOfFailedCallsWithRetryAttempt());
    }

    public function testSucceedsAfterRetry(): void
    {
        $retry = $this->createRetry(maxAttempts: 3);
        $calls = 0;

        $result = $retry->call(static function () use (&$calls): string {
            ++$calls;
            if ($calls < 3) {
                throw new \RuntimeException('transient');
            }

            return 'ok';
        });

        $this->assertSame('ok', $result);
        $this->assertSame(3, $calls);
        $this->assertSame(1, $retry->getMetrics()->getNumberOfSuccessfulCallsWithRetryAttempt());
    }

    public function testThrowsLastExceptionWhenExhausted(): void
    {
        $retry = $this->createRetry(maxAttempts: 2);

        try {
            $retry->call(static fn (): string => throw new \RuntimeException('always fails'));
            $this->fail('should throw the last exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('always fails', $e->getMessage());
        }
        $this->assertSame(1, $retry->getMetrics()->getNumberOfFailedCallsWithRetryAttempt());
    }

    public function testFailAfterMaxAttemptsWrapsException(): void
    {
        $retry = $this->createRetry(maxAttempts: 2, failAfterMaxAttempts: true);

        try {
            $retry->call(static fn (): string => throw new \RuntimeException('always fails'));
            $this->fail('should throw MaxRetriesExceededException');
        } catch (MaxRetriesExceededException $e) {
            $this->assertSame('always fails', $e->getPrevious()?->getMessage());
        }
    }

    public function testResultRetryExhaustedReturnsLastResult(): void
    {
        $retry = new RetryImpl(
            'retry.result',
            RetryConfig::builder()
                ->setMaxAttempts(2)
                ->setRetryOnResult(static fn (object $r, mixed $result): bool => 'bad' === $result)
                ->setJitter(0)
                ->build(),
            new MockClock(),
            new SimpleCounterFactory()
        );

        $this->assertSame('bad', $retry->call(static fn (): string => 'bad'));
        $this->assertSame(1, $retry->getMetrics()->getNumberOfFailedCallsWithRetryAttempt());
    }

    public function testResultRetryExhaustedThrowsWhenFailAfterMaxAttempts(): void
    {
        $retry = new RetryImpl(
            'retry.result2',
            RetryConfig::builder()
                ->setMaxAttempts(2)
                ->setRetryOnResult(static fn (object $r, mixed $result): bool => 'bad' === $result)
                ->setFailAfterMaxAttempts(true)
                ->setJitter(0)
                ->build(),
            new MockClock(),
            new SimpleCounterFactory()
        );

        $this->expectException(MaxRetriesExceededException::class);
        $retry->call(static fn (): string => 'bad');
    }

    public function testErrorsAreNotRetried(): void
    {
        $retry = $this->createRetry(maxAttempts: 3);
        $calls = 0;

        try {
            $retry->call(static function () use (&$calls): never {
                ++$calls;

                throw new \TypeError('programming error');
            });
            $this->fail('TypeError should be rethrown');
        } catch (\TypeError) {
            // expected
        }

        // \Error 默认不重试：只调用一次
        $this->assertSame(1, $calls);
        $this->assertSame(1, $retry->getMetrics()->getNumberOfFailedCallsWithoutRetryAttempt());
    }

    public function testConsecutiveCallsHaveIndependentRetryState(): void
    {
        $retry = $this->createRetry(maxAttempts: 3);

        // 第一次调用：2 次失败后成功，消耗重试配额
        $calls = 0;
        $retry->call(static function () use (&$calls): string {
            ++$calls;
            if ($calls < 3) {
                throw new \RuntimeException('transient');
            }

            return 'first';
        });

        // 第二次调用必须从 0 开始计数，而不是沿用第一次的 2 次
        $calls = 0;
        $result = $retry->call(static function () use (&$calls): string {
            ++$calls;
            if ($calls < 3) {
                throw new \RuntimeException('transient');
            }

            return 'second';
        });

        $this->assertSame('second', $result);
        $this->assertSame(3, $calls);
        $this->assertSame(2, $retry->getMetrics()->getNumberOfSuccessfulCallsWithRetryAttempt());
    }

    private function createRetry(int $maxAttempts = 3, bool $failAfterMaxAttempts = false): RetryImpl
    {
        return new RetryImpl(
            'retry.test',
            RetryConfig::builder()
                ->setMaxAttempts($maxAttempts)
                ->setFailAfterMaxAttempts($failAfterMaxAttempts)
                ->setJitter(0)
                ->build(),
            new MockClock(),
            new SimpleCounterFactory()
        );
    }

    public function testGetMetricsReturnsStableInstanceWithLiveValues(): void
    {
        $retry = $this->createRetry(maxAttempts: 2);

        // getMetrics 返回稳定实例（与 CircuitBreakerImpl 同一 API 语义），
        // 且读数随调用实时更新
        $metrics = $retry->getMetrics();
        $this->assertSame($metrics, $retry->getMetrics());
        $this->assertSame(0, $metrics->getNumberOfFailedCallsWithRetryAttempt());

        try {
            $retry->call(static fn (): string => throw new \RuntimeException('always fails'));
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertSame(1, $metrics->getNumberOfFailedCallsWithRetryAttempt());
    }
}
