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
     * 选项键名统一为 camelCase 后，旧配置 allowed_classes 不能被静默忽略：
     * 忽略会让白名单从「最严」（[] 禁止一切类）回落成「最松」（默认允许一切类），
     * 安全保护被无声解除。旧键名保留为 deprecated 别名：仍然生效并提示迁移。
     */
    public function testSnakeCaseKeyIsDeprecatedButStillApplied(): void
    {
        $this->expectUserDeprecationMessageMatches('/allowed_classes.*deprecated/');

        $driver = new Ephemeral(['allowed_classes' => []]);
        $driver->storeData('key', ['obj' => new EphemeralAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');

        // snake 键仍然生效：白名单为空 → 对象退化为 __PHP_Incomplete_Class
        $this->assertInstanceOf(\__PHP_Incomplete_Class::class, $data['data']['obj'] ?? null);
    }

    /**
     * camelCase 键优先于旧别名.
     */
    public function testCamelCaseKeyWinsOverDeprecatedAlias(): void
    {
        $driver = new Ephemeral([
            'allowedClasses' => [EphemeralAllowedClassesFixture::class],
            'allowed_classes' => [],
        ]);
        $driver->storeData('key', ['obj' => new EphemeralAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');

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

    /**
     * L1 serialize 路径（默认 serialize=true）同样支持通配白名单：命中还原.
     */
    public function testWildcardAllowedClassesRestoreWhitelistedClass(): void
    {
        $driver = new Ephemeral(['allowedClasses' => ['kuiper\cache\stash\driver\EphemeralAllowedClasses*']]);
        $driver->storeData('key', ['obj' => new EphemeralAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');

        $this->assertInstanceOf(EphemeralAllowedClassesFixture::class, $data['data']['obj'] ?? null);
    }

    /**
     * L1 通配不命中 → __PHP_Incomplete_Class（与精确白名单行为一致）.
     */
    public function testUnmatchedWildcardLeavesIncompleteClass(): void
    {
        $driver = new Ephemeral(['allowedClasses' => ['Other\Namespace\*']]);
        $driver->storeData('key', ['obj' => new EphemeralAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');

        $this->assertInstanceOf(\__PHP_Incomplete_Class::class, $data['data']['obj'] ?? null);
    }

    /**
     * 裸 "*" 在构造时失败（fail-fast），而不是读取时被异常兜底吞成 miss.
     */
    public function testBareWildcardOptionIsRejectedAtConstruction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('allowed_classes=true');

        new Ephemeral(['allowedClasses' => ['*']]);
    }
}
