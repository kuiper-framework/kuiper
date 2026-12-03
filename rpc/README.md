# Kuiper Rpc

声明式 JSON-RPC 2.0 客户端与服务端组件：客户端接口标 `#[RpcClient]` 由容器生成代理，服务端实现类标 `#[RpcService]` 或经配置注册；Codec / Transporter / Middleware 分层可替换，默认 HTTP 传输，支持 TCP JSON-RPC、连接池与 TARS RPC 协议。

## 安装

```bash
composer require kuiper/rpc
```

## 使用示例

定义 RPC 客户端接口：

```php
use kuiper\rpc\attribute\RpcClient;

#[RpcClient(ns: 'demo', service: 'demo.DemoService', version: '1.0')]
interface DemoService
{
    public function hello(string $name): string;
}
```

注册 `RpcClientConfiguration`、配置服务端地址（`application.rpc.default`），随后业务代码直接注入接口：

```php
final class OrderService
{
    public function __construct(private readonly DemoService $demoService)
    {
    }

    public function run(): string
    {
        return $this->demoService->hello('Kuiper');
    }
}
```

## 文档

[RPC 模块](https://kuiper-framework.github.io/modules/rpc/)
