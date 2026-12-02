# HTTP 客户端配置

## 概述

HTTP 客户端配置由 `HttpClientConfiguration` 装配，配置集中在 `application.http_client` 配置节，并可由 `HTTP_CLIENT_*` 环境变量覆盖。整个模块以 `#[ConditionalOnClass(ClientInterface::class)]` 声明条件装配：项目没有安装 Guzzle 时不生效。

## 配置节结构

```php
<?php

declare(strict_types=1);

// src/config.php
return [
    'application' => [
        'http_client' => [
            // 全局默认选项：所有客户端的兜底值
            'default' => [
                'timeout' => 60.0,
                'logging' => false,
            ],

            // 组件级配置：键是 #[HttpClient] 接口的完整类名
            App\Client\GithubApi::class => [
                'timeout' => 10.0,
            ],

            // 命名客户端：键是自定义名字，注入 HttpClientFactoryInterface 创建，
            // 或直接注入该名字的服务
            'pay-client' => [
                'base_uri' => 'https://pay.example.com',
                'timeout' => 3.0,
            ],
        ],
    ],
];
```

配置类用 `mergeWhenAbsent()` 把默认选项写入 `application.http_client.default`——**业务配置里已有的键不会被覆盖**，只在缺失时补默认值。

`base_uri` 只对**相对路径**生效（Guzzle 语义）：`#[HttpClient(url: 'https://api.example.com/users')]` 这类绝对 URL 不会再叠加 `base_uri`。组件的 `HttpClient.url` 已含完整主机时不要再配 `base_uri`；`base_uri` 适合「组件 url 只有路径、按环境切换主机」的场景。

## 配置键（Guzzle 选项）

`default` / 组件级 / 命名客户端的选项最终都交给 `HttpClientFactory::create()` 处理，除原生 Guzzle 选项（`base_uri`、`headers`、`verify` 等）外，框架识别以下键：

| 键 | 类型 | 默认 | 说明 |
|----|------|------|------|
| `timeout` | float | `60.0`（`HttpClientFactory::DEFAULT_TIMEOUT`） | 请求总超时（秒），与 Guzzle 语义一致 |
| `connect_timeout` | float | 按 `timeout` 推导 | 建连超时（秒）；未配置时**不写入配置节**，由工厂推导为等于 `timeout`，建连超时永远不会超过总超时 |
| `logging` | bool | `false` | 开启请求日志（Guzzle `Middleware::log`） |
| `log_format` | string | `'clf'` | 日志格式：`clf` / `debug` / `short`（大小写不敏感映射到 Guzzle `MessageFormatter` 常量），或自定义模板字符串 |
| `log_level` | string | `'info'` | 日志级别：PSR-3 级别名（大小写不敏感），未知级别回落 `info` |
| `retry` | int \| callable | `0`（不重试） | 数字：连接失败或 5xx 响应时重试至多 N 次；callable：直接作为 Guzzle retry 中间件 |
| `middleware` | callable[] | — | 逐个 push 到 handler 栈；**仅在 `application.http_client.*` 配置里支持字符串服务 ID**（容器解析），组件级环境变量不支持 |
| `handler` | HandlerStack \| callable | 默认栈 | 非 `HandlerStack` 实例会被包一层 `HandlerStack::create()`，非法配置回落默认栈 |

超时值逐键独立归一化：配置了且是合法数值就用配置值，否则回落默认——「只配一个」不会把另一个已配置的值覆盖掉。

## 环境变量

### 全局默认（HTTP_CLIENT_*）

| 环境变量 | 对应配置键 | 解析规则 |
|----------|-----------|----------|
| `HTTP_CLIENT_TIMEOUT` | `default.timeout` | 浮点数；未设置或非数值回落默认 60.0 |
| `HTTP_CLIENT_CONNECT_TIMEOUT` | `default.connect_timeout` | 浮点数；未设置时**该键不写入配置**（交给工厂按 timeout 推导） |
| `HTTP_CLIENT_LOGGING` | `default.logging` | **严格布尔**：字符串 `'true'` 才为真（区分大小写），其余为 false |
| `HTTP_CLIENT_LOG_FORMAT` | `default.log_format` | 原样字符串；未设置时键值为 null（工厂回落 `'clf'`） |
| `HTTP_CLIENT_RETRY` | `default.retry` | 整数，默认 0 |

