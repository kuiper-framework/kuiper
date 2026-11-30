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

namespace kuiper\swoole\coroutine;

use kuiper\swoole\SwooleHelper;

final class Coroutine
{
    private const NOT_COROUTINE_ID = 0;

    /**
     * 不开启 SWOOLE_HOOK_CURL.
     *
     * @var int
     */
    private static int $HOOK_FLAGS = 0;

    /**
     * @var \ArrayObject<string, mixed>|null
     */
    private static ?\ArrayObject $CONTEXT = null;

    public static function isEnabled(): bool
    {
        if (!SwooleHelper::isEnabled()) {
            return false;
        }

        return \Swoole\Coroutine::getCid() > self::NOT_COROUTINE_ID;
    }

    public static function enable(): void
    {
        SwooleHelper::requireSwoole();
        // 使用 Co::set() 方式，应在 Server->start() 前调用
        \Swoole\Coroutine::set([
            'hook_flags' => self::$HOOK_FLAGS,
        ]);
    }

    public static function disable(): void
    {
        if (!SwooleHelper::isEnabled()) {
            return;
        }
        \Swoole\Runtime::enableCoroutine(0);
    }

    public static function getCoroutineId(): int
    {
        if (self::isEnabled()) {
            $cid = \Swoole\Coroutine::getCid();

            return is_int($cid) ? $cid : self::NOT_COROUTINE_ID;
        }

        return self::NOT_COROUTINE_ID;
    }

    public static function setHookFlags(int $flags): void
    {
        self::$HOOK_FLAGS = $flags;
    }

    /**
     * @return \ArrayObject<string, mixed>
     */
    public static function getContext(?int $coroutineId = null): \ArrayObject
    {
        if (self::isEnabled()) {
            $context = isset($coroutineId)
                ? \Swoole\Coroutine::getContext($coroutineId)
                : \Swoole\Coroutine::getContext();
            if (!$context instanceof \ArrayObject) {
                return new \ArrayObject();
            }

            return $context;
        }

        // 修复 bug: 使用 !isset 而不是 isset
        if (!isset(self::$CONTEXT)) {
            self::$CONTEXT = new \ArrayObject();
        }

        return self::$CONTEXT;
    }

    public static function clearContext(): void
    {
        if (self::isEnabled()) {
            return;
        }
        self::$CONTEXT = null;
    }

    public static function defer(callable $callback): void
    {
        if (self::isEnabled()) {
            \Swoole\Coroutine::defer($callback);
        } else {
            register_shutdown_function($callback);
        }
    }
}
