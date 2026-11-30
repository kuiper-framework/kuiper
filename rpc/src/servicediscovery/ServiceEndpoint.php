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

namespace kuiper\rpc\servicediscovery;

use kuiper\rpc\transporter\Endpoint;

class ServiceEndpoint
{
    /**
     * @param list<Endpoint> $endpoints
     */
    public function __construct(
        private readonly array $endpoints = [],
    ) {
    }

    /**
     * @return list<Endpoint>
     */
    public function getEndpoints(): array
    {
        return $this->endpoints;
    }

    public function getEndpoint(string $address): ?Endpoint
    {
        foreach ($this->endpoints as $endpoint) {
            if ($endpoint->getAddress() === $address) {
                return $endpoint;
            }
        }

        return null;
    }

    public function isEmpty(): bool
    {
        return empty($this->endpoints);
    }

    public function remove(Endpoint $endpoint): self
    {
        return new self(array_values(array_filter(
            $this->endpoints,
            fn (Endpoint $e) => !$e->equals($endpoint)
        )));
    }
}
