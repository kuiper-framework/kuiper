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

namespace kuiper\otel\tests;

use kuiper\otel\log\ExceptionAttributeMapper;
use PHPUnit\Framework\TestCase;

/**
 * ext-mbstring 依赖守卫（评审 #6）.
 *
 * ExceptionAttributeMapper::truncate() 调 mb_strcut()，缺扩展时抛 \Error，
 * 而 OtelLogHandler::write() 的 catch(\Throwable) 会把它吞掉——整条日志
 * 记录被静默丢弃、容器里无任何痕迹。因此 mbstring 必须是硬依赖：让缺扩展
 * 的安装在 composer 阶段失败，而不是运行期丢日志。
 */
class MbstringRequirementTest extends TestCase
{
    /**
     * 声明守卫：otel/composer.json 的 require 必须含 ext-mbstring
     * （拆包仓独立安装时只读本包的 composer.json，不依赖 monorepo 根）.
     */
    public function testPackageRequiresMbstringExtension(): void
    {
        $composer = json_decode(
            (string) file_get_contents(dirname(__DIR__).'/composer.json'),
            true,
            512,
            \JSON_THROW_ON_ERROR
        );

        $this->assertArrayHasKey(
            'ext-mbstring',
            $composer['require'],
            'otel 包用了 mb_strcut()，必须在 require 里声明 ext-mbstring'
        );
        $this->assertSame('*', $composer['require']['ext-mbstring']);
    }

    /**
     * 行为守卫：无 mbstring 的环境（理论上已被 composer 拦在安装阶段）跳过，
     * 不让测试自身因 undefined function 而 fatal；有扩展时验证截断不切半
     * UTF-8 多字节字符.
     */
    public function testTruncateDoesNotSplitMultibyteCharacter(): void
    {
        if (!function_exists('mb_strcut')) {
            $this->markTestSkipped('ext-mbstring 不可用：require 已声明该扩展，缺扩展的安装在 composer 阶段失败');
        }

        $value = str_repeat('订单失败：', 2000);

        $truncated = ExceptionAttributeMapper::truncate($value);

        $this->assertLessThanOrEqual(ExceptionAttributeMapper::MAX_ATTRIBUTE_BYTES, \strlen($truncated));
        $this->assertTrue(mb_check_encoding($truncated, 'UTF-8'), '截断不得切半 UTF-8 多字节字符');
        $this->assertStringEndsWith('...[truncated]', $truncated);
    }
}
