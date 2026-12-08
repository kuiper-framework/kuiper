<?php

/*
 * 代理生成器基准的代表性接口：覆盖多种参数/返回类型、引用参数、
 * variadic、attribute 与 docblock 返回类型。
 */

declare(strict_types=1);

namespace kuiper\benchmarks\fixtures\rpc;

#[\Attribute(\Attribute::TARGET_CLASS)]
final class BenchService
{
    public function __construct(
        public readonly string $service = 'bench',
        public readonly string $version = '1.0',
    ) {
    }
}

#[BenchService(service: 'order', version: '2.1')]
interface BenchServiceInterface
{
    public function fetchOne(int $id): array;

    public function findBy(string $name, array $tags = []): array;

    public function save(int $id, string $body): bool;

    public function delete(int $id): void;

    public function rename(int $id, string &$name): void;

    public function searchAll(string ...$keywords): array;

    /**
     * @return string[]|null
     */
    public function listNames(?string $prefix = null): ?array;
}
