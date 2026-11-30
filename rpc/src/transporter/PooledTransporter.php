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

use kuiper\rpc\transporter\message\TransportRequestInterface;
use kuiper\rpc\transporter\message\TransportResponseInterface;
use kuiper\swoole\pool\PoolInterface;

/**
 * Transporter that uses a connection pool to reuse connections.
 */
class PooledTransporter implements TransporterInterface
{
    /**
     * @param callable|null $healthCheck called before releasing connection; return false to discard, true to keep
     */
    public function __construct(
        private readonly PoolInterface $pool,
        private readonly TransporterInterface $delegate,
        private mixed $healthCheck = null,
    ) {
    }

    public function close(): void
    {
        $this->pool->close();
    }

    public function sendDirect(mixed $connection, TransportRequestInterface $request): TransportResponseInterface
    {
        return $this->delegate->sendDirect($connection, $request);
    }

    public function send(TransportRequestInterface $request): TransportResponseInterface
    {
        $connection = $this->pool->take();
        try {
            $response = $this->delegate->sendDirect($connection, $request);
            $this->releaseConnection($connection);

            return $response;
        } catch (\Throwable $e) {
            $this->pool->discard($connection);
            throw $e;
        }
    }

    private function releaseConnection(mixed $connection): void
    {
        if (null !== $this->healthCheck && !($this->healthCheck)($connection)) {
            $this->pool->discard($connection);
        } else {
            $this->pool->release($connection);
        }
    }
}
