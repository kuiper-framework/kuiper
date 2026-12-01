<?php

declare(strict_types=1);

namespace kuiper\resilience\core;

use PHPUnit\Framework\TestCase;

class RedisCounterTest extends TestCase
{
    private function requireRedisExtension(): void
    {
        if (!class_exists(\Redis::class)) {
            $this->markTestSkipped('ext-redis is not installed');
        }
    }

    public function testIncrementReturnsNewValue(): void
    {
        $this->requireRedisExtension();
        $redis = new class extends \Redis {
            public function incrBy($key, $value = 1): int|false
            {
                return 42;
            }
        };
        $counter = new RedisCounter($redis, 'k');

        $this->assertSame(42, $counter->increment());
    }

    public function testIncrementFailureThrowsInsteadOfZero(): void
    {
        $this->requireRedisExtension();
        $redis = new class extends \Redis {
            public function incrBy($key, $value = 1): int|false
            {
                return false;
            }

            public function getLastError(): ?string
            {
                return 'WRONGTYPE Operation against a key holding the wrong kind of value';
            }
        };
        $counter = new RedisCounter($redis, 'k');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('WRONGTYPE');
        $counter->increment();
    }

    public function testDecrementFailureThrowsInsteadOfZero(): void
    {
        $this->requireRedisExtension();
        $redis = new class extends \Redis {
            public function decrBy($key, $value = 1): int|false
            {
                return false;
            }

            public function getLastError(): ?string
            {
                return 'WRONGTYPE';
            }
        };
        $counter = new RedisCounter($redis, 'k');

        $this->expectException(\RuntimeException::class);
        $counter->decrement();
    }

    public function testGetReturnsZeroWhenKeyMissing(): void
    {
        $this->requireRedisExtension();
        $redis = new class extends \Redis {
            public function get($key): mixed
            {
                return false;
            }

            public function getLastError(): ?string
            {
                return null;
            }
        };
        $counter = new RedisCounter($redis, 'k');

        $this->assertSame(0, $counter->get());
    }

    public function testGetFailureThrowsInsteadOfZero(): void
    {
        $this->requireRedisExtension();
        $redis = new class extends \Redis {
            public function get($key): mixed
            {
                return false;
            }

            public function getLastError(): ?string
            {
                return 'WRONGTYPE';
            }

            public function clearLastError(): bool
            {
                return true;
            }
        };
        $counter = new RedisCounter($redis, 'k');

        $this->expectException(\RuntimeException::class);
        $counter->get();
    }

    public function testGetNonNumericValueThrows(): void
    {
        $this->requireRedisExtension();
        $redis = new class extends \Redis {
            public function get($key): mixed
            {
                return 'not-a-number';
            }
        };
        $counter = new RedisCounter($redis, 'k');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('non-numeric');
        $counter->get();
    }

    public function testGetNumericStringValue(): void
    {
        $this->requireRedisExtension();
        $redis = new class extends \Redis {
            public function get($key): mixed
            {
                return '7';
            }
        };
        $counter = new RedisCounter($redis, 'k');

        $this->assertSame(7, $counter->get());
    }

    public function testGetIsNotFooledByStaleConnectionError(): void
    {
        // 模拟 phpredis 连接级残留状态：上一条命令 WRONGTYPE 后，getLastError
        // 在 clearLastError() 之前一直返回旧错误；本次 get 的键其实只是不存在
        $this->requireRedisExtension();
        $redis = new class extends \Redis {
            public bool $cleared = false;

            public function get($key): mixed
            {
                return false;
            }

            public function getLastError(): ?string
            {
                return $this->cleared ? null : 'WRONGTYPE Operation against a key holding the wrong kind of value';
            }

            public function clearLastError(): bool
            {
                $this->cleared = true;

                return true;
            }
        };
        $counter = new RedisCounter($redis, 'k');

        $this->assertSame(0, $counter->get());
    }

    public function testGetStaleErrorDoesNotHideRealFailure(): void
    {
        // 清掉残留错误后本次命令仍失败：必须照样抛异常，不能漏报
        $this->requireRedisExtension();
        $redis = new class extends \Redis {
            public function get($key): mixed
            {
                return false;
            }

            public function getLastError(): ?string
            {
                return 'READONLY You cannot write against a read only replica';
            }
        };
        $counter = new RedisCounter($redis, 'k');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('READONLY');
        $counter->get();
    }

    public function testFailureThrowsRedisBackendExceptionWhichRetryIgnoresByDefault(): void
    {
        $this->requireRedisExtension();
        $redis = new class extends \Redis {
            public function incrBy($key, $value = 1): int|false
            {
                return false;
            }

            public function getLastError(): ?string
            {
                return 'WRONGTYPE';
            }
        };
        $counter = new RedisCounter($redis, 'k');

        try {
            $counter->increment();
            $this->fail('increment should throw');
        } catch (RedisBackendException $e) {
            $this->assertInstanceOf(ResilienceException::class, $e);
        }
    }

    public function testSetFailureThrows(): void
    {
        $this->requireRedisExtension();
        $redis = new class extends \Redis {
            public function set($key, $value, $opt = null): \Redis|string|bool
            {
                return false;
            }

            public function getLastError(): ?string
            {
                return 'READONLY';
            }
        };
        $counter = new RedisCounter($redis, 'k');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('set failed');
        $counter->set(1);
    }

    public function testTryConsumeOnRealRedis(): void
    {
        $this->requireRedisExtension();
        $redis = new \Redis();
        try {
            if (!@$redis->connect('127.0.0.1', 6379, 0.2)) {
                $this->markTestSkipped('no local redis server');
            }
        } catch (\RedisException) {
            $this->markTestSkipped('no local redis server');
        }
        $key = 'test:resilience:tryconsume:'.uniqid('', true);
        $redis->set($key, 2);
        $counter = new RedisCounter($redis, $key);

        try {
            $this->assertTrue($counter->tryConsume());
            $this->assertTrue($counter->tryConsume());
            $this->assertFalse($counter->tryConsume());
            $this->assertSame(0, $counter->get());
            $this->assertSame(0, $counter->get());
        } finally {
            $redis->del($key);
        }
    }
}
