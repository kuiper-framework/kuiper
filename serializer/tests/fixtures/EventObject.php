<?php

declare(strict_types=1);

namespace kuiper\serializer\fixtures;

/**
 * 包含 DateTimeInterface 和 Enum 的测试对象
 */
class EventObject
{
    public function __construct(
        public readonly string $name,
        public readonly \DateTimeInterface $createdAt,
        public readonly StringBackedStatus $status,
        public readonly IntBackedPriority $priority
    ) {
    }
}
