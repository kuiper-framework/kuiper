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

namespace kuiper\task\e2e;

/**
 * task e2e 用例的 HTTP 端口基准：5 个 e2e server 端口统一由环境变量
 * {@see self::ENV}（默认 {@see self::DEFAULT_BASE}）+ 固定偏移得出，
 * 共享开发机上端口被其它服务占用时换基准即可，不必改测试代码.
 *
 * 偏移分配（默认值与历史硬编码端口完全一致）：
 *   +0 18193 SwooleTaskE2eTest   task worker 启用
 *   +1 18194 SwooleTaskE2eTest   task worker 未启用（文件驱动兜底）
 *   +2 18195 ProcessTaskE2eTest  php -S
 *   +3 18196 ProcessTaskE2eTest  swoole server
 *   +4 18197 BeanstalkPoolE2eTest php -S
 */
final class TaskE2ePorts
{
    /**
     * 基准端口环境变量名.
     */
    public const ENV = 'KUIPER_TASK_E2E_PORT_BASE';

    /**
     * 未设置环境变量时的基准端口（保持既有行为）.
     */
    public const DEFAULT_BASE = 18193;

    /**
     * 最大偏移：base + 4 必须落在合法端口范围内.
     */
    public const MAX_OFFSET = 4;

    /**
     * 1024 以下为特权端口，普通用户无法绑定.
     */
    private const MIN_PORT = 1024;

    private const MAX_PORT = 65535;

    /**
     * 当前基准端口（读环境变量，未设置用默认值）.
     */
    public static function base(): int
    {
        return self::parseBase(getenv(self::ENV));
    }

    /**
     * 解析基准端口原始值：未设置（getenv 返回 false）用默认值，
     * 非数字或越界显式抛异常，不静默回退.
     *
     * @param string|false $raw getenv() 的原始值
     *
     * @throws \InvalidArgumentException 值非法（非十进制正整数或越界）
     */
    public static function parseBase(string|false $raw): int
    {
        if (false === $raw) {
            return self::DEFAULT_BASE;
        }

        $min = self::MIN_PORT;
        $max = self::MAX_PORT - self::MAX_OFFSET;
        if (1 !== preg_match('/^\d+$/', $raw)) {
            throw new \InvalidArgumentException(sprintf('环境变量 %s=%s 非法：必须是十进制正整数端口（合法范围 %d-%d）', self::ENV, var_export($raw, true), $min, $max));
        }

        // 超长数字串转 int 会被截到 PHP_INT_MAX，下面的范围检查同样拦得住
        $base = (int) $raw;
        if ($base < $min || $base > $max) {
            throw new \InvalidArgumentException(sprintf('环境变量 %s=%s 越界：基准端口须在 %d-%d 之间（base+%d 个偏移端口都要落在 %d-%d 内）', self::ENV, var_export($raw, true), $min, $max, self::MAX_OFFSET, self::MIN_PORT, self::MAX_PORT));
        }

        return $base;
    }

    /**
     * 基准端口 + 偏移.
     *
     * @throws \InvalidArgumentException 偏移超出 0..{@see self::MAX_OFFSET}，或基准端口非法
     */
    public static function port(int $offset): int
    {
        if ($offset < 0 || $offset > self::MAX_OFFSET) {
            throw new \InvalidArgumentException(sprintf('e2e 端口偏移 %d 越界：只分配了 0..%d', $offset, self::MAX_OFFSET));
        }

        return self::base() + $offset;
    }

    /**
     * 换端口提示（端口绑定失败时附在断言信息里）.
     */
    public static function changeHint(): string
    {
        return sprintf(
            '端口被占用时可用环境变量 %s=<其它基准端口> 换端口重跑（默认 %d，5 个端口依次为 base+0..+%d）',
            self::ENV,
            self::DEFAULT_BASE,
            self::MAX_OFFSET
        );
    }

    /**
     * server 未就绪时，若输出里是端口占用（Address already in use），
     * 追加换端口提示；否则返回空串.
     */
    public static function bindFailureHint(string $serverOutput): string
    {
        return str_contains($serverOutput, 'already in use')
            ? "\n检测到端口占用（Address already in use）。".self::changeHint()
            : '';
    }

    /**
     * 端口是否可绑定：可绑定返回 null，否则返回可读原因（含换端口提示）.
     */
    public static function unavailableReason(string $host, int $port): ?string
    {
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_server(sprintf('tcp://%s:%d', $host, $port), $errno, $errstr);
        if (false === $socket) {
            return sprintf(
                '端口 %s:%d 无法绑定（%s）。%s',
                $host,
                $port,
                '' !== $errstr ? $errstr : "errno $errno",
                self::changeHint()
            );
        }
        fclose($socket);

        return null;
    }
}
