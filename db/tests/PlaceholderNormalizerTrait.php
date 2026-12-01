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

namespace kuiper\db;

/**
 * 归一化 aura/sqlquery 的占位符写法，让 SQL 断言与 aura 版本无关。
 *
 * aura/sqlquery 3.x 保留位置占位符 "?"（绑定值键为整数序号），
 * 7.x 会把位置占位符改写成命名占位符 ":__N__"（绑定值键同步变为 __N__）。
 * 两者语义等价，只是 SQL 文本形式不同，因此断言前统一还原成 "?"。
 */
trait PlaceholderNormalizerTrait
{
    protected function normalizePlaceholders(string $sql): string
    {
        return preg_replace('/:__\d+__/', '?', $sql) ?? $sql;
    }
}
