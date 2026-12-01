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

/**
 * 与 SwooleTcpTransporter 的报文收发逻辑完全一致（两者都基于 \Swoole\Coroutine\Socket），
 * 仅为向后兼容保留独立的类名.
 */
class SwooleCoroutineTcpTransporter extends SwooleTcpTransporter
{
}
