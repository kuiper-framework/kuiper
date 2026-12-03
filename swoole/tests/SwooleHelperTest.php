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

use PHPUnit\Framework\TestCase;

/**
 * SwooleHelper 的扩展探测/缓存语义.
 *
 * 刻意不用类级的扩展 requires 注解：类里混有反向用例
 * （*WhenSwooleNotLoaded / *WhenNotLoaded 专测无扩展路径），类级守卫会
 * 在无扩展环境整类屏蔽，反向用例将永不执行。需要扩展的用例在方法级
 * docblock 里逐个声明 requires 注解；其余用例在无扩展环境同样可执行。
 */
class SwooleHelperTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // 重置静态状态
        $this->resetSwooleHelperState();
    }

    protected function tearDown(): void
    {
        // 清理静态状态
        $this->resetSwooleHelperState();
    }

    private function resetSwooleHelperState(): void
    {
        // 通过反射重置静态属性 $enabled
        $reflection = new \ReflectionClass(SwooleHelper::class);
        $property = $reflection->getProperty('enabled');
        $property->setAccessible(true);
        $property->setValue(null);
    }

    public function testIsEnabledWhenSwooleNotLoaded(): void
    {
        if (extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is loaded, cannot test without Swoole');
        }

        $this->assertFalse(SwooleHelper::isEnabled());
    }

    /**
     * @requires extension swoole
     */
    public function testIsEnabledWhenSwooleLoaded(): void
    {
        $this->assertTrue(SwooleHelper::isEnabled());
    }

    public function testIsEnabledCachesResult(): void
    {
        if (extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is loaded');
        }

        // 第一次调用
        $result1 = SwooleHelper::isEnabled();

        // 第二次调用应该使用缓存
        $result2 = SwooleHelper::isEnabled();

        $this->assertSame($result1, $result2);
        $this->assertFalse($result1);
    }

    /**
     * @requires extension swoole
     */
    public function testRequireSwooleWhenLoaded(): void
    {
        // 应该不抛出异常
        try {
            SwooleHelper::requireSwoole();
            $this->assertTrue(true);
        } catch (\RuntimeException $e) {
            $this->fail('requireSwoole() should not throw when Swoole is loaded');
        }
    }

    public function testRequireSwooleWhenNotLoaded(): void
    {
        if (extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is loaded');
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Swoole extension is required');

        SwooleHelper::requireSwoole();
    }

    public function testIsEnabledReturnsBoolean(): void
    {
        $result = SwooleHelper::isEnabled();

        $this->assertIsBool($result);
    }

    /**
     * @requires extension swoole
     */
    public function testIsEnabledAfterReset(): void
    {
        // 第一次调用
        SwooleHelper::isEnabled();

        // 重置状态
        $this->resetSwooleHelperState();

        // 第二次调用应该重新检测
        $result = SwooleHelper::isEnabled();

        $this->assertTrue($result);
    }

    /**
     * @requires extension swoole
     */
    public function testMultipleRequireSwooleCalls(): void
    {
        // 多次调用不应该有问题
        SwooleHelper::requireSwoole();
        SwooleHelper::requireSwoole();
        SwooleHelper::requireSwoole();

        $this->assertTrue(true);
    }

    public function testIsEnabledWithReflection(): void
    {
        // 通过反射验证静态缓存机制
        $reflection = new \ReflectionClass(SwooleHelper::class);
        $property = $reflection->getProperty('enabled');
        $property->setAccessible(true);

        // 初始状态应该是 null
        $this->assertNull($property->getValue());

        // 调用 isEnabled
        SwooleHelper::isEnabled();

        // 现在应该有值了
        $value = $property->getValue();
        $this->assertIsBool($value);

        // 再次调用应该使用相同的值
        $value2 = $property->getValue();
        $this->assertSame($value, $value2);
    }

    /**
     * @requires extension swoole
     */
    public function testIsEnabledConsistency(): void
    {
        // 多次调用应该返回一致的结果
        $results = [];
        for ($i = 0; $i < 5; ++$i) {
            $results[] = SwooleHelper::isEnabled();
        }

        // 所有结果应该相同
        $this->assertCount(1, array_unique($results));
        $this->assertTrue($results[0]);
    }

    public function testRequireSwooleExceptionMessage(): void
    {
        if (extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is loaded');
        }

        try {
            SwooleHelper::requireSwoole();
            $this->fail('Expected RuntimeException to be thrown');
        } catch (\RuntimeException $e) {
            $this->assertEquals('Swoole extension is required', $e->getMessage());
        }
    }

    /**
     * @requires extension swoole
     */
    public function testSwooleExtensionVersionNotRelevant(): void
    {
        // isEnabled 只检查扩展是否加载，不关心版本
        $this->assertTrue(SwooleHelper::isEnabled());

        // 不应该因为 Swoole 版本而抛出异常
        SwooleHelper::requireSwoole();

        $this->assertTrue(true);
    }
}
