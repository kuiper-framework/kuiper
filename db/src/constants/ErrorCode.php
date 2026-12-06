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

namespace kuiper\db\constants;

final class ErrorCode
{
    public const CR_SERVER_GONE_ERROR = 2006;
    public const CR_SERVER_LOST = 2013;
    public const ER_LOCK_WAIT_TIMEOUT = 1205;
    public const ER_LOCK_DEADLOCK = 1213;

    /**
     * 断连类错误消息片段（不区分大小写子串匹配）：
     * 覆盖 PDOException 消息兜底与 mysqlnd 网络层告警——后者被应用全局
     * error handler 升级成 ErrorException（如空闲超过 wait_timeout 后
     * 服务端优雅关闭时抛出的「Packets out of order」）.
     */
    private const DISCONNECT_MESSAGES = [
        'packets out of order',
        'mysql server has gone away',
        'lost connection to mysql server',
    ];

    public static function isRetryable(\PDOException $e): bool
    {
        return isset($e->errorInfo[1])
            && in_array($e->errorInfo[1], [self::CR_SERVER_LOST, self::CR_SERVER_GONE_ERROR], true);
    }

    /**
     * 连接已断（服务端关闭 / 网络中断），客户端需重建连接后重试.
     *
     * 比 {@see isRetryable()} 更宽：不限定 \PDOException（mysqlnd 告警
     * 升级成的 ErrorException 不经过 PDO 错误机制），并在驱动错误码之外
     * 用消息片段兜底（errorInfo 缺驱动码的场景）。仅限断连类错误——
     * 语法 / 约束等业务错误不在判定内.
     */
    public static function isDisconnectError(\Throwable $e): bool
    {
        if ($e instanceof \PDOException
            && isset($e->errorInfo[1])
            && in_array($e->errorInfo[1], [self::CR_SERVER_LOST, self::CR_SERVER_GONE_ERROR], true)) {
            return true;
        }

        $message = strtolower($e->getMessage());
        foreach (self::DISCONNECT_MESSAGES as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }
}
