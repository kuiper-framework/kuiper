<?php

declare(strict_types=1);

namespace kuiper\rpc\client\tests\fixtures;

use kuiper\rpc\attribute\RpcClient;

/**
 * v0.8 风格的客户端 attribute.
 *
 * v0.8 的客户端接口标注 kuiper\jsonrpc\attribute\JsonRpcClient（它继承 RpcClient）；
 * v0.9 删掉了那个类，项目里可以像这样自定义一个继承 RpcClient 的 attribute，
 * v0.9 的客户端扫描（IS_INSTANCEOF）照样能捡到，接口代码不必重新生成。
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class V08JsonRpcClient extends RpcClient
{
}
