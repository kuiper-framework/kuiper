<?php

declare(strict_types=1);

namespace kuiper\resilience\tests\circuitbreaker;

use kuiper\resilience\circuitbreaker\RedisStateStore;
use kuiper\resilience\circuitbreaker\State;
use PHPUnit\Framework\TestCase;

class RedisStateStoreTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(\Redis::class)) {
            $this->markTestSkipped('ext-redis is not installed');
        }
    }

    public function testGetStateMissingKeyReturnsClosed(): void
    {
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

        $this->assertSame(State::CLOSED, (new RedisStateStore($redis))->getState('demo'));
    }

    public function testGetStateReadFailureThrows(): void
    {
        $redis = new class extends \Redis {
            public function get($key): mixed
            {
                return false;
            }

            public function getLastError(): ?string
            {
                return 'WRONGTYPE Operation against a key holding the wrong kind of value';
            }

            public function clearLastError(): bool
            {
                return true;
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('WRONGTYPE');
        (new RedisStateStore($redis))->getState('demo');
    }

    public function testGetStateCorruptedValueThrows(): void
    {
        $redis = new class extends \Redis {
            public function get($key): mixed
            {
                return 'garbage';
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Corrupted');
        (new RedisStateStore($redis))->getState('demo');
    }

    public function testGetStateUnknownValueThrows(): void
    {
        $redis = new class extends \Redis {
            public function get($key): mixed
            {
                return '99';
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unknown state');
        (new RedisStateStore($redis))->getState('demo');
    }

    public function testGetStateReturnsStoredState(): void
    {
        $redis = new class extends \Redis {
            public function get($key): mixed
            {
                return (string) State::OPEN->value;
            }
        };

        $this->assertSame(State::OPEN, (new RedisStateStore($redis))->getState('demo'));
    }

    public function testGetOpenAtReturnsZeroWhenNotOpen(): void
    {
        $redis = new class extends \Redis {
            public function mGet($keys): array|false
            {
                return [(string) State::CLOSED->value, false];
            }
        };

        $this->assertSame(0, (new RedisStateStore($redis))->getOpenAt('demo'));
    }

    public function testGetOpenAtReturnsTimestampWhenOpen(): void
    {
        $redis = new class extends \Redis {
            public function mGet($keys): array|false
            {
                return [(string) State::OPEN->value, '1700000000000'];
            }
        };

        $this->assertSame(1700000000000, (new RedisStateStore($redis))->getOpenAt('demo'));
    }

    public function testGetOpenAtReadFailureThrows(): void
    {
        $redis = new class extends \Redis {
            public function mGet($keys): array|false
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

        $this->expectException(\RuntimeException::class);
        (new RedisStateStore($redis))->getOpenAt('demo');
    }

    public function testGetAttemptsReturnsZeroWhenKeyMissing(): void
    {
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

        $this->assertSame(0, (new RedisStateStore($redis))->getAttempts('demo'));
    }

    public function testGetAttemptsReturnsStoredValue(): void
    {
        $redis = new class extends \Redis {
            public function get($key): mixed
            {
                return '3';
            }
        };

        $this->assertSame(3, (new RedisStateStore($redis))->getAttempts('demo'));
    }

    public function testGetAttemptsReadFailureThrows(): void
    {
        $redis = new class extends \Redis {
            public function get($key): mixed
            {
                return false;
            }

            public function getLastError(): ?string
            {
                return 'WRONGTYPE';
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('failed to read attempts');
        (new RedisStateStore($redis))->getAttempts('demo');
    }

    public function testGetAttemptsCorruptedValueThrows(): void
    {
        // 旧实现走 toInt() 静默归 0，递增退避悄悄失效；现在必须 fail-fast
        $redis = new class extends \Redis {
            public function get($key): mixed
            {
                return 'garbage';
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Corrupted attempts');
        (new RedisStateStore($redis))->getAttempts('demo');
    }

    public function testSetAttemptsWriteFailureThrows(): void
    {
        // 半开配额回满失败若被静默吞掉，熔断器会永远停在半开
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

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('failed to write attempts');
        (new RedisStateStore($redis))->setAttempts('demo', 1);
    }

    public function testSetStateWriteFailureThrows(): void
    {
        $redis = new class extends \Redis {
            public function mSet($values): \Redis|bool
            {
                return false;
            }

            public function getLastError(): ?string
            {
                return 'READONLY';
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('failed to write state');
        (new RedisStateStore($redis))->setState('demo', State::OPEN);
    }

    public function testGetStateIsNotFooledByStaleConnectionError(): void
    {
        // 模拟连接级残留错误：clearLastError() 之后 getLastError 返回 null
        $redis = new class extends \Redis {
            public bool $cleared = false;

            public function get($key): mixed
            {
                return false;
            }

            public function getLastError(): ?string
            {
                return $this->cleared ? null : 'WRONGTYPE';
            }

            public function clearLastError(): bool
            {
                $this->cleared = true;

                return true;
            }
        };

        $this->assertSame(State::CLOSED, (new RedisStateStore($redis))->getState('demo'));
    }
}
