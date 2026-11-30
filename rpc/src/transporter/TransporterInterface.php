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

interface TransporterInterface extends Closable
{
    public function send(TransportRequestInterface $request): TransportResponseInterface;

    /**
     * Send request using an already-established connection.
     *
     * @param mixed                     $connection the connection taken from pool
     * @param TransportRequestInterface $request
     *
     * @return TransportResponseInterface
     */
    public function sendDirect(mixed $connection, TransportRequestInterface $request): TransportResponseInterface;
}
