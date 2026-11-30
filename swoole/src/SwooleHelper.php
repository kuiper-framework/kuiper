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

namespace kuiper\swoole;

final class SwooleHelper
{
    private static ?bool $enabled = null;

    public static function isEnabled(): bool
    {
        return self::$enabled ??= extension_loaded('swoole');
    }

    public static function requireSwoole(): void
    {
        if (!self::isEnabled()) {
            throw new \RuntimeException('Swoole extension is required');
        }
    }
}