### 组件级（HTTP_CLIENT_{组件ID}__*）

每个 `#[HttpClient]` 接口可以用「双下划线」形式覆盖自己的选项：

```text
HTTP_CLIENT_{组件ID}__{选项名}
```

组件 ID 的生成规则：接口完整类名中的 `.` 和 `\` 替换为 `_`，转大写。例如：

| 接口类名 | 环境变量前缀 |
|----------|--------------|
| `App\Client\GithubApi` | `HTTP_CLIENT_APP_CLIENT_GITHUBAPI__` |
| `App\Api\V1\PayClient` | `HTTP_CLIENT_APP_API_V1_PAYCLIENT__` |

```bash
export HTTP_CLIENT_APP_CLIENT_GITHUBAPI__TIMEOUT=10
export HTTP_CLIENT_APP_CLIENT_GITHUBAPI__LOGGING=true
export HTTP_CLIENT_APP_CLIENT_GITHUBAPI__BASE_URI=https://api.example.com
```

解析规则（`HttpClientConfiguration::envOptions()`）：

1. 只扫描 `getenv()` 与 `$_ENV` 两个来源（同名时 `$_ENV` 优先）——**`$_SERVER` 被有意排除**：php-fpm / CGI 会把请求头以 `HTTP_*` 形式注入 `$_SERVER`，与 `HTTP_CLIENT_` 前缀重叠，客户端可以伪造 `proxy`、`verify` 等 Guzzle 选项
2. 选项名转小写后作为键
3. **布尔归一化只作用于 `logging`**：值为 `'true'`（大小写不敏感）才为真——避免 `'false'` 被 `!empty()` 判成真而反向开启日志；其余选项都是原样字符串（数值选项如 `timeout` 交给工厂归一化）
4. **只能表达标量选项**：环境变量的值永远是字符串，`headers` 这类数组选项经环境变量设置后 Guzzle 会拿到非数组值直接抛 `TypeError`——数组类选项写在配置节（`application.http_client.{组件类名}`）里，不要用环境变量

### 优先级

组件级客户端的选项按以下顺序合并（后者覆盖前者）：

1. 全局默认 `application.http_client.default`
2. 组件环境变量 `HTTP_CLIENT_{ID}__*`
3. 组件配置 `application.http_client.{组件类名}`

**没有任何组件级配置**（环境变量与配置节都为空）时，代理直接复用全局 `ClientInterface` bean，不创建独立客户端。

## 命名客户端

`application.http_client` 下非 `default`、非 `#[HttpClient]` 组件类名的键会被注册为**命名客户端服务**，选项与全局默认按数组联合合并（命名客户端自己的键优先，缺的由 `default` 补齐）；与组件类名同名的条目属于组件级配置，不会注册成命名客户端：

```php
<?php

declare(strict_types=1);

use GuzzleHttp\ClientInterface;

class SmsService
{
    public function __construct(
        private readonly ClientInterface $payClient  // 注入 'pay-client'
    ) {
    }
}
```

命名客户端的 `middleware` 选项同样支持字符串服务 ID（容器解析为中间件实例）。

## 全局 ClientInterface bean

配置类注册 `#[Bean] httpClient`（服务 ID 为 `GuzzleHttp\ClientInterface`）：

- 选项来自 `application.http_client.default`
- `middleware` 数组里的字符串条目会被解析为容器服务（必须是 callable 中间件）

`HttpClientFactory` 自身以 `HttpClientFactoryInterface` 注册，需要程序化创建客户端（如多租户动态选项）时注入工厂：

```php
<?php

declare(strict_types=1);

use kuiper\http\client\HttpClientFactoryInterface;

class TenantHttpClientFactory
{
    public function __construct(
        private readonly HttpClientFactoryInterface $httpClientFactory
    ) {
    }

    public function forTenant(string $baseUri): ClientInterface
    {
        return $this->httpClientFactory->create([
            'base_uri' => $baseUri,
            'timeout' => 5.0,
        ]);
    }
}
```

## 相关页面

- [概述](index) - 模块用法
- [请求映射](request-mapping) - 属性与参数映射
- [错误处理](error-handling) - 异常与重试语义
