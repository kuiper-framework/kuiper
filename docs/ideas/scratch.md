rpc 发送需要的参数：

proxy 对象上: method, args
proxy 注解上: ns, service, version, protocol, serialization, endpoint

## Endpoint 如何解析

Endpoint 由 ServiceDiscoveryMiddleware 解析，写入 RpcRequest：

1. ServiceDiscoveryMiddleware 从 ServiceLocator（ns, service, version, protocol）查询 Endpoint
2. 通过 ServiceResolver 从服务发现（Consul/K8s/Static）获取 Endpoint 列表
3. 负载均衡选择节点
4. 写入 `$request->withEndpoint($endpoint)`

后续中间件（AccessLogMiddleware 等）通过 `$request->getEndpoint()` 访问。

### 降级策略

服务发现失败时：
1. 使用 RpcClient.endpoint 静态配置兜底
2. 或抛出异常

## 现有实现

proxy 对象包含 RpcExecutorFactory

RpcExecutorFactory: transporter, codec
transporter 需要 protocol
codec 需要 protocol, serialization

RpcExecutorFactory 创建 RpcExecutor

RpcExecutor 中需要创建 DefaultRpcRequestHandler

DefaultRpcRequestHandler transporter, codec 就可以执行

RpcRequest 如何创建：
RpcRequestFactory 创建

RpcRequest RpcMethod

ProxyGenerator 在创建 Proxy 对象时，
从 Proxy 对象提取 RpcClient 注解，然后结合 application.rpc.default 补充得到完整的元信息。
创建 RpcExecutorFactory.
创建 RpcExecutorFactory 时，使用 TransporterFactory 创建 transporter, 使用 CodecRegistry 创建 Codec 对象。

执行 rpc 请求时：
RpcExecutorFactory 根据 proxy, method, args 创建 RpcExecutor.
RpcExecutor 调用 RpcRequestHandler 完成请求。
RpcRequest 对象创建使用 RpcRequestFactory,
参数为 proxy, method, args.

Codec 对象如何编码:
