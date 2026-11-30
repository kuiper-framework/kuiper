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

use kuiper\rpc\transporter\message\TcpTransportResponse;
use kuiper\rpc\transporter\message\TransportRequestInterface;
use kuiper\rpc\transporter\message\TransportResponseInterface;

class SwooleCoroutineTcpTransporter implements TransporterInterface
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
            $timeout = $this->endpoint->getReceiveTimeout() ?? -1;
            $this->socket = new \Swoole\Coroutine\Socket(
                $this->endpoint->getHost(),
                $this->endpoint->getPort(),
                $timeout
            );
        }

        $this->socket->send($request->getContent());
        $response = $this->socket->recv();

        return new TcpTransportResponse(is_string($response) ? $response : '');
    }

    /**
     * Send request using an already-established socket connection.
     */
    public function sendDirect(mixed $connection, TransportRequestInterface $request): TransportResponseInterface
    {
        if (!$connection instanceof \Swoole\Coroutine\Socket) {
            throw new \InvalidArgumentException('Expected Swoole\\Coroutine\\Socket');
        }
        $connection->send($request->getContent());
        $response = $connection->recv();

        return new TcpTransportResponse(is_string($response) ? $response : '');
    }
}
