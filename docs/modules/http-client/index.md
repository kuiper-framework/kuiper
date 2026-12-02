# HTTP 客户端模块

`kuiper/http-client`（命名空间 `kuiper\http\client`）让业务以**声明式接口**的方式调用第三方 HTTP API：定义一个接口，类标 `#[HttpClient]`、方法标 `#[GetMapping]` 等映射属性，容器里注入该接口即可调用——框架在运行期生成接口代理，把方法调用转换成 HTTP 请求，并把 JSON 响应反序列化为方法返回类型。

底层基于 [Guzzle](https://docs.guzzlephp.org/) 7，集成连接池与请求日志、重试中间件。

## 特性

- **接口代理**: `#[HttpClient]` 接口由代理生成器实现，业务只写接口定义，无模板代码
- **属性驱动映射**: `#[RequestMapping]` / `#[GetMapping]` / `#[PostMapping]` 等声明路径与方法，`#[QueryParam]` / `#[HttpHeader]` 声明参数位置
- **依赖注入集成**: 代理以容器服务注册，构造函数注入即可使用
- **连接池**: HTTP 客户端经 [Swoole 连接池](/modules/swoole/connection-pool) 代理，协程环境下复用连接
- **内置日志与重试**: `logging` / `retry` 选项一键开启 Guzzle 中间件
- **灵活的响应解析**: JSON 响应按方法返回类型反序列化；也可接自定义 `RpcResponseFactoryInterface` 解析器
- **统一异常**: 请求失败抛 `HttpClientException`，原始 Guzzle 异常保留在异常链上

## 快速开始

### 1. 定义客户端接口

```php
<?php

declare(strict_types=1);

namespace App\Client;

use kuiper\http\client\attribute\HttpClient;
use kuiper\http\client\attribute\GetMapping;
use kuiper\http\client\attribute\QueryParam;

#[HttpClient(url: 'https://api.github.com')]
interface GithubApi
{
    #[GetMapping('/search/users')]
    // QueryParam 的 name 必须显式指定（缺省不回退到参数名）
    public function searchUsers(#[QueryParam(name: 'q')] string $q, #[QueryParam(name: 'per_page')] int $perPage = 20): array;

    #[GetMapping('/users/{username}')]
    public function getUser(string $username): User;
}
```

### 2. 注入使用

接口注册为容器服务（组件扫描发现 `#[HttpClient]` 后生成代理定义），业务类直接构造注入：

```php
<?php

declare(strict_types=1);

namespace App\Service;

use App\Client\GithubApi;
use App\Client\User;

class UserSyncService
{
    public function __construct(
        private readonly GithubApi $githubApi
    ) {
    }

    public function sync(string $username): User
    {
        // 代理方法调用 → GET https://api.github.com/users/{username}
        // JSON 响应按返回类型 User 反序列化
        return $this->githubApi->getUser($username);
    }
}
```

### 3. 全局客户端

不开代理也能用：配置类会注册一个全局 `GuzzleHttp\ClientInterface` bean（选项来自 `application.http_client.default`），任何服务注入 `ClientInterface` 即可：

```php
<?php

declare(strict_types=1);

use GuzzleHttp\ClientInterface;

class WebhookNotifier
{
    public function __construct(
        private readonly ClientInterface $httpClient
    ) {
    }

    public function notify(string $url, array $payload): void
    {
        $this->httpClient->request('POST', $url, ['json' => $payload]);
    }
}
```

## 请求 URL 的组成

代理方法的最终 URL 按三段拼接：

```text
{HttpClient.url}{HttpClient.path}{RequestMapping.path}
            │                │                │
   类级基址（如域名）   类级路径前缀      方法级路径
```

方法级路径支持 `{参数名}` 占位符（可选类型标注写法 `{id:int}` 兼容，不做类型转换），占位符参数值经 `urlencode` 后填入，且该参数不再作为查询参数或请求体发送。详见[请求映射](request-mapping)。

## 配置体系

HTTP 客户端有三个层级的配置（优先级从低到高）：

1. **全局默认** `application.http_client.default`（可由 `HTTP_CLIENT_*` 环境变量覆盖）
2. **组件级** `application.http_client.{组件类名}`，或组件级环境变量 `HTTP_CLIENT_{组件ID}__*`
3. **调用级** `request\Request` 参数（已废弃）携带的原始 Guzzle 选项

组件没有任何专属配置时，代理直接复用全局 `ClientInterface` bean，不额外创建客户端。完整的键与环境变量清单见[配置指南](configuration)。

## 异常处理

代理方法抛 `HttpClientException`：

- 连接失败、4xx/5xx 响应、其他传输错误都包装成它
- 原始 Guzzle 异常经 `getPrevious()` 取得
- `getResponse()` / `getStatusCode()` 可直接拿原始响应与状态码

详见[错误处理](error-handling)。

## 架构概览

```mermaid
sequenceDiagram
    participant App as 业务代码
    participant P as 代理类<br/>(ProxyGenerator 生成)
    participant E as HttpRpcExecutorFactory
    participant C as Guzzle Client<br/>(连接池代理)
    participant S as 远端 API

    App->>P: $api->getUser('alice')
    P->>E: createExecutor(方法, 参数)
    E->>E: 读取 #[HttpClient]/#[GetMapping]/<br/>#[HttpHeader]/#[QueryParam]
    E->>E: 拼接 URL、替换占位符、<br/>组装 query/body 选项
    E->>C: send(PSR-7 Request, options)
    C->>S: HTTP 请求
    S-->>C: HTTP 响应
    C-->>E: PSR-7 Response
    E->>E: JSON 解析 + Normalizer 反序列化
    E-->>P: User 对象
    P-->>App: User 对象
```

**流程说明**：

1. **代理生成**: 容器装配时为 `#[HttpClient]` 接口生成代理类，方法调用转交给 `HttpRpcExecutorFactory`
2. **请求构建**: 按属性拼 URL、替换占位符、把方法参数分配到 query / form / json / multipart
3. **发送**: 经连接池代理的 Guzzle 客户端发送，日志/重试中间件在 handler 栈上生效
4. **响应解析**: 按方法返回类型（优先 PHPDoc）反序列化 JSON

## 文档导航

- [配置指南](configuration) - 配置键与环境变量
- [请求映射](request-mapping) - 路径占位符、参数与 header 映射
- [错误处理](error-handling) - 异常类型与重试
- [测试](testing) - mock 与集成测试

## 相关资源

- [Guzzle 文档](https://docs.guzzlephp.org/)
- [Swoole 连接池](/modules/swoole/connection-pool)
- [序列化模块](/modules/serializer/) - 响应反序列化的实现
