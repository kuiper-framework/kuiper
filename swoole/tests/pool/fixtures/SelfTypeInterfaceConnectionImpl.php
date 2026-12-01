<?php

declare(strict_types=1);

namespace kuiper\swoole\pool\fixtures;

/**
 * SelfTypeInterfaceConnection 的连接实现（子进程回归测试里充当连接实例）.
 *
 * 代理 implements 接口，连接实例实现接口：接口 static 返回类型的方法体
 * 里 "连接实例 instanceof 接口" 判定才为真，转换成代理自身才不触发
 * TypeError。
 */
class SelfTypeInterfaceConnectionImpl implements SelfTypeInterfaceConnection
{
    public function ping(): string
    {
        return 'pong';
    }

    public function interfaceSelfReturn(): self
    {
        return $this;
    }

    public function interfaceStaticReturn(): static
    {
        return $this;
    }

    public function interfaceUnionSelf(bool $flag): self|string
    {
        return $flag ? $this : 'text';
    }
}
