<?php

declare(strict_types=1);

namespace kuiper\serializer\fixtures;

/**
 * 下游迁移实测形态：setter 签名是 int|bool，DB 存量值是布尔.
 */
class UnionTypedFixture
{
    public int|bool $flag = 0;

    public int|bool|null $nullable = null;

    /** @var array<int, int|bool> */
    public array $flags = [];

    public function setFlag(int|bool $flag): void
    {
        $this->flag = $flag;
    }

    public function setNullable(int|bool|null $nullable): void
    {
        $this->nullable = $nullable;
    }

    /**
     * @param array<int, int|bool> $flags
     */
    public function setFlags(array $flags): void
    {
        $this->flags = $flags;
    }
}
