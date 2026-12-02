<?php

declare(strict_types=1);

namespace kuiper\cache\fixture\cacheable;

/**
 * 两个 #[Cacheable] DTO 共同实现此接口：若纯元数据组件被误注册为
 * bean 定义，ComponentDefinitionSource 会在两个标注类对同一接口的
 * 别名上抛 Ambiguous components，容器启动即失败.
 */
interface CacheableItemInterface
{
    public function getId(): string;
}
