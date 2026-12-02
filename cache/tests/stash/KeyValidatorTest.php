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

namespace kuiper\cache\stash;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\InvalidArgumentException as Psr6InvalidArgumentException;
use Psr\SimpleCache\InvalidArgumentException as Psr16InvalidArgumentException;

/**
 * KeyValidator 的分支固化：键必须至少包含一个非空分段.
 */
class KeyValidatorTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidKeysProvider(): array
    {
        return [
            '空串' => [''],
            '只有分隔符' => ['/'],
            '多个分隔符' => ['//'],
        ];
    }

    #[DataProvider('invalidKeysProvider')]
    public function testKeyWithoutAnySegmentIsInvalid(string $key): void
    {
        self::assertFalse(KeyValidator::isValid($key));

        $this->expectException(InvalidArgumentException::class);
        KeyValidator::assertValid($key);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function validKeysProvider(): array
    {
        return [
            '单段' => ['user'],
            '多段' => ['user/profile/123'],
            '含空分段' => ['user//profile'],
            '尾部分隔符' => ['user/'],
            '首部分隔符' => ['/user'],
            '冒号不是分隔符' => ['user:123'],
        ];
    }

    #[DataProvider('validKeysProvider')]
    public function testKeyWithAtLeastOneSegmentIsValid(string $key): void
    {
        self::assertTrue(KeyValidator::isValid($key));
        KeyValidator::assertValid($key);
        self::assertSame($key, KeyValidator::normalize($key));
    }

    /**
     * 分段按 "/" 拆分并跳过空分段.
     */
    public function testSegmentsSkipEmptySegments(): void
    {
        self::assertSame(['user'], KeyValidator::segments('user'));
        self::assertSame(['user', 'profile'], KeyValidator::segments('user/profile'));
        self::assertSame(['user', 'profile'], KeyValidator::segments('/user//profile/'));
        self::assertSame([], KeyValidator::segments('//'));
    }

    /**
     * PSR-16 的键必须是字符串：非字符串一律拒绝.
     */
    public function testNormalizeRejectsNonStringKeys(): void
    {
        foreach ([1, 1.5, true, null, [], new \stdClass()] as $key) {
            try {
                KeyValidator::normalize($key);
                self::fail(sprintf('非字符串键 %s 应被拒绝', get_debug_type($key)));
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('non-empty string', $e->getMessage());
            }
        }
    }

    /**
     * 批量校验：任一键非法即整体失败，不返回部分结果.
     */
    public function testNormalizeKeysRejectsTheWholeBatch(): void
    {
        $this->expectException(InvalidArgumentException::class);
        KeyValidator::normalizeKeys(['user', '']);
    }

    /**
     * 批量校验：全部合法时返回字符串键列表.
     */
    public function testNormalizeKeysReturnsNormalizedKeys(): void
    {
        self::assertSame(['user', 'user/profile'], KeyValidator::normalizeKeys(['user', 'user/profile']));
    }

    /**
     * 异常同时满足 PSR-6 与 PSR-16 的标记接口.
     */
    public function testInvalidKeyExceptionSatisfiesBothPsrInterfaces(): void
    {
        try {
            KeyValidator::assertValid('');
            self::fail('非法键应抛异常');
        } catch (InvalidArgumentException $e) {
            self::assertInstanceOf(Psr6InvalidArgumentException::class, $e);
            self::assertInstanceOf(Psr16InvalidArgumentException::class, $e);
        }
    }
}
