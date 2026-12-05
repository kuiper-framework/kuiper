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

namespace kuiper\task\attribute;

use kuiper\di\PureMetadataComponentInterface;

/**
 * 标注任务类对应的处理器（处理器 bean 的类名）.
 *
 * 纯元数据组件：标注类不进容器（任务是 new 出来的 DTO，不是 bean），
 * 装配时由 TaskConfiguration 扫描批量注册到 Queue 的分发表；
 * Queue 在投递/分发时也会做惰性反射兜底（见 \kuiper\task\swoole\Queue::getProcessor）.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class TaskProcessor implements PureMetadataComponentInterface
{
    /**
     * @param string $name 处理器的容器 id（处理器类名或显式 bean 名）
     */
    public function __construct(private readonly string $name)
    {
    }

    public function getName(): string
    {
        return $this->name;
    }
}
