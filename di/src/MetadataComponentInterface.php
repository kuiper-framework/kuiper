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

namespace kuiper\di;

/**
 * 标记该组件属性只承载元数据，不对应可实例化的类.
 *
 * 例如 #[RpcClient] 标注在接口上，由 RpcClientConfiguration 生成代理，
 * ComponentDefinitionSource 不应把它当作普通组件实例化。
 */
interface MetadataComponentInterface
{
}
