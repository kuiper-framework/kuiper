<?php

declare(strict_types=1);

namespace kuiper\swoole\pool\fixtures;

/**
 * 含 self/parent/static 类型方法（参数与返回两侧）的连接类.
 *
 * 代理类继承本类：
 * - 参数照抄 "self $other" 会让 self 指向代理类，参数类型相对父类被收窄，
 *   PHP 编译期直接 fatal；
 * - 返回类型照抄 "self"/"static" 会让代理方法声明返回代理类，而方法体
 *   返回的是被代理的连接实例，运行期 TypeError。
 */
class SelfTypeConnection extends SelfTypeConnectionBase
{
    public function withSelf(self $other): static
    {
        return $this;
    }

    public function withParent(parent $other): static
    {
        return $this;
    }

    public function selfReturn(): self
    {
        return $this;
    }

    public function parentReturn(): parent
    {
        return $this;
    }

    public function maybeSelf(bool $flag): self|string
    {
        return $flag ? $this : 'text';
    }

    public function maybeStatic(bool $flag): static|string
    {
        return $flag ? $this : 'text';
    }

    /**
     * 等价于 PHP 8.5.9 起反射看到的样子：self 已被解包成具体类名.
     *
     * 用来验证「反射已解析」与「反射仍是 self 字面量」两条分支生成的
     * 返回类型片段完全一致。
     */
    public function explicitReturn(): SelfTypeConnection
    {
        return $this;
    }
}
