# 请求映射

## 概述

代理接口的方法调用如何变成 HTTP 请求，由一组属性声明：类上的 `#[HttpClient]` 提供基址，方法上的 `#[RequestMapping]`（或快捷属性）声明路径与 HTTP 方法，参数上的 `#[QueryParam]` / `#[HttpHeader]` 声明参数位置。本文逐一说明映射规则（实现见 `HttpRpcExecutorFactory`）。

## 属性总览

| 属性 | 目标 | 说明 |
|------|------|------|
| `#[HttpClient]` | 类 | 客户端声明（继承自 `#[Component]`，接口即组件） |
| `#[RequestMapping(path, method)]` | 方法 | 通用映射；`method` **必填**，缺失在属性构造时即抛 `InvalidArgumentException` |
| `#[GetMapping(path)]` | 方法 | `GET` 快捷方式 |
| `#[PostMapping(path)]` | 方法 | `POST` 快捷方式 |
| `#[PutMapping(path)]` | 方法 | `PUT` 快捷方式 |
| `#[PatchMapping(path)]` | 方法 | `PATCH` 快捷方式 |
| `#[DeleteMapping(path)]` | 方法 | `DELETE` 快捷方式 |
| `#[OptionsMapping(path)]` | 方法 | `OPTIONS` 快捷方式 |
| `#[QueryParam(name)]` | 参数 | 参数作为查询字符串；**`name` 必须显式指定**——缺省时不回退到参数名，会生成空参数名（请求变成 `...?=2`） |
| `#[HttpHeader(name, value)]` | 类 / 方法 / 参数（可重复） | 添加请求头；类级与方法级的 `value` 支持占位符 |

方法上没有映射属性时，第一次调用抛 `InvalidArgumentException`（指名类与方法），而不是等到 HTTP 层报错。

## URL 拼接与路径占位符

### 三段拼接

```text
{HttpClient.url}{HttpClient.path}{RequestMapping.path}
```

```php
<?php

declare(strict_types=1);

#[HttpClient(url: 'https://api.github.com', path: '/api/v3')]
interface GithubApi
{
    #[GetMapping('/users/{username}')]
    public function getUser(string $username): User;
    // GET https://api.github.com/api/v3/users/alice
}
```

### 占位符语法

方法路径中的 `{参数名}` 会被同名方法参数的值替换（`urlencode` 后填入）。占位符可带类型标注写法（如 `{id:int}`），类型部分会被吞掉——**没有类型转换实现**，仅保留兼容写法：

```php
<?php

declare(strict_types=1);

interface OrderApi
{
    // $orderId 同时消费路径占位符；它不再出现在 query 或 body 里
    #[GetMapping('/orders/{orderId}/items')]
    public function listItems(int $orderId, #[QueryParam('page')] int $page = 1): array;
    // GET /orders/1001/items?page=1
}
```

规则细节：

1. 占位符引用不存在的参数名时抛 `InvalidArgumentException`（含类名、方法名、参数名）
2. 同一个参数可以被路径占位符和 header 占位符**同时消费**——参数只有被所有占位符消费完毕后，才从 query/body 候选中移除
3. 占位符值统一 `urlencode`

## 参数映射

方法参数按以下规则分配（按序判定，命中即止）：

| 判定顺序 | 条件 | 去向 |
|----------|------|------|
| 1 | 参数类型是 `kuiper\http\client\request\Request` | 独占本次请求的全部 Guzzle 选项，**其余参数与已收集的 query 一律忽略**（该类已废弃，见下文） |
| 2 | 值是 PHP resource 或 `request\File` 实例 | 进入 multipart 字段 |
| 3 | 参数标了 `#[QueryParam]` | 查询字符串；对象值先经 `NormalizerInterface` 转数组 |
| 4 | 值是对象 | 经 Normalizer 转数组后**逐键合并**进请求体字段 |
| 5 | 标量值 | 以参数名为键进入请求体字段 |

⚠️ **`#[HttpHeader]` 不改变参数的归属**：参数级 `#[HttpHeader('x-request-id')]` 只把值收进请求头，参数本身仍按上表继续判定——标量参数会以参数名为键进入请求体（如 `{"title":"...","amount":3,"requestId":"req-9f2"}`）。不想让参数进 query/body 时，用路径占位符消费它（被全部占位符消费的参数才会从候选中移除）。

### 请求体的形态

最终 Guzzle 选项按 HTTP 方法与 content-type 决定：

| 条件 | Guzzle 选项 |
|------|-------------|
| `GET` 请求 | `query`（请求体字段与 `#[QueryParam]` 合并） |
| 有 resource / `File` 参数，或 content-type 含 `multipart/form-data` | `multipart`（`File` 以 `fopen` 读入、`filename` 取文件名）+ `query` |
| content-type 含 `application/json` | `json` + `query` |
| 其他 | `form_params` + `query` |

multipart 请求会自动**移除手写的 `Content-Type` 头**——Guzzle 只在请求没有 Content-Type 时才补 boundary，否则会发出服务端无法解析的 multipart 请求。

### File 上传

```php
<?php

declare(strict_types=1);

use kuiper\http\client\attribute\HttpHeader;
use kuiper\http\client\attribute\PostMapping;
use kuiper\http\client\request\File;

interface UploadApi
{
    #[PostMapping('/upload')]
    #[HttpHeader('content-type', 'multipart/form-data')]
    public function upload(File $file, string $scene): void;
    // $file 进 multipart（filename 取 basename），$scene 也进 multipart
}
```

`File` 构造时第二个参数可指定文件名，缺省取路径的 `basename()`。

### request\Request（已废弃）

`request\Request` 参数把 `getOptions()` 返回的数组原样作为 Guzzle 选项，绕过上面所有映射规则。该类已标记废弃（类名与 PSR-7 的 Request 混淆、「独占选项」语义未在类型上表达），新代码建议用 `#[QueryParam]` / `#[HttpHeader]` 声明参数，或改用命名客户端传入自定义 Guzzle 选项。

## Header 映射

`#[HttpHeader]` 可标注在三个位置，按层次合并：

```php
<?php

declare(strict_types=1);

use kuiper\http\client\attribute\HttpClient;
use kuiper\http\client\attribute\HttpHeader;
use kuiper\http\client\attribute\GetMapping;

#[HttpClient(url: 'https://api.example.com')]
#[HttpHeader('accept', 'application/json')]              // 类级：本接口全部请求
interface IssueApi
{
    #[GetMapping('/issues')]
    #[HttpHeader('x-trace-id', '{traceId}')]             // 方法级：value 支持占位符
    public function listIssues(#[HttpHeader('x-request-id')] string $requestId): array;
    // 参数级：参数值作为 x-request-id 头
}
```

规则细节：

1. header 名统一转**小写**（类级、方法级、参数级一致）——仅大小写不同的同名 header 会被 Guzzle 合并成一条多值 header
2. header 值统一转字符串（避免 int/null 触发 PSR-7 header 值类型错误）
3. 方法级/类级 header 的 `value` 支持 `{参数名}` 占位符，与路径占位符共用一套消费逻辑
4. 参数级 header 只在参数值非 null 时生效

## 响应解析

无自定义解析器（`responseParser` 为空，见[配置指南](configuration)）时的解析流程：

1. **返回类型来源**: 优先解析方法 PHPDoc 的 `@return`（经 `ReflectionDocBlockFactoryInterface`，容器里没有该服务时跳过），失败或缺失时回退 PHP 原生返回类型
2. **空响应体**: 声明了非空返回类型（且不是 `void` / `never`）时抛 `UnexpectedValueException`（含方法名与返回类型）；`void` / `never` 方法和无返回类型声明的方法返回 null
3. **JSON 解析**: content-type 含 `json`，或目标类型是类/数组时尝试 `json_decode`；目标类型是类/数组但解码失败时抛 `RuntimeException`（截取前 200 字符便于定位）
4. **反序列化**: 目标类型是类/数组且拿到结构化数据时，经 `NormalizerInterface` 反序列化（[序列化模块](/modules/serializer/)）；标量类型原样返回

自定义 `responseParser` 时走 `RpcResponseFactoryInterface` 契约（适合 TARS 等自定义协议的 HTTP 传输），业务错误由响应工厂转换后直接抛出。

## 相关页面

- [配置指南](configuration) - 组件级与环境变量配置
- [错误处理](error-handling) - 请求失败的异常语义
