<?php

declare(strict_types=1);

namespace kuiper\swoole\pool\fixtures;

class TestClass
{
    public function getValue(): string
    {
        return 'test';
    }

    public function setValue(string $value): void
    {
        // Set value
    }

    public function getName(): ?string
    {
        return 'test';
    }

    public function process(string $str, int $num): array
    {
        return [$str, $num];
    }

    public function withNullable(?string $null): void
    {
        // Method with nullable parameter
    }

    public function withReference(string $input, &$result): void
    {
        $result = $input;
    }

    public function withVariadic(string ...$items): array
    {
        return $items;
    }

    public static function staticMethod(): void
    {
        // Static method
    }

    protected function protectedMethod(): void
    {
        // Protected method
    }

    private function privateMethod(): void
    {
        // Private method
    }
}
