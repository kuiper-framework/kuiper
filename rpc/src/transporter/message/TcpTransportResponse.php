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

namespace kuiper\rpc\transporter\message;

class TcpTransportResponse implements TransportResponseInterface
{
    /**
     * @param array<mixed> $metadata
     */
    public function __construct(
        private readonly string $content,
        private readonly array $metadata = [],
    ) {
    }

    public function getContent(): string
    {
        return $this->content;
    }

    /**
     * @return array<mixed>
     */
    public function getMetadata(): array
    {
        return $this->metadata;
    }
}
