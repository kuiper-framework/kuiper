<?php

declare(strict_types=1);

namespace kuiper\swoole\pool\fixtures;

/**
 * self/parent 类型方法所在的中间基类.
 *
 * 所有 self/parent/static 类型方法都声明在本类，由叶子类
 * SelfTypeConnection 继承。按【声明方】解析时：
 * - self → SelfTypeConnectionBase
 * - parent → SelfTypeConnectionRoot
 *
 * 若错误地按【被代理类】（叶子 SelfTypeConnection）解析，则会得到
 * SelfTypeConnection / SelfTypeConnectionBase——两者不同，测试据此
 * 判别实现是否正确；且参数类型相对基类被收窄，代理类编译期即 fatal。
 */
class SelfTypeConnectionBase extends SelfTypeConnectionRoot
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
     * 等价于 PHP 8.6 起反射看到的样子：self 已被解包成具体类名.
     *
     * 用来验证「反射已解析」与「反射仍是 self 字面量」两条分支生成的
     * 返回类型片段完全一致。
     */
    public function explicitReturn(): SelfTypeConnectionBase
    {
        return $this;
    }
}
