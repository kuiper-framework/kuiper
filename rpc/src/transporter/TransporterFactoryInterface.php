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
 * @deprecated 全仓库零引用零实现，保留仅为向后兼容，将于下个大版本删除；
 *             传输器由 RpcClientConfiguration 按 endpoint 直接构造
 */
interface TransporterFactoryInterface
{
    public function create(Endpoint $endpoint): TransporterInterface;
}
