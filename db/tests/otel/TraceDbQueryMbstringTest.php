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

namespace kuiper\db\tests\otel;

use kuiper\db\otel\TraceDbQuery;
use PHPUnit\Framework\TestCase;

/**
 * ext-mbstring 依赖守卫（评审 #6）.
 *
 * TraceDbQuery::truncate() 调 mb_strlen() / mb_substr()，缺扩展时抛 \Error，
 * 而 TraceDbQuery::__invoke() 的 catch(\Throwable) 会把它吞掉——查询埋点
 * 静默丢失。因此 mbstring 必须是硬依赖：让缺扩展的安装在 composer 阶段失败。
 */
class TraceDbQueryMbstringTest extends TestCase
{
    /**
     * 声明守卫：db/composer.json 的 require 必须含 ext-mbstring
     * （拆包仓独立安装时只读本包的 composer.json，不依赖 monorepo 根）.
     */
    public function testPackageRequiresMbstringExtension(): void
    {
        $composer = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/composer.json'),
            true,
            512,
            \JSON_THROW_ON_ERROR
        );

        $this->assertArrayHasKey(
            'ext-mbstring',
            $composer['require'],
            'db 包用了 mb_strlen()/mb_substr()，必须在 require 里声明 ext-mbstring'
        );
        $this->assertSame('*', $composer['require']['ext-mbstring']);
    }

    /**
     * 行为守卫：无 mbstring 的环境（理论上已被 composer 拦在安装阶段）跳过；
     * 有扩展时验证超长 SQL 按字符截断且不切半 UTF-8 多字节字符.
     */
    public function testTruncateDoesNotSplitMultibyteCharacter(): void
    {
        if (!function_exists('mb_strlen') || !function_exists('mb_substr')) {
            $this->markTestSkipped('ext-mbstring 不可用：require 已声明该扩展，缺扩展的安装在 composer 阶段失败');
        }

        // 每组 4 个字符，共 4000 字符，远超 1000 字符上限
        $sql = str_repeat('订单号,', 1000);
        $suffix = '...(with 4000 chars)';

        $truncate = new \ReflectionMethod(TraceDbQuery::class, 'truncate');
        $truncated = $truncate->invoke(null, $sql);

        $this->assertStringEndsWith($suffix, $truncated);
        $this->assertSame(1000, mb_strlen(substr($truncated, 0, -\strlen($suffix))), '按字符截断到上限');
        $this->assertTrue(mb_check_encoding($truncated, 'UTF-8'), '截断不得切半 UTF-8 多字节字符');
    }
}
