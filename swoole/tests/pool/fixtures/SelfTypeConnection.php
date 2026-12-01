<?php

declare(strict_types=1);

namespace kuiper\swoole\pool\fixtures;

/**
 * 含 self/parent 类型参数方法的连接类.
 *
 * 代理类继承本类：代理方法若照抄 "self $other"，self 会被解析成代理类，
 * 参数类型相对父类被收窄，PHP 编译期直接 fatal。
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
}
