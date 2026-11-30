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
 * Connection session wrapper that auto-releases connection back to pool after send.
 */
class PooledSession implements TransportResponseInterface
{
    private ?TransportResponseInterface $response = null;

    public function __construct(
        private readonly PoolInterface $pool,
        private readonly mixed $connection,
        private readonly TransporterInterface $transporter,
        private readonly TransportRequestInterface $request,
    ) {
    }

    public function send(): TransportResponseInterface
    {
        try {
            $this->response = $this->transporter->sendDirect($this->connection, $this->request);
            $this->pool->release($this->connection);

            return $this->response;
        } catch (\Throwable $e) {
            $this->pool->discard($this->connection);
            throw $e;
        }
    }

    public function getResponse(): ?TransportResponseInterface
    {
        return $this->response;
    }

    public function getContent(): string
    {
        return $this->response?->getContent() ?? '';
    }

    /**
     * @return array<mixed>
     */
    public function getMetadata(): array
    {
        return $this->response?->getMetadata() ?? [];
    }
}
