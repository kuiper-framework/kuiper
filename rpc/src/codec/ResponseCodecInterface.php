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
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\transporter\message\TransportResponseInterface;

interface ResponseCodecInterface
{
    public function supports(string $protocol, string $serialization): bool;

    /**
     * Encode an RPC response into a transport response.
     */
    public function encodeResponse(RpcResponseInterface $response): TransportResponseInterface;

    /**
     * Decode a transport response into an RPC response.
     *
     * @param TransportResponseInterface $message
     * @param RpcRequestInterface|null   $request the original request (needed for constructing response)
     */
    public function decodeResponse(TransportResponseInterface $message, ?RpcRequestInterface $request = null): RpcResponseInterface;
}
