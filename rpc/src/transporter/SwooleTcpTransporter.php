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
use kuiper\rpc\transporter\message\TcpTransportResponse;
use kuiper\rpc\transporter\message\TransportRequestInterface;
use kuiper\rpc\transporter\message\TransportResponseInterface;

class SwooleTcpTransporter implements TransporterInterface
{
    private ?\Swoole\Coroutine\Socket $socket = null;

    public function __construct(
        private readonly Endpoint $endpoint,
    ) {
    }

    public function close(): void
    {
        $this->socket?->close();
    }

    public function send(TransportRequestInterface $request): TransportResponseInterface
    {
        if (!extension_loaded('swoole')) {
            throw new \RuntimeException('Swoole extension is not loaded');
        }

        if (null === $this->socket) {
            $this->socket = $this->connect();
        }

        return $this->sendDirect($this->socket, $request);
    }

    /**
     * 建立 TCP 连接，兼容两种 Swoole Socket API.
     *
     * - Swoole >= 6.0：`__construct(int $domain, int $type, int $protocol)` 创建 socket，
     *   之后需要显式调用 `connect()`；
     * - Swoole <= 5.x：`__construct(string $host, int $port, float $timeout)` 自带连接。
     */
    private function connect(): \Swoole\Coroutine\Socket
    {
        $host = $this->endpoint->getHost();
        $port = $this->endpoint->getPort();
        $timeout = $this->endpoint->getReceiveTimeout() ?? -1;

        $constructor = new \ReflectionMethod(\Swoole\Coroutine\Socket::class, '__construct');
        if ('int' === (string) $constructor->getParameters()[0]->getType()) {
            // Swoole >= 6.0：按 domain/type/protocol 构造，再显式连接
            $socket = new \Swoole\Coroutine\Socket(AF_INET, SOCK_STREAM);
            if (!$socket->connect($host, $port, $timeout)) {
                throw new \RuntimeException(sprintf('Swoole socket connect %s:%d failed: %s', $host, $port, $socket->errMsg));
            }

            return $socket;
        }

        // Swoole <= 5.x：构造时即建立连接
        return new \Swoole\Coroutine\Socket($host, $port, $timeout);
    }

    /**
     * Send request using an already-established socket connection.
     */
    public function sendDirect(mixed $connection, TransportRequestInterface $request): TransportResponseInterface
    {
        if (!$connection instanceof \Swoole\Coroutine\Socket) {
            throw new \InvalidArgumentException('Expected Swoole\\Coroutine\\Socket');
        }
        // 与 SocketTcpTransporter 共用 TcpFrame 帧协议，同一份 TcpJsonRpcCodec
        // 报文在两种传输器间互通，且循环读满整帧，避免半包
        if (false === $connection->send(TcpFrame::encode($request->getContent()))) {
            throw new ConnectionException($this, 'Failed to send request: '.(null !== $connection->errMsg ? (string) $connection->errMsg : 'unknown error'));
        }

        $header = $this->recvBytes($connection, TcpFrame::HEADER_LENGTH);
        $length = TcpFrame::decodeLength($this, $header);
        $response = 0 === $length ? '' : $this->recvBytes($connection, $length);

        return new TcpTransportResponse($response);
    }

    /**
     * 循环读取直到读满 $length 字节.
     *
     * Swoole 协程 socket：对端正常关闭返回 ''（EOF），出错/超时返回 false，
     * 两者都拿不到完整数据，不能变成空内容或半包的"成功"响应.
     */
    private function recvBytes(\Swoole\Coroutine\Socket $connection, int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = $connection->recv($length - strlen($buffer));
            if (!is_string($chunk) || '' === $chunk) {
                throw new ConnectionException($this, '' === $chunk ? 'Connection closed by peer while reading response' : 'Failed to receive response: '.(null !== $connection->errMsg ? (string) $connection->errMsg : 'unknown error'));
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }
}
