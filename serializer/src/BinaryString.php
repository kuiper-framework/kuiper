<?php

declare(strict_types=1);

namespace kuiper\serializer;

/**
 * JSON 传输中的二进制数据.
 *
 * 序列化为 base64 字符串，字符串转换为原始字节，用于替代 v0.8
 * `kuiper\serializer\BinaryString`。
 */
class BinaryString implements \JsonSerializable, \Stringable
{
    public function __construct(private readonly string $data)
    {
    }

    public function jsonSerialize(): string
    {
        return base64_encode($this->data);
    }

    public function __toString(): string
    {
        return $this->data;
    }

    public function getData(): string
    {
        return $this->data;
    }
}
