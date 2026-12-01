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

namespace kuiper\db\metadata;

/**
 * @deprecated 该哨兵值没有任何生产代码使用（仅测试引用），且无法赋给 typed
 *             property；「显式置 NULL」与「未赋值」的区分已由 Column/MetaModel
 *             的 isset 判定统一承担。将在下个大版本删除。
 */
final class NullValue
{
    private static ?NullValue $INSTANCE = null;

    public static function instance(): NullValue
    {
        if (null === self::$INSTANCE) {
            self::$INSTANCE = new self();
        }

        return self::$INSTANCE;
    }
}
