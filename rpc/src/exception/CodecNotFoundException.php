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

namespace kuiper\rpc\exception;

class CodecNotFoundException extends \RuntimeException implements RpcExceptionInterface
{
    public function __construct(
        private readonly string $protocol,
        private readonly string $serialization,
    ) {
        parent::__construct(sprintf(
            "No codec found for protocol '%s' and serialization '%s'",
            $protocol,
            $serialization
        ));
    }

    public function getProtocol(): string
    {
        return $this->protocol;
    }

    public function getSerialization(): string
    {
        return $this->serialization;
    }
}
