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

namespace kuiper\rpc\codec;

use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\transporter\message\TransportRequestInterface;

interface RequestCodecInterface
{
    public function supports(string $protocol, string $serialization): bool;

    /**
     * Encode an RPC request into a transport request.
     */
    public function encodeRequest(RpcRequestInterface $request): TransportRequestInterface;

    /**
     * Decode a transport request into an RPC request.
     */
    public function decodeRequest(TransportRequestInterface $message): RpcRequestInterface;
}
