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

namespace kuiper\rpc\transporter;

use kuiper\rpc\exception\ConnectionException;

/**
 * TCP 传输层的 4 字节大端长度前缀帧协议.
 *
 * SocketTcpTransporter 与 SwooleTcpTransporter 共用同一帧格式，
 * 保证同一份 TcpJsonRpcCodec 报文在两种传输器间互通。
 */
final class TcpFrame
{
    public const HEADER_LENGTH = 4;

    /**
     * 响应帧允许的最大长度（16MB），防止对端声明的超大长度打爆内存.
     */
    public const MAX_RESPONSE_LENGTH = 16 * 1024 * 1024;

    /**
     * 编码为帧：4 字节大端长度前缀 + content.
     */
    public static function encode(string $content): string
    {
        return pack('N', strlen($content)).$content;
    }

    /**
     * 解析帧头，返回 body 长度；非法或超限时抛 ConnectionException.
     */
    public static function decodeLength(TransporterInterface $transporter, string $header): int
    {
        if (strlen($header) < self::HEADER_LENGTH) {
            throw new ConnectionException($transporter, 'Failed to read response length header');
        }

        $lengthData = unpack('Nlen', $header);
        if (!is_array($lengthData) || !isset($lengthData['len']) || !is_numeric($lengthData['len'])) {
            throw new ConnectionException($transporter, 'Failed to parse response length header');
        }
        $length = (int) $lengthData['len'];

        // 帧长度来自对端的 4 字节前缀（最大 2GB），恶意/故障对端可借此打爆内存，
        // 超过上限视为协议错误直接断开
        if ($length < 0 || $length > self::MAX_RESPONSE_LENGTH) {
            throw new ConnectionException($transporter, sprintf('Response frame length %d exceeds limit %d', $length, self::MAX_RESPONSE_LENGTH));
        }

        return $length;
    }
}
