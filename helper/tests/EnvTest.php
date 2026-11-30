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

namespace kuiper\helper;

use PHPUnit\Framework\TestCase;

use function kuiper\helper\env;
use function kuiper\helper\env_bool;

/**
 * env() 契约测试：
 * - 标量默认值（bool/int/float/string/null）按原始类型返回
 * - 值为 "0" 的环境变量不被当作未设置（回归：getenv() 回落路径的 falsy 判断）
 * - 三条取值路径（$_ENV / $_SERVER / getenv 回落）行为一致
 * - 现有调用点写法（(int) env(...)、env(...) ?: 'x'、env(...) === 'true'）行为不变
 */
final class EnvTest extends TestCase
{
    private const NAME = 'KUIPER_TEST_ENV_CONTRACT';

    /**
     * @var array<array-key, mixed>
     */
    private array $envBackup;

    /**
     * @var array<array-key, mixed>
     */
    private array $serverBackup;

    protected function setUp(): void
    {
        $this->envBackup = $_ENV;
        $this->serverBackup = $_SERVER;
        $this->cleanup();
    }

    protected function tearDown(): void
    {
        $_ENV = $this->envBackup;
        $_SERVER = $this->serverBackup;
        $this->cleanup();
    }

    public function testMissingReturnsStringDefault(): void
    {
        $this->assertSame('abc', env(self::NAME, 'abc'));
    }

    public function testMissingReturnsNullByDefault(): void
    {
        $this->assertNull(env(self::NAME));
    }

    public function testMissingReturnsFalseDefaultAsBool(): void
    {
        $value = env(self::NAME, false);
        $this->assertFalse($value);
        $this->assertSame(false, $value);
        $this->assertNotSame('false', $value);
    }

    public function testMissingReturnsIntZeroDefault(): void
    {
        $this->assertSame(0, env(self::NAME, 0));
    }

    public function testMissingReturnsIntDefault(): void
    {
        $this->assertSame(123, env(self::NAME, 123));
    }

    public function testMissingReturnsFloatDefault(): void
    {
        $this->assertSame(1.5, env(self::NAME, 1.5));
    }

    public function testZeroValueFromGetenvIsNotTreatedAsMissing(): void
    {
        // 模拟 variables_order 不含 E 的 SAPI（php-fpm / php -S）：
        // 超全局数组里没有该变量，只有 getenv() 可见
        putenv(self::NAME.'=0');
        $this->assertSame('0', env(self::NAME, '1'));
    }

    public function testZeroValueFromEnvSuperGlobalIsNotTreatedAsMissing(): void
    {
        $_ENV[self::NAME] = '0';
        $this->assertSame('0', env(self::NAME, '1'));
    }

    public function testZeroValueFromServerSuperGlobalIsNotTreatedAsMissing(): void
    {
        $_SERVER[self::NAME] = '0';
        $this->assertSame('0', env(self::NAME, '1'));
    }

    public function testEmptyValueFromGetenvIsReturnedAsIs(): void
    {
        putenv(self::NAME.'=');
        $this->assertSame('', env(self::NAME, '1'));
    }

    public function testValueFromEnvSuperGlobal(): void
    {
        $_ENV[self::NAME] = 'bar';
        $this->assertSame('bar', env(self::NAME, 'foo'));
    }

    public function testValueFromServerSuperGlobal(): void
    {
        $_SERVER[self::NAME] = 'bar';
        $this->assertSame('bar', env(self::NAME, 'foo'));
    }

    public function testValueFromGetenvFallback(): void
    {
        putenv(self::NAME.'=bar');
        $this->assertSame('bar', env(self::NAME, 'foo'));
    }

    public function testNonScalarValueFallsBackToDefault(): void
    {
        $_ENV[self::NAME] = ['array'];
        $this->assertSame('foo', env(self::NAME, 'foo'));
    }

    /**
     * 现有调用点写法必须保持原有语义.
     */
    public function testExistingCallSitePatterns(): void
    {
        $_ENV[self::NAME] = '42';
        $this->assertSame(42, (int) env(self::NAME));

        $_ENV[self::NAME] = '1';
        $this->assertSame('1', env(self::NAME) ?: 'fallback');

        // PHP 语义下 "0" 是 falsy，?: 会取 fallback —— 这是既有行为
        $_ENV[self::NAME] = '0';
        $this->assertSame('fallback', env(self::NAME) ?: 'fallback');

        $_ENV[self::NAME] = 'true';
        $this->assertTrue('true' === env(self::NAME));

        $_ENV[self::NAME] = 'false';
        $this->assertFalse('true' === env(self::NAME));

        // 未设置时 ?: 与 === 的行为不变
        unset($_ENV[self::NAME]);
        $this->assertSame('fallback', env(self::NAME) ?: 'fallback');
        $this->assertFalse('true' === env(self::NAME));
    }

    public function testEnvBoolDefaultsToFalseWhenMissing(): void
    {
        $this->assertFalse(env_bool(self::NAME));
        $this->assertTrue(env_bool(self::NAME, true));
    }

    /**
     * @dataProvider provideTruthyValues
     */
    public function testEnvBoolTruthyValues(string $value): void
    {
        $_ENV[self::NAME] = $value;
        $this->assertTrue(env_bool(self::NAME));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTruthyValues(): iterable
    {
        yield 'one' => ['1'];
        yield 'true' => ['true'];
        yield 'TRUE' => ['TRUE'];
        yield 'True' => ['True'];
        yield 'on' => ['on'];
        yield 'ON' => ['ON'];
        yield 'yes' => ['yes'];
        yield 'YES' => ['YES'];
        yield 'padded' => [' true '];
    }

    /**
     * @dataProvider provideFalsyValues
     */
    public function testEnvBoolFalsyValues(string $value): void
    {
        $_ENV[self::NAME] = $value;
        $this->assertFalse(env_bool(self::NAME));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideFalsyValues(): iterable
    {
        yield 'zero' => ['0'];
        yield 'false' => ['false'];
        yield 'FALSE' => ['FALSE'];
        yield 'off' => ['off'];
        yield 'OFF' => ['OFF'];
        yield 'no' => ['no'];
        yield 'NO' => ['NO'];
        yield 'empty' => [''];
    }

    public function testEnvBoolZeroValueFromGetenvPath(): void
    {
        putenv(self::NAME.'=0');
        $this->assertFalse(env_bool(self::NAME, true));
    }

    public function testEnvBoolTrueValueFromGetenvPath(): void
    {
        putenv(self::NAME.'=yes');
        $this->assertTrue(env_bool(self::NAME, false));
    }

    public function testEnvBoolInvalidValueThrows(): void
    {
        $_ENV[self::NAME] = 'maybe';
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('KUIPER_TEST_ENV_CONTRACT');
        env_bool(self::NAME);
    }

    private function cleanup(): void
    {
        unset($_ENV[self::NAME], $_SERVER[self::NAME]);
        putenv(self::NAME);
    }
}
