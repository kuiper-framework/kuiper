<?php

declare(strict_types=1);

namespace kuiper\rpc\client\tests\fixtures;

/**
 * v0.8 风格的客户端接口（tars-generator 0.7 生成的样子）.
 *
 * v0.8 的生成结果标注 kuiper\jsonrpc\attribute\JsonRpcClient，这里用等价的
 * V08JsonRpcClient（继承 RpcClient）代替，验证 v0.9 能原样识别。
 */
#[V08JsonRpcClient(service: 'IpObj', ns: 'winwin-ip')]
class V08IpServant
{
}
