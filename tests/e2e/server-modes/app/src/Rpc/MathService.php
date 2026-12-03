<?php

declare(strict_types=1);

namespace KuiperE2e\Rpc;

use kuiper\rpc\attribute\RpcService;

/**
 * 端到端矩阵的 JSON-RPC 服务 fixture.
 *
 * 回归核心：POST /rpc 必须在三种服务器形态下都能命中 JSON-RPC 分支
 * （worker 重建绕过 MappedRequestHandler 时 swoole 形态会全 404，
 * 见 runtime/src/Runtime.php 的入口分发器优先逻辑）。
 */
#[RpcService(service: 'e2e.MathService')]
class MathService
{
    public function add(int $a, int $b): int
    {
        return $a + $b;
    }
}
