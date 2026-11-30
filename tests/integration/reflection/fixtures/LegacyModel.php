<?php

declare(strict_types=1);

namespace kuiper\integration\reflection\fixtures;

/**
 * 遗留模型类 - 用于测试 PHPDoc 类型解析
 */
class LegacyModel
{
    /**
     * @var string
     */
    private $name;

    /**
     * @var array<int, int>
     */
    private $ids;

    /**
     * @var \DateTime|null
     */
    private $createdAt;

    /**
     * @param array<string, mixed> $data
     * @return array<int, User>
     */
    public function process($data)
    {
        return [];
    }
}
