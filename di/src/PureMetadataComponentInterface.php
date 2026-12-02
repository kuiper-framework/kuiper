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
 * 标记该组件属性是纯元数据：即使标注在可实例化的具体类上，
 * 该类也不应注册为 bean 定义.
 *
 * 与 {@see MetadataComponentInterface} 的区别：后者标注在可实例化
 * 具体类上时（如实现类上的 #[RpcService]）仍会创建 bean 定义——那些
 * 类本来就要进容器。纯元数据属性的标注类（如 #[Cacheable] DTO）
 * 只是标记用途，进容器会产生错误副作用（变成可注入 bean、多个
 * 标注类实现同一接口时触发歧义别名报错）.
 */
interface PureMetadataComponentInterface extends MetadataComponentInterface
{
}
