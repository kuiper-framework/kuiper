<?php

declare(strict_types=1);

namespace kuiper\resilience\tests\retry;

use kuiper\resilience\circuitbreaker\exception\CallNotPermittedException;
use kuiper\resilience\retry\exception\MaxRetriesExceededException;
use kuiper\resilience\retry\RetryConfig;
use PHPUnit\Framework\TestCase;

class RetryConfigTest extends TestCase
{
    public function testIgnoreExceptionsHaveHighestPriority(): void
    {
        $config = RetryConfig::builder()
            ->setRetryExceptions([\DomainException::class])
            ->setIgnoreExceptions([\DomainException::class])
            ->build();

        $this->assertFalse($config->shouldRetryOnException(new \DomainException('ignored')));
    }

    public function testDefaultAssemblyIgnoresBusinessExceptions(): void
    {
        $config = RetryConfig::builder()
            ->setIgnoreExceptions([
                \kuiper\rpc\exception\RpcResponseException::class,
                \InvalidArgumentException::class,
            ])
            ->build();

        $this->assertFalse($config->shouldRetryOnException(new \InvalidArgumentException('bad params')));
        $this->assertTrue($config->shouldRetryOnException(new \RuntimeException('network error')));
    }

    public function testRetryExceptionsActAsWhitelist(): void
    {
        $config = RetryConfig::builder()
            ->setRetryExceptions([\DomainException::class])
            ->build();

        $this->assertTrue($config->shouldRetryOnException(new \DomainException('retryable')));
        // DomainException 的子类命中白名单
        $this->assertTrue($config->shouldRetryOnException(new class('nested') extends \DomainException {}));
        // 白名单外的异常不再重试
        $this->assertFalse($config->shouldRetryOnException(new \RuntimeException('not in whitelist')));
    }

    public function testErrorsAreNotRetriedByDefault(): void
    {
        $config = RetryConfig::builder()->build();

        $this->assertTrue($config->shouldRetryOnException(new \RuntimeException('exception is retried')));
        $this->assertFalse($config->shouldRetryOnException(new \TypeError('programming error is not retried')));
    }

    public function testFrameworkExceptionsAreNotRetriedByDefault(): void
    {
        // 组件异常（熔断拒绝 / 重试耗尽）默认不重试：内层已拒绝时重试只会立刻再失败
        $config = RetryConfig::builder()->build();

        $this->assertFalse($config->shouldRetryOnException(new CallNotPermittedException()));
        $this->assertFalse($config->shouldRetryOnException(new MaxRetriesExceededException('exhausted')));
    }

    public function testFrameworkExceptionCanBeRetriedWhenExplicitlyListed(): void
    {
        $config = RetryConfig::builder()
            ->setRetryExceptions([CallNotPermittedException::class])
            ->build();

        $this->assertTrue($config->shouldRetryOnException(new CallNotPermittedException()));
    }

    public function testExplicitlyListedErrorIsRetried(): void
    {
        $config = RetryConfig::builder()
            ->setRetryExceptions([\TypeError::class])
            ->build();

        $this->assertTrue($config->shouldRetryOnException(new \TypeError('explicitly retryable')));
    }

    public function testRejectsNonPositiveMaxAttempts(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('max_attempts');

        RetryConfig::builder()->setMaxAttempts(0)->build();
    }

    public function testBuiltInExponentialBackoffHonoursConfiguredMaxInterval(): void
    {
        $config = RetryConfig::builder()
            ->setWaitDuration(500)
            ->setMaxInterval(60000)
            ->setJitter(0)
            ->setIntervalFunction(RetryConfig::createIntervalFunction('exponential_backoff'))
            ->build();

        // 500 * 2^5 = 16000：不应被内置默认上限 10000 截断
        $this->assertSame(16000, $config->getRetryInterval(5, null, null));
        // 500 * 2^10 = 512000：按配置的 max_interval 截到 60000
        $this->assertSame(60000, $config->getRetryInterval(10, null, null));
    }
}
