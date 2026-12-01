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
use kuiper\rpc\transporter\message\TcpTransportRequest;
use kuiper\rpc\transporter\message\TcpTransportResponse;
use kuiper\rpc\transporter\message\TransportRequestInterface;
use kuiper\rpc\transporter\message\TransportResponseInterface;

/**
 * TCP transporter using native socket functions with 4-byte big-endian length prefix protocol.
 *
 * When used with PooledTransporter, connection pooling is handled entirely by the wrapper.
 * This transporter focuses on wire protocol and delegates connection lifecycle to the pool.
 */
class SocketTcpTransporter implements TransporterInterface
{
    /**
     * 响应帧允许的最大长度（16MB），防止对端声明的超大长度打爆内存.
     */
    public const MAX_RESPONSE_LENGTH = 16 * 1024 * 1024;

    public function __construct(
        private readonly Endpoint $endpoint,
    ) {
    }

    public function close(): void
    {
        // No persistent socket to close — connection lifecycle managed by pool or caller
    }

    public function send(TransportRequestInterface $request): TransportResponseInterface
    {
        if (!$request instanceof TcpTransportRequest) {
            throw new \InvalidArgumentException('SocketTcpTransporter requires TcpTransportRequest');
        }

        $socket = $this->connect();

        try {
            return $this->sendDirect($socket, $request);
        } finally {
            socket_close($socket);
        }
    }

    /**
     * Send request using an already-established socket connection.
     */
    public function sendDirect(mixed $socket, TransportRequestInterface $request): TransportResponseInterface
    {
        if (!$socket instanceof \Socket) {
            throw new \InvalidArgumentException('Expected Socket connection');
        }
        $content = $request->getContent();
        $packed = pack('N', strlen($content)).$content;

        if (!socket_write($socket, $packed, strlen($packed))) {
            throw new ConnectionException($this, 'Failed to write to socket');
        }

        $responseBody = $this->recvResponse($socket);

        return new TcpTransportResponse($responseBody);
    }

    private function connect(): \Socket
    {
        $socket = @socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        if (false === $socket) {
            throw new ConnectionException($this, 'Failed to create socket');
        }

        try {
            $timeout = $this->endpoint->getConnectTimeout() ?? 5.0;
            socket_set_option($socket, SOL_SOCKET, SO_SNDTIMEO, ['sec' => (int) $timeout, 'usec' => (int) (($timeout - (int) $timeout) * 1000000)]);
            socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, ['sec' => (int) $timeout, 'usec' => (int) (($timeout - (int) $timeout) * 1000000)]);

            if (!@socket_connect($socket, $this->endpoint->getHost(), $this->endpoint->getPort())) {
                $error = socket_last_error($socket);
                throw new ConnectionException($this, "Failed to connect to {$this->endpoint->getHost()}:{$this->endpoint->getPort()}, error code: {$error}");
            }

            return $socket;
        } catch (\Throwable $e) {
            socket_close($socket);
            throw $e;
        }
    }

    /**
     * Receive response from socket: read 4-byte big-endian length, then body.
     */
    private function recvResponse(\Socket $socket): string
    {
        $header = @socket_read($socket, 4, PHP_BINARY_READ);
        if (false === $header || strlen($header) < 4) {
            throw new ConnectionException($this, 'Failed to read response length header');
        }

        $lengthData = unpack('Nlen', $header);
        if (!is_array($lengthData) || !isset($lengthData['len'])) {
            throw new ConnectionException($this, 'Failed to parse response length header');
        }
        $length = is_numeric($lengthData['len']) ? (int) $lengthData['len'] : 0;
        // 帧长度来自对端的 4 字节前缀（最大 2GB），恶意/故障对端可借此打爆内存，
        // 超过上限视为协议错误直接断开
        if ($length < 0 || $length > self::MAX_RESPONSE_LENGTH) {
            throw new ConnectionException($this, sprintf('Response frame length %d exceeds limit %d', $length, self::MAX_RESPONSE_LENGTH));
        }

        $response = '';
        $remaining = $length;
        while ($remaining > 0) {
            $chunk = @socket_read($socket, min($remaining, 65536), PHP_BINARY_READ);
            if (false === $chunk || '' === $chunk) {
                throw new ConnectionException($this, 'Connection closed while reading response body');
            }
            $response .= $chunk;
            $remaining -= strlen($chunk);
        }

        return $response;
    }
}
