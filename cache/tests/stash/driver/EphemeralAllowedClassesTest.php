<?php

declare(strict_types=1);

namespace kuiper\cache\stash\driver;

use PHPUnit\Framework\TestCase;

class EphemeralAllowedClassesFixture
{
    public string $name = 'foo';
}

/**
 * allowedClasses 白名单必须真正生效（此前配置键被 mapKeys 改名后静默失效）。
 */
class EphemeralAllowedClassesTest extends TestCase
{
    public function testWhitelistedClassIsRestored(): void
    {
        $driver = new Ephemeral(['allowedClasses' => [EphemeralAllowedClassesFixture::class]]);
        $driver->storeData('key', ['obj' => new EphemeralAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');

        $this->assertIsArray($data);
        $this->assertInstanceOf(EphemeralAllowedClassesFixture::class, $data['data']['obj'] ?? null);
    }

    public function testClassOutsideWhitelistBecomesIncomplete(): void
    {
        $driver = new Ephemeral(['allowedClasses' => []]);
        $driver->storeData('key', ['obj' => new EphemeralAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');

        $this->assertIsArray($data);
        $this->assertInstanceOf(\__PHP_Incomplete_Class::class, $data['data']['obj'] ?? null);
    }

    /**
     * 选项键名统一为 camelCase：snake 别名（allowed_classes）不再被识别.
     * 原 testCamelCaseKeyIsAlsoAccepted 断言固化了 snake/camel 双别名并存
     * 的过渡行为，别名删除后改为断言 snake 键被忽略（落到默认 true）.
     */
    public function testSnakeCaseKeyIsNoLongerAccepted(): void
    {
        $driver = new Ephemeral(['allowed_classes' => []]);
        $driver->storeData('key', ['obj' => new EphemeralAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');

        // snake 键被忽略 → 白名单未生效 → 默认允许一切类，对象正常恢复
        $this->assertInstanceOf(EphemeralAllowedClassesFixture::class, $data['data']['obj'] ?? null);
    }

    public function testDefaultAllowsEverything(): void
    {
        $driver = new Ephemeral();
        $driver->storeData('key', ['obj' => new EphemeralAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');

        $this->assertIsArray($data);
        $this->assertInstanceOf(EphemeralAllowedClassesFixture::class, $data['data']['obj'] ?? null);
    }
}
