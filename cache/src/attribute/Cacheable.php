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

namespace kuiper\cache\attribute;

use kuiper\di\attribute\Component;
use kuiper\di\PureMetadataComponentInterface;

/**
 * 标记该类的实例允许存入缓存后端，Redis 层反序列化白名单自动收录
 * （等价于在 application.cache.redis.allowed_classes 中列出该类）.
 *
 * 扫描范围：仅覆盖 component_scan 注册的命名空间；扫描不到的类
 * （如 DateTimeImmutable 等内置类）仍需手动配置白名单。未标注类的
 * 缓存对象保持默认行为（allowed_classes=false 时按 miss 处理并记录
 * warning 日志）.
 *
 * 该属性是纯元数据：标注类不会注册为容器 bean，也没有任何配置项.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Cacheable extends Component implements PureMetadataComponentInterface
{
    public function __construct()
    {
        parent::__construct(null);
    }
}
