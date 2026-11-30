<?php

declare(strict_types=1);

namespace kuiper\integration\reflection\fixtures;

/**
 * 用户实体类
 */
class User
{
    /**
     * 用户 ID
     *
     * @var int
     */
    private int $id;

    /**
     * 用户名
     *
     * @var string
     */
    public string $name;

    /**
     * 用户元数据
     *
     * @var array<string, mixed>
     */
    private array $metadata;

    /**
     * 用户状态
     *
     * @var 'active'|'inactive'|'suspended'
     */
    private string $status;

    /**
     * 关联的用户组
     *
     * @var array<int, Group>
     */
    private array $groups;

    public function __construct(string $name = '')
    {
        $this->name = $name;
    }
}
