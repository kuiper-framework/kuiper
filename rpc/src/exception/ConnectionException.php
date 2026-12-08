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

use kuiper\rpc\transporter\TransporterInterface;

class ConnectionException extends \RuntimeException implements RpcExceptionInterface
{
    public function __construct(
        private readonly TransporterInterface $transporter,
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function getTransporter(): TransporterInterface
    {
        return $this->transporter;
    }
}
