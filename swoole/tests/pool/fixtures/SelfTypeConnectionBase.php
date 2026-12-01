<?php

declare(strict_types=1);

namespace kuiper\swoole\pool\fixtures;

/**
 * self/parent 类型参数代理测试的基类.
 *
 * 独立成文件是因为子进程回归测试需要通过 autoload 加载 fixture。
 */
class SelfTypeConnectionBase
{
    public function ping(): string
    {
        return 'pong';
    }
}
