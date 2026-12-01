<?php

declare(strict_types=1);

namespace kuiper\swoole\pool\fixtures;

/**
 * 含 self/static 返回类型的接口（接口直代场景）.
 *
 * 接口方法声明的 self 指接口自身，代理实现类覆盖时必须保持协变；
 * static 返回类型在接口里同样合法，实现类只能声明 static。
 */
interface SelfTypeInterfaceConnection
{
    public function ping(): string;

    public function interfaceSelfReturn(): self;

    public function interfaceStaticReturn(): static;

    public function interfaceUnionSelf(bool $flag): self|string;
}
