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

namespace kuiper\swoole\pool;

/**
 * @deprecated 泛化 Helper 命名且类内只有一个静态方法，请改用
 *             {@see PoolExecutor::withConnection()}，将在下个大版本移除
 */
class PoolHelper
{
    /**
     * @deprecated 请改用 {@see PoolExecutor::withConnection()}，行为完全一致
     */
    public static function call(PoolInterface $pool, callable $call): mixed
    {
        return PoolExecutor::withConnection($pool, $call);
    }
}
