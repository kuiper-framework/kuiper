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

namespace kuiper\task\swoole;

/**
 * 进程内 Swoole Server 实例注册表.
 *
 * SwooleHttpRunner 创建的 server 实例不在容器里（run() 局部变量），
 * worker 进程的 onWorkerStart 时由 runner 注册进来，之后每个进程内
 * 需要操作 server 的组件（如 Queue 的 task()/finish()）从这里取。
 *
 * 每个 Swoole worker / task worker 都是独立进程，静态注册表天然是
 * 进程级单例；跨进程不会共享。
 */
final class SwooleServerRegistry
{
    private static ?\Swoole\Server $server = null;

    private function __construct()
    {
    }

    public static function setServer(\Swoole\Server $server): void
    {
        self::$server = $server;
    }

    public static function getServer(): \Swoole\Server
    {
        if (null === self::$server) {
            throw new \LogicException('Swoole server is not registered: SwooleServerRegistry::setServer() must be called in onWorkerStart before use');
        }

        return self::$server;
    }

    public static function hasServer(): bool
    {
        return null !== self::$server;
    }

    /** @internal 测试用 */
    public static function reset(): void
    {
        self::$server = null;
    }
}
