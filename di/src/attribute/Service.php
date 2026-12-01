<?php

declare(strict_types=1);

namespace kuiper\di\attribute;

#[\Attribute(\Attribute::TARGET_CLASS)]
class Service extends Component
{
    public function __construct(
        ?string $value = null,
        private readonly ?string $description = null,
    ) {
        parent::__construct($value);
    }

    /**
     * @deprecated 全仓库无调用方；$description 仅作为注解元数据保留。
     *             待确认无外部使用者后在主版本移除
     */
    public function getDescription(): ?string
    {
        return $this->description;
    }
}
