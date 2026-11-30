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

namespace kuiper\rpc\client;

use kuiper\rpc\message\RpcRequestInterface;

interface RpcRequestFactoryInterface
{
    /**
     * @param array<mixed> $args
     */
    public function createRequest(object $proxy, string $method, array $args): RpcRequestInterface;
}
