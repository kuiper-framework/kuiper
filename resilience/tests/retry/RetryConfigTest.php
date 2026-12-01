<?php

declare(strict_types=1);

namespace kuiper\resilience\tests\retry;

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
}
