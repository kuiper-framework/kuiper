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

namespace kuiper\cache\stash\driver;

use PHPUnit\Framework\TestCase;

/**
 * 驱动选项键名统一为 snake_case（对外配置面）/ camelCase（驱动内部属性）.
 *
 * RedisDriver 的选项一直是 snake_case（allowed_classes、index_cache_ttl），
 * Ephemeral 此前是 camelCase——同名选项两个驱动写法不同，手工构建驱动时容易
 * 传错键名（传错的键会被静默忽略，配置形同虚设）。统一后：
 * - canonical 键是 snake_case；
 * - 早期版本的 camelCase 键保留为兼容别名：仍然生效，但触发
 *   E_USER_DEPRECATED 提示迁移；
 * - 同名的两种写法同时出现时以 snake_case 为准。
 */
class EphemeralOptionKeysTest extends TestCase
{
    public function testSnakeCaseKeysAreCanonicalAndApplied(): void
    {
        $driver = new Ephemeral([
            'max_items' => 32,
            'serialize' => false,
            'fill_rate' => 0.25,
            'max_lifetime' => 90,
            'time_factory' => static fn (): int => 1000,
            'allowed_classes' => false,
        ]);

        self::assertSame(32, self::read($driver, 'maxItems'));
        self::assertFalse(self::read($driver, 'serialized'));
        self::assertSame(0.25, self::read($driver, 'fillRate'));
        self::assertSame(90, self::read($driver, 'maxLifetimeSeconds'));
        self::assertFalse(self::read($driver, 'allowedClasses'));
    }

    /**
     * canonical 键名不触发 deprecation（配置面直接用 snake_case，不应有噪音）.
     */
    public function testCanonicalKeysDoNotTriggerDeprecation(): void
    {
        $deprecations = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$deprecations): bool {
            $deprecations[] = $errstr;

            return true;
        }, \E_USER_DEPRECATED);
        try {
            new Ephemeral(['max_items' => 8, 'max_lifetime' => 5]);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $deprecations);
    }

    /**
     * camelCase 兼容别名：仍然生效，但提示迁移.
     */
    public function testCamelCaseAliasIsStillAppliedAndDeprecated(): void
    {
        $this->expectUserDeprecationMessageMatches('/maxItems.*deprecated/');

        $driver = new Ephemeral(['maxItems' => 16]);

        self::assertSame(16, self::read($driver, 'maxItems'));
    }

    /**
     * 同名的两种写法同时出现时以 canonical（snake_case）为准.
     */
    public function testCanonicalKeyWinsOverCamelCaseAlias(): void
    {
        $driver = new Ephemeral([
            'maxItems' => 16,
            'max_items' => 64,
        ]);

        self::assertSame(64, self::read($driver, 'maxItems'));
    }

    /**
     * 未知选项在装配期显式失败（与 swoole 包的 PoolConfig 一致）：静默忽略
     * 会让用户误以为配置已生效——拼错的键名让容量/白名单等设置形同虚设。
     */
    public function testUnknownOptionIsRejectedAtConstruction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown Ephemeral option: "max_item"');

        new Ephemeral(['max_item' => 10]);
    }

    /**
     * 读取驱动内部属性（用于断言「对外键名 → 对内属性」的映射）.
     */
    private static function read(Ephemeral $driver, string $property): mixed
    {
        $reader = \Closure::bind(static fn (Ephemeral $d): mixed => $d->{$property}, null, Ephemeral::class);
        self::assertInstanceOf(\Closure::class, $reader);

        return $reader($driver);
    }
}
