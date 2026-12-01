<?php

declare(strict_types=1);

namespace kuiper\resilience\tests\retry;

use kuiper\event\NullEventDispatcher;
use kuiper\helper\Config;
use kuiper\resilience\core\SimpleCounterFactory;
use kuiper\resilience\retry\RetryFactoryImpl;
use PHPUnit\Framework\TestCase;

class RetryFactoryImplTest extends TestCase
{
    public function testApplicationConfigOverridesOptions(): void
    {
        $factory = new RetryFactoryImpl(
            Config::create([
                'application' => [
                    'resilience' => [
                        'retry' => [
                            'default' => ['max_attempts' => 3],
                        ],
                    ],
                ],
            ]),
            new SimpleCounterFactory(),
            new NullEventDispatcher(),
            null,
            ['default' => ['max_attempts' => 5]]
        );

        // 预设 options 优先级低于 application.resilience.retry 配置
        $this->assertSame(3, $factory->createConfig('demo.DemoService')->getMaxAttempts());
    }

    public function testOptionsActAsFallbackWhenConfigAbsent(): void
    {
        $factory = new RetryFactoryImpl(
            Config::create([]),
            new SimpleCounterFactory(),
            new NullEventDispatcher(),
            null,
            ['default' => ['max_attempts' => 5, 'jitter' => 0]]
        );

        $config = $factory->createConfig('demo.DemoService');
        $this->assertSame(5, $config->getMaxAttempts());
        $this->assertSame(0.0, $config->getJitter());
    }

    public function testFullNameOverridesServiceNameOverridesDefault(): void
    {
        $factory = new RetryFactoryImpl(
            Config::create([
                'application' => [
                    'resilience' => [
                        'retry' => [
                            'default' => ['max_attempts' => 1],
                            'demo.DemoService' => ['max_attempts' => 2],
                            'demo.DemoService::getUser' => ['max_attempts' => 4],
                        ],
                    ],
                ],
            ]),
            new SimpleCounterFactory(),
            new NullEventDispatcher()
        );

        $this->assertSame(4, $factory->createConfig('demo.DemoService::getUser')->getMaxAttempts());
        // 不带方法名时按服务名查找
        $this->assertSame(2, $factory->createConfig('demo.DemoService')->getMaxAttempts());
        $this->assertSame(1, $factory->createConfig('other.Service')->getMaxAttempts());
    }

    public function testIntervalFunctionIsParsedFromName(): void
    {
        $factory = new RetryFactoryImpl(
            Config::create([
                'application' => [
                    'resilience' => [
                        'retry' => [
                            'default' => [
                                'interval_function' => 'exponential_backoff',
                                'jitter' => 0,
                            ],
                        ],
                    ],
                ],
            ]),
            new SimpleCounterFactory(),
            new NullEventDispatcher()
        );

        $config = $factory->createConfig('demo.DemoService');
        $this->assertNotNull($config->getIntervalFunction());
        // wait_duration=500, 指数退避第 1 次重试 = 500 * 2 = 1000
        $this->assertSame(1000, $config->getRetryInterval(1, null, null));
    }

    public function testUnknownOptionThrows(): void
    {
        // Arrays::assign 对无匹配 setter 的键静默丢弃，拼写错误必须在边界拦住
        $factory = new RetryFactoryImpl(
            Config::create([
                'application' => [
                    'resilience' => [
                        'retry' => [
                            'default' => ['max_atempts' => 3],
                        ],
                    ],
                ],
            ]),
            new SimpleCounterFactory(),
            new NullEventDispatcher()
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('max_atempts');
        $factory->createConfig('demo.DemoService');
    }
}
