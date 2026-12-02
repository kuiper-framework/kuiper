<?php

declare(strict_types=1);

namespace kuiper\cache\stash\driver;

use PHPUnit\Framework\TestCase;

class EphemeralAllowedClassesFixture
{
    public string $name = 'foo';
}

/**
 * 嵌套 fixture：白名单内的宿主类里嵌着白名单外的对象.
 */
class EphemeralNestedHost
{
    /** @var object|null public 属性里的白名单外对象 */
    public $inner;

    /** @var object|null private 属性里的白名单外对象 */
    private $secretInner;

    /**
     * @param object|null $inner       public 属性里的嵌套对象
     * @param object|null $secretInner private 属性里的嵌套对象
     */
    public function __construct(?object $inner = null, ?object $secretInner = null)
    {
        $this->inner = $inner;
        $this->secretInner = $secretInner;
    }
}

/**
 * allowed_classes 白名单必须真正生效（此前配置键被 mapKeys 改名后静默失效）。
 */
class EphemeralAllowedClassesTest extends TestCase
{
    public function testWhitelistedClassIsRestored(): void
    {
        $driver = new Ephemeral(['allowed_classes' => [EphemeralAllowedClassesFixture::class]]);
        $driver->storeData('key', ['obj' => new EphemeralAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');

        $this->assertIsArray($data);
        $this->assertInstanceOf(EphemeralAllowedClassesFixture::class, $data['data']['obj'] ?? null);
    }

    public function testClassOutsideWhitelistIsTreatedAsMiss(): void
    {
        $driver = new Ephemeral(['allowed_classes' => []]);
        $driver->storeData('key', ['obj' => new EphemeralAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');

        // 白名单外的对象反序列化成 __PHP_Incomplete_Class：哑对象属性访问
        // 只有 PHP warning + null，对业务不可用 → 按 miss 处理（与
        // RedisDriver / FileDriver 语义一致），并清除损坏条目
        $this->assertSame([], $data);
        $this->assertSame([], $driver->getData('key'), '损坏条目已被清除');
    }

    /**
     * 旧键名不能被静默忽略：忽略会让白名单从「最严」（[] 禁止一切类）回落成
     * 「最松」（默认允许一切类），安全保护被无声解除。选项键名统一为
     * snake_case 后，早期版本的 camelCase 键保留为 deprecated 别名：
     * 仍然生效并提示迁移。
     */
    public function testCamelCaseAliasIsDeprecatedButStillApplied(): void
    {
        $this->expectUserDeprecationMessageMatches('/allowedClasses.*deprecated/');

        $driver = new Ephemeral(['allowedClasses' => []]);
        $driver->storeData('key', ['obj' => new EphemeralAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');

        // camelCase 别名仍然生效：白名单为空 → 对象退化为 __PHP_Incomplete_Class → miss
        $this->assertSame([], $data);
    }

    /**
     * snake_case 键优先于 camelCase 兼容别名（两种写法同时出现时以 canonical 为准）.
     */
    public function testSnakeCaseKeyWinsOverDeprecatedAlias(): void
    {
        $driver = new Ephemeral([
            'allowedClasses' => [EphemeralAllowedClassesFixture::class],
            'allowed_classes' => [],
        ]);
        $driver->storeData('key', ['obj' => new EphemeralAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');

        $this->assertSame([], $data, 'snake_case 白名单为空 → 对象退化为不完整类 → miss');
    }

    /**
     * canonical 键不触发 deprecation（此前 camelCase 为 canonical 时 snake 键
     * 才触发；统一 snake_case 后方向翻转）.
     */
    public function testCanonicalKeyDoesNotTriggerDeprecation(): void
    {
        $deprecations = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$deprecations): bool {
            $deprecations[] = $errstr;

            return true;
        }, \E_USER_DEPRECATED);
        try {
            $driver = new Ephemeral(['allowed_classes' => []]);
            $driver->storeData('key', ['obj' => new EphemeralAllowedClassesFixture()], time() + 60);
            $driver->getData('key');
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $deprecations, 'canonical 键名不应触发 E_USER_DEPRECATED');
        self::assertSame([], $driver->getData('key'), '白名单为空 → 对象退化为不完整类 → miss');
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
        $driver = new Ephemeral(['allowed_classes' => ['kuiper\cache\stash\driver\EphemeralAllowedClasses*']]);
        $driver->storeData('key', ['obj' => new EphemeralAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');

        $this->assertInstanceOf(EphemeralAllowedClassesFixture::class, $data['data']['obj'] ?? null);
    }

    /**
     * L1 通配不命中 → __PHP_Incomplete_Class → miss（与精确白名单行为一致）.
     */
    public function testUnmatchedWildcardTreatsObjectEntryAsMiss(): void
    {
        $driver = new Ephemeral(['allowed_classes' => ['Other\Namespace\*']]);
        $driver->storeData('key', ['obj' => new EphemeralAllowedClassesFixture()], time() + 60);

        $data = $driver->getData('key');

        $this->assertSame([], $data);
    }

    /**
     * 白名单内的对象嵌套白名单外的对象：整条按 miss 处理并清除
     * （与 RedisDriver / FileDriver 语义一致，检测覆盖任意对象的属性）.
     */
    public function testNestedIncompleteClassIsTreatedAsMissAndCleared(): void
    {
        $driver = new Ephemeral(['allowed_classes' => [EphemeralNestedHost::class]]);
        $host = new EphemeralNestedHost(
            new EphemeralAllowedClassesFixture(),
            new EphemeralAllowedClassesFixture()
        );
        $driver->storeData('key', ['host' => $host], time() + 60);

        $data = $driver->getData('key');

        $this->assertSame([], $data, '嵌套在宿主对象（含 private 属性）里的白名单外对象 → miss');
        $this->assertSame([], $driver->getData('key'), '损坏条目已被清除');
    }

    /**
     * 裸 "*" 在构造时失败（fail-fast），而不是读取时被异常兜底吞成 miss.
     */
    public function testBareWildcardOptionIsRejectedAtConstruction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('allowed_classes=true');

        new Ephemeral(['allowed_classes' => ['*']]);
    }
}
