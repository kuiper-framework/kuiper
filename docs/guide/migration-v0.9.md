# v0.8 → v0.9 迁移说明

本文列出 v0.9 相对 v0.8 的**破坏性变更**、**行为变更**与**已删除模块**，以及对应的迁移动作。

- 破坏性变更：接口签名或可见性变化，升级后调用方/实现方需要同步修改。
- 行为变更：签名不变，但运行结果与默认行为不同。

::: tip 后续版本
v0.9.3 之后的变更（**v0.9.4-RC1** 预览版）见
[v0.9.4-RC1 预览版说明](./migration-v0.9.4.md)；
变更索引（相对 v0.9.3 dev 快照）见 [变更索引](./breaking-changes.md)，
版本兼容矩阵见 [版本兼容矩阵](./compatibility.md)。

> v0.9 系列尚未正式发布，v0.9.0 ~ v0.9.3 均为 dev 快照，
> 详见 [v0.9.4-RC1 预览版说明](./migration-v0.9.4.md) 的口径说明。
:::

## 一、破坏性 API 变更

### 1. RPC 中间件接口（v0.8 → v0.9 无需改动）

`kuiper\rpc\middleware\MiddlewareInterface::process()` 的第二个参数在 v0.8 与 v0.9 **都是**
`kuiper\rpc\RpcRequestHandlerInterface`，v0.8 的自定义中间件升级后无需修改。

v0.9 新增了 `kuiper\rpc\client\RequestHandlerInterface`（继承 `RpcRequestHandlerInterface`），
仅用于标记客户端侧的处理器，与中间件的参数类型无关。

### 2. `ConnectionInterface::connect()` 更名为 `connectToDatabase()`

```php
$connection->connect();          // 旧
$connection->connectToDatabase(); // 新
```

原因：PHP 8.4 起 `PDO::connect()` 是静态方法，`Connection extends \PDO` 无法再声明同名实例方法。

迁移动作：全局替换 `->connect()` 为 `->connectToDatabase()`；自定义 `ConnectionInterface` 实现类必须同步改名。

### 3. `StatementInterface` 新增 `getLastInsertId(): ?string`

自定义 `StatementInterface` 实现类需要补齐该方法。

### 4. `RpcServerRpcRequestHandler::serve()`

v0.9 早期版本把它改成了 private（导致 v0.8 的覆写失效），现已恢复为 **public**：
v0.8 的子类覆写与外部调用在 v0.9 仍然有效，无需修改。

### 5. `RpcServer` 变为 final

v0.8 没有 `RpcServer` 类（v0.8 的服务端是 `JsonRpcServerFactory`），因此**对 v0.8 升级者无影响**；
新代码若要定制服务端行为，请使用 `MiddlewareInterface` 组合能力。

### 6. HTTP 客户端异常统一包装

`#[HttpClient]` 代理在连接失败或服务端返回 4xx/5xx 时抛出
`kuiper\http\client\HttpClientException`，原始的 Guzzle 异常通过 `getPrevious()` 取得：

```php
try {
    $client->send();
} catch (\kuiper\http\client\HttpClientException $e) {
    $guzzleException = $e->getPrevious();
}
```

### 7. `HttpProxyClientFactory` 精简

- 删除 `getRpcResponseFactory()`、`getRpcResponseNormalizer()`
- `create()` 返回类型由 `T` 改为 `object`
- 默认响应工厂 `HttpJsonResponseFactory` 已删除，请改用 `#[HttpClient(responseParser: ...)]` 指定自己的实现
- `responseParser` 收到的仍是**传输层响应**（`TransportResponseInterface`，可用 `getContent()` / `getMetadata()`），
  与 v0.8 的 `HttpJsonResponseFactory` 契约一致

### 8. `RpcClient` 属性：`endpoint` / `protocol` 已恢复，参数顺序与 v0.8 一致

v0.9 的 `RpcClient` 构造参数顺序与 v0.8 保持一致（`(service, version, ns, ...)`），
位置传参的 v0.8 代码升级后语义不变。新增的 `serialization` 参数位于第 4 位
（v0.8 第 4 位是 `protocol`，位置传参两者语义相近，具名传参不受影响）。

`protocol` 与 `endpoint` 两个参数在 v0.9 早期版本被移除，导致 v0.8 的
`#[RpcClient(endpoint: 'http://host:8000/rpc')]` 直接抛“未知命名参数”。现已恢复：
`endpoint` 仍作为服务地址的默认值生效（优先级低于 `application.rpc.services` 与环境变量），
`protocol` 保留但不再使用。`getEndpoint()` / `getProtocol()` / `getNamespace()`
三个 v0.8 的方法也已恢复，读取它们的代码无需修改。

### 9. 构造函数签名变化

- `kuiper\db\AbstractCrudRepository::__construct()` 移除了未使用的 `EventDispatcherInterface` 参数
  （手动 `new` 的子类需要同步；DI 自动装配不受影响）。
- `kuiper\db\metadata\MetaModelProperty::createColumn()` 的 `$attributeConverter` 由可空收窄为不可空。
- `kuiper\db\metadata\MetaModelFactory::getEntityClass()` 对不存在的实体类抛
  `MetaModelException`（与 v0.8 一致，无需改动）。

### 10. `ConfigAwareTrait::$config` 改为不可空

v0.8 没有 `ConfigAwareTrait`（该 trait 是 v0.9 新增的），因此**对 v0.8 升级者无影响**。

新代码注意：`setConfig()` 之前访问 `$this->config` 会抛
`Error: Typed property must not be accessed before initialization`（原先返回 `null`）；
若使用方重新声明 `protected ?ConfigInterface $config = null` 会与 trait 冲突。

### 11. 事件配置不再实现 `Bootstrap`

`kuiper\event\EventConfiguration` 移除了 `implements Bootstrap` 与 `boot()`，
Swoole 启动钩子不再触发；监听器改为在首次 `dispatch()` 时惰性注册。

## 二、行为变更

### 数据库：主键未赋值的实体调用 `update()` / `delete()` 改为抛异常

v0.8 的 `AbstractCrudRepository::update()` / `delete()` 在主键未赋值时，只要实体配了
`#[NaturalId]`，就会**按自然键兜底**更新/删除。v0.9 移除了这条隐式路径：

| 方法 | v0.8 | v0.9 |
|---|---|---|
| `update($entity)` | 主键未赋值 + 配了 `#[NaturalId]` → 按自然键更新 | 抛 `InvalidArgumentException`：`Primary key of X is not assigned, the entity cannot be updated` |
| `delete($entity)` | 同上，按自然键删除 | 抛 `InvalidArgumentException`：`Primary key of X is not assigned, the entity cannot be deleted` |
| `deleteAll([$entity, ...])` | 逐个按主键/自然键删除 | 任一实体主键未赋值即抛异常，一条都不删 |
| `batchUpdate([$entity, ...])` | 生成 `WHERE id IN (...)` | 任一实体主键未赋值即抛异常，语句不执行 |

判定「主键未赋值」包含两种情况：属性为 `null`，以及自增列（`#[GeneratedValue]`）
仍是声明时的默认值（如 `public int $id = 0;`）。这么改的原因是主键未赋值时按主键定位
会退化成 `WHERE id = 0` 这类危险语句，v0.8 的自然键兜底同样容易在数据不唯一时误更新/误删。

不受影响的路径：`save()` / `batchSave()` 对主键未赋值的实体仍走 `insert()`，
`insert()` / `batchInsert()` 会跳过未赋值的自增列并回填数据库生成的主键；
`#[NaturalId]` 仍可用于查询（`findByNaturalId()` / `findAllByNaturalId()`）。
仅凭唯一键更新实体时用新增的 `updateByNaturalId()`（按全部 `#[NaturalId]`
定位、跳过主键卫语句、返回受影响行数，0 行可观测），`update()` 的默认行为不变。

迁移动作：需要按自然键（或其他条件）更新/删除时，改用显式接口定位：

```php
// v0.8：主键未赋值时按 #[NaturalId] 兜底
$repository->update($entity);
$repository->delete($entity);

// v0.9：按唯一键更新实体
$affected = $repository->updateByNaturalId($entity);

// v0.9：需要改唯一键本身或任意条件时，改用 criteria 接口
$repository->updateBy(
    fn (StatementInterface $stmt) => $stmt->where('code = :code', ['code' => $entity->code]),
    ['status' => 42]
);
$repository->deleteAllBy(
    fn (StatementInterface $stmt) => $stmt->where('code = :code', ['code' => $entity->code])
);
```

::: tip
`CrudRepositoryInterface` 没有 `deleteBy()`：按条件删除用 `deleteAllBy()`（删多条）
或 `deleteFirstBy()`（只删一条）；按主键删除仍用 `deleteById()`。
:::

### 数据库：`Statement::set()` 的非字符串值改为走绑定层

aura/sqlquery 7.0.0 把 `set()` 的值参数收窄为 `?string`，且两版 aura 都把值直接
内联进 SQL（不转义、不绑定）。v0.9 起 `set()` 对**非字符串**值统一改走 kuiper 自己的
绑定层：生成命名占位符交给 aura，原值执行期由 PDO 绑定。**字符串值不走绑定层**，
仍按 SQL 表达式语义原样内联。

| 调用 | v0.8（aura 3.x） | v0.9 |
|---|---|---|
| `set('status', 7)` | SQL 内联 `SET status = 7` | `SET "status" = :kuiper_kw_set_0` + 绑定 `7`，结果相同 |
| `set('flag', true)` / `false` | 内联 `1` / 语法错误的空值 | 按 `0` / `1` 绑定 |
| `set('col', null)` | 内联 `NULL` | 绑定 `null`，写入 SQL `NULL`，结果相同 |
| `set('name', 'abc')` | 内联 `SET name = abc`（`abc` 被当列名） | **不变**：仍是内联 `SET name = abc`（`abc` 被当列名），**不是绑定** |
| `set('col', '表达式')` | SQL 表达式原样传递 | 不变：字符串仍按表达式语义原样传递 |

执行结果对数字与 null 值完全等价；**变化的只有非字符串标量**（它们从「内联字面量」
变为「占位符 + 绑定」）。字符串值在 v0.8 与 v0.9 下**行为完全一致**：都是按
SQL 表达式语义原样内联，**从未提供过绑定语义**。需要继续传 SQL 表达式
（含 `NOW()`、`:name` 占位符、`NULL` 字面量）的用法不受影响。副作用：非字符串标量
不再出现在 SQL 文本里，依赖 SQL 文本的断言或慢查询日志会看到占位符而不是字面量。

::: danger `set()` 的字符串分支是 SQL 注入面，禁止传入用户输入
`set($column, $value)` 的**字符串** `$value` 会被原样拼进 SQL 语句，既不转义也不绑定。
因此 `set('name', $userInput)` 生成的 SQL 形如 `SET "name" = <用户输入原样>`：
若用户输入是 `abc`，`abc` 会被数据库当作**列名**（不是字符串字面量）解析；
若用户输入含引号或 SQL 片段，得到的就不是「写入一个字符串」而是**可被利用的
SQL 注入**。

安全写法只有两种：

```php
// ① 需要写入一个「值」：用标量类型（int / float / bool / null / DateTimeInterface），
//    v0.9 起走绑定层，值不出现在 SQL 文本里
$statement->set('status', 42);
$statement->set('created_at', $now);      // DateTimeInterface 走绑定层

// ② 需要写入任意字符串（含用户输入）：用 cols()，它始终走 aura 的绑定层
$statement->cols(['name' => $userInput]); // 生成 :name 占位符，值由 PDO 绑定
```
:::

::: tip 一句话记住
`set()` 只把**非字符串**当值，**字符串**一律当 SQL 表达式。用户输入一律走 `cols()`
或标量类型。
:::


### 缓存：池层校验键合法性，批量方法不再部分生效

v0.8 的 PSR-6 池层（`kuiper\cache\stash\CacheItemPool`）不校验键：`''`、`'/'`、`'//'`
这类**不含任何非空分段**的键会被各驱动 md5/sha256 成同一个存储键，互相覆盖且不报错。
v0.9 起池层与全部驱动（`Ephemeral` / `FileDriver` / `RedisDriver`）统一用
`KeyValidator` 校验：键按 `/` 拆分后必须至少包含一个非空分段，否则抛
`kuiper\cache\stash\InvalidArgumentException`。

该异常同时实现 `Psr\Cache\InvalidArgumentException` 与
`Psr\SimpleCache\InvalidArgumentException`，并且继承原生 `\InvalidArgumentException`，
所以原先 `catch (\InvalidArgumentException $e)` 的代码仍然有效，
PSR-6 调用方与经 `SimpleCache` 适配的 PSR-16 调用方也能按各自规范捕获：

```php
try {
    $pool->getItem($key);
} catch (\Psr\Cache\InvalidArgumentException $e) {
    // 键非法：为空或不含任何非空分段
}
```

批量方法（`getItems()` / `deleteItems()`）改为**先校验全部键、再执行**：任一键非法即抛
异常，既不返回部分结果，也不删除其中一部分条目。

迁移动作：调用缓存前确保键非空；动态拼键（如 `sprintf('%s/%s', $ns, $id)`）
时留意后半段可能为空的情况。

### 缓存：Redis 对象反序列化默认收紧为白名单（allowed_classes）

v0.8 的 `RedisDriver` 把 `unserialize()` 的 `allowed_classes` 硬编码为 `true`：
从 Redis 读出的 payload 会实例化其中出现的**任意类**，且配置面没有暴露这个
选项。Redis 是信任边界（可能承载其它业务的写入方），这条路径存在 PHP 对象
注入（POP 链）风险。

v0.9 起默认值改为 `false`：白名单外的对象反序列化为 `__PHP_Incomplete_Class`，
读取按 miss 处理并记录 logger warning。**v0.8 期间往 Redis 缓存过对象的业务，
升级后这些条目会按未命中处理（拿不到值）**；纯标量 / 数组缓存完全不受影响。

需要继续缓存对象时，通过 `application.cache.redis.allowed_classes` 显式配置
白名单。v0.9 支持精确类名与通配命名空间前缀混用，不必逐类列举：

```php
'cache' => [
    'redis' => [
        'allowed_classes' => [\DateTimeImmutable::class, 'App\Dto\*'],
    ],
],
```

通配按命名空间边界匹配：`App\Dto\*` 放行 `App\Dto\User` 与其子命名空间
（`App\Dto\Order\Item`），不会误伤仅共享前缀字符的类名（`App\DtoHelper`）；
裸 `"*"` 是非法配置，配置装载时即抛 `InvalidArgumentException`——想放行
所有类请显式写 `true`。语义细节与配置示例见
[v0.9 缓存最佳实践](../modules/cache/best-practices)。

迁移动作：升级前盘点 v0.8 期间写入 Redis 的对象条目，把涉及的类（或其
命名空间前缀）列入 `allowed_classes` 白名单。

### Web 会话：对象反序列化默认禁止实例化，提供 allowed_classes 白名单

v0.8 的 `CacheStoreSession` 在未配置签名/加密密钥时用 `unserialize()` 还原会话
数据，业务可以直接把身份对象存进会话。v0.9 默认改用 `allowed_classes: false`
加固（防会话 payload 触发任意类的 `__destruct` / `__wakeup`），旧会话里直存的对象
会变成 `__PHP_Incomplete_Class` 并按「未登录」丢弃——**升级后已登录用户会被登出**。

两种迁移路径：

1. **白名单（兼容旧会话）**：把业务身份类列入
   `application.web.session.allowed_classes`（env `WEB_SESSION_ALLOWED_CLASSES`，
   逗号分隔）。只有显式列出的类允许还原，其余仍被丢弃；**默认不配置 = 保持加固**。

   ```php
   'web' => [
       'session' => [
           'allowed_classes' => [\App\security\UserIdentity::class],
       ],
   ],
   ```

2. **改存数组 + 自定义还原（推荐）**：登录时把身份存为标量数组，读取时自行组装对象，
   不必开放反序列化白名单。common-services 的 admin-center 中的 `IdentitySessionStorage`
   就是这种写法的现成范例（会话只存数组，业务身份由 storage 还原）。

可观测性：被丢弃的键以 **error** 级日志记录（未配置 logger 时降级写 `error_log`），
并通过 `kuiper\web\session\CacheStoreSession::getDiscardedIncompleteEntryCount()`
暴露进程内累计计数——数值增长即说明有用户因白名单限制被登出，应接入监控告警，
避免静默全员登出。

### Swoole 运行环境变量

| v0.8 | v0.9 |
|---|---|
| `SERVER_PORT` | `SWOOLE_PORT` |
| `SERVER_WORKER_NUM` | `SWOOLE_WORKER_NUM` |
| `application.server.settings.package_max_length`（默认 `10485760`，10MB） | `SWOOLE_PACKAGE_MAX_LENGTH`（默认不设置，Swoole 自身默认 2MB） |
| `application.swoole.enable_coroutine`（默认 `true`） | `SWOOLE_ENABLE_COROUTINE`（默认 `true`，行为对齐 v0.8） |

变量名改动后，若沿用旧变量名服务会**静默监听 8080** 而不是原端口——部署配置需同步改名。

**协程开关（`SWOOLE_ENABLE_COROUTINE`）**：v0.9 预览版（≤0.9.4-RC4）默认关闭，
`Swoole\Coroutine\*` 协程客户端（如 PostgreSQL/MySQL/Redis 协程客户端）在
非协程 worker 中执行 IO 会**永久挂起**（请求超时且无任何错误日志，挂起链如
`SingleConnectionPool` → `CoroutineAwareLock` → `PG::connect`）。当前已恢复
默认开启（对齐 v0.8 与 Swoole 自身默认）；显式设 `SWOOLE_ENABLE_COROUTINE=false`
可关闭（布尔语义，非法值启动即抛异常），关闭时启动日志输出告警提示。
注意协程模式下多个请求交错执行，runner 不改写 `$_GET`/`$_POST` 等超全局变量——
依赖超全局变量的旧代码需改从 PSR-7 请求对象取值。

**请求体上限（`package_max_length`）**：v0.8 的 HTTP server 固定 10MB，
v0.9 不预设、回落到 Swoole 默认的 2MB。大请求体服务（图片上传等）升级后
超限连接会被 Swoole 直接断开（客户端看到连接被重置，服务端无业务日志）。
过渡方案：部署侧显式设置 `SWOOLE_PACKAGE_MAX_LENGTH` 为业务所需上限，例如
沿用 v0.8 行为设 `10485760`（10MB），或按实际最大请求体放大。该值在 worker
启动前读取一次，改后需重启进程。

### RPC 服务定位

客户端在 method 字段里发送的是 `服务名.方法名`（不含命名空间），服务端据此还原服务定位；
需要精确指定版本时可使用 `服务名:版本.方法名` 或 `命名空间:服务名:版本.方法名`。

### TARS RPC 协议（原 `LegacyHttpJsonRpcCodec`）

`LegacyHttpJsonRpcCodec` 已更名为 `TarsHttpJsonRpcCodec`：它的报文格式不是"某个旧版本"，
而是 **TARS RPC 协议在 HTTP 上的定制**（并不符合 JSON-RPC 2.0 规范）。
codec 配置只接受 `tars`（v0.9 曾提供 `v08` / `legacy-v08` 别名，已移除）。

| 能力 | v0.9 行为 |
|---|---|
| `result` | 单返回值直接输出；多返回值输出数组；启用 out 参数时按参数名返回 `{"": ret, "out1": ...}` |
| out 参数（PHP 引用参数） | 服务端回填并随 `result` 返回，客户端代理用 `list()` 回填给调用方；out 参数不出现在请求参数中 |
| `vector&lt;byte&gt;` | 生成为 `kuiper\serializer\BinaryString`，JSON 中被 base64 编码 |
| `error.code` | 使用业务异常 `getCode()`，缺失时回退 `-32603`；严格 JSON-RPC 2.0 请用 `HttpJsonRpcCodec` |

`RpcExecutorInterface` 新增 `executeAll(): array`，返回 `[返回值, ...out 参数]`。
自定义执行器实现需要补上该方法（HTTP 客户端执行器返回 `[返回值]`）。

| 位置 | 旧行为 | 新行为 |
|---|---|---|
| `kuiper\swoole\pool\PoolHelper::call()` | 异常也会 `release()` 归还连接 | 异常时 `discard()` 丢弃连接，避免长驻 worker 复用坏连接 |
| `kuiper\swoole\pool\PoolConfig::$agedTimeout` | `-1`（永不过期） | `300`（连接 5 分钟后回收重建） |
| `kuiper\cache\stash\driver\Ephemeral` | 反序列化固定 `allowed_classes => false` | 默认 `true`（与 symfony/cache 一致），可用 `application.cache.memory.allowed_classes` 收紧 |
| `kuiper\serializer\normalizer\ExceptionNormalizer` | 载荷 `class`/`message`/`code` | 保持不变（曾短暂包含 `file`/`line`，已移除，避免泄露服务器路径） |
| `CACHE_IMPLEMENTATION` | 仅环境变量 | 也可用 `application.cache.implementation` 配置项指定 |
| `kuiper\rpc\server\Service::fromObject()` | 暴露服务类全部 public 方法 | 服务类实现业务接口时，只暴露该接口的方法 |
| `kuiper\rpc\codec\AbstractJsonRpcCodec` | `result` 必须是数组 | 标量 `result` 会被包装为单个返回值 |
| `kuiper\rpc\server\RpcArgumentValidator` | 拒绝引用参数 | 引用参数视为 TARS out 参数，允许并跳过取值校验 |
| RPC 客户端的 `host` / `port` / `path` / `tls` 配置 | 只写进 Guzzle 的 `base_uri`，实际请求固定发往 `http://127.0.0.1:8080` | 解析出的 endpoint 附加到每个请求上，请求 URL 按配置生成（含 path，`tls`/443 走 https） |
| `kuiper\rpc\client\RpcExecutorInterface::execute()` | 只返回方法返回值 | 保持不变；需要 out 参数时用新增的 `executeAll()`（返回 `[返回值, ...out 参数]`） |
| `kuiper\rpc\client\ProxyGenerator` 生成的返回值类型 | 丢掉 `?`（可空返回值被声明成非可空） | 保留 `?` |
| 实现了 `kuiper\web\view\ViewAwareInterface` 的组件 | 视图不会被注入，`ControllerTrait::render()` 调用即报错 | 容器配置里有 `WebConfiguration` 时自动注入 `ViewInterface` |
| 路由中间件排序（相同 priority） | v0.9 早期版本按「方法级先于类级」执行，与 v0.8 相反：类级 `#[Jwt]` 晚于方法级 `#[PreAuthorize]` 执行，导致 JWT 校验不生效、接口一律 401 | 恢复 v0.8 语义：**同 priority 时类级先执行**，方法级 `#[PreAuthorize]` 能拿到类级 `#[Jwt]` 写入的身份；priority 数值小仍先执行 |
| 未认证请求的处理 | v0.9 早期对 HTML 形态请求（多数 API 客户端不带 `Accept` 头）一律 **302 跳 `/login`**——API 形态服务里 `/login` 路由通常不存在，跳转即死链；v0.8 是 401 | 默认恢复 **401**（业务异常 `UnauthorizedException` 也从 500 统一为 401）；浏览器表单场景显式配置 `application.web.login.redirect = true`（env `WEB_LOGIN_REDIRECT`）恢复 302 跳登录页，跳转地址由 `application.web.login.url` 指定，JSON 等 API 请求不受影响仍 401 |
| Web 会话对象反序列化 | v0.8 无限制（会话可直接存业务身份对象，`unserialize()` 允许任意类实例化） | 默认 `allowed_classes=false`（对象变 `__PHP_Incomplete_Class` 被丢弃、用户被判未登录）；把类列入 `application.web.session.allowed_classes` 白名单即可还原，被丢弃的键有 error 日志与进程内计数可观测。详见上文「Web 会话」一节 |
| 控制器视图注入 | v0.9 早期只注入给**显式实现** `kuiper\web\view\ViewAwareInterface` 的组件；框架 `web\controller\AbstractController` 没有实现该接口，下游自定义基类未实现时视图静默不注入、`render()`/`$this->view` 运行期抛错（HTTP 500） | `AbstractController` 默认 `implements ViewAwareInterface`（对齐 v0.8）：继承框架基类的控制器**无需改动**即可注入视图；**不继承框架基类的自定义控制器基类必须自行 `implements ViewAwareInterface`**（或 use `ViewAwareTrait`），缺视图时 `render()` 抛出带指引的可读 `ViewException` 而非运行期空指针。注入的是延迟解析的 `LazyView` 占位（首次渲染才解析真实视图），API 形态应用不在启动期构造视图环境 |
| RPC 服务端默认报文格式 | v0.8 的 JSON-RPC 服务端即 TARS 报文，部署无需任何 codec 配置 | 默认 `tars`（v0.8 兼容，无需配置）；需要严格 JSON-RPC 2.0 时显式设 `RPC_SERVER_CODEC=default` |
| RPC 报文细节 | v0.8：请求带 `@extended: "1.0"`、`id` 为整数；响应回显 `@extended` 并返回 `[返回值, ...out 参数]`，以 `\r\n` 结尾；错误带 `error.data`（base64 异常） | 完全沿用 v0.8 报文：TARS 客户端请求总是带 `@extended`、id 为整数；服务端按 `@extended` 决定返回完整数组还是单值；错误带 `error.data`（默认 `base64(json{...})`，设 `RPC_SERVER_ERROR_DATA_ENCODING=php-serialize` 可恢复 v0.8 的 `base64(php-serialize)`） |
| RPC 错误响应的 HTTP 状态码 | v0.8：请求级错误 400、业务异常 500 | 统一 200（错误在响应体的 `error` 结构里），两端客户端都不依赖状态码；依赖 5xx 告警的部署可设 `RPC_SERVER_ERROR_HTTP_STATUS=v08` 恢复 400/500 语义 |
| RPC 客户端默认 `serialization` | `jsonrpc` | `tars`（v0.8 兼容，与服务端默认一致）；需要严格 JSON-RPC 2.0 时配置 `application.rpc.default.serialization = jsonrpc` |
| RPC 客户端地址环境变量 | `JSONRPC_CLIENT_{接口全类名大写}__ENDPOINT` 等（`JsonRpcClientFactory::envOptions()` 只读 `$_ENV`） | 新前缀 `RPC_{NS}_{SERVICE}__HOST` / `__PORT` / `__PATH` / `__SERIALIZATION`（前缀由 `#[RpcClient(service, ns)]` 决定）；**v0.8 的旧前缀仍然生效**（旧的 `.env` 与部署环境变量无需改动）。读取合并 `getenv()` 与 `$_ENV`，`php -S` 默认 `variables_order=GPCS` 下进程环境变量不可见，需要 `.env` 或 `EGPCS`。生效优先级：环境变量 > attribute 上的 `endpoint` > `application.rpc.services` > `application.rpc.default` |
| 同一接口既做客户端又做服务端 | **互斥**：`JsonRpcClientConfiguration` 跳过 `#[JsonRpcService]` 标注的接口，客户端 definition 不会生成，需改用 `application.jsonrpc.server.services` 配置注册服务端 | 可共存：`#[RpcClient]` 接口与 `#[RpcService]` 实现（`IS_INSTANCEOF` 扫描）互不干扰，同一份生成代码可同时用于两端 |
| HTTP 端口与路径分发 | 一个端口一个 listener：`application.server.ports` 里逐端口指定 `jsonRpcHttpRequestListener`（RPC）或默认网页 handler | 默认单端口按路径分发（`/rpc` 前缀走 JSON-RPC，`application.http.rpc_path` 可改）；设 `application.http.rpc_port`（env `APP_JSONRPC_PORT`）保留 v0.8 的双端口部署方式 |
| 命令行命令注册 | `kuiper\di\attribute\Command`（`kuiper\swoole\Application` 扫描，configure/execute 写法） | 新写法是 Symfony Console 的 `#[AsCommand]` + `__invoke()`，由 `kuiper\console\ConsoleApplicationConfiguration` 注册；**v0.8 的 `kuiper\di\attribute\Command` 仍被扫描**，命令类无需改写 |
| `kuiper\web\view\PhpView` | 模板变量名与内部参数同名（如 `name`、`context`）时被顶掉 | 模板变量名不受限制 |

## 三、已删除的模块与类

| 模块 | 说明 |
|---|---|
| ~~`src/resilience/`~~ | **v0.9 已重新并入**（`kuiper\resilience\*` 命名空间不变）：熔断器与重试器作为框架模块提供，见 [弹性组件](/modules/resilience/)。旧代码的 `use` 语句无需改动；`ResilienceConfiguration` 由自动装配接管，配置键从 `application.client.*` 改为 `application.resilience.*` |
| `src/event/AsyncEventDispatcher`、`AsyncEventTask`、`AsyncEventTaskProcessor` | 异步事件体系移除；`AsyncEventDispatcherInterface` 与 `#[Async]` 仅作为占位保留，已标记 `@deprecated` |
| `kuiper\db\converter\EnumConverter` | 移除；`#[Enumerated]` 保留但不再生效，已标记 `@deprecated` |
| `kuiper\serializer\normalizer\EnumNormalizer` | 由 `PhpEnumNormalizer` 取代 |
| `kuiper\http\client\HttpJsonResponseFactory`、`HttpRpcRequestFactory` | 由 `#[HttpClient]` 执行器模型取代 |
| `kuiper\Application` | 由 `kuiper\runtime\Runtime` + `public/index.php` 入口取代 |
| `kuiper\jsonrpc\attribute\JsonRpcService` | 由 `kuiper\rpc\attribute\RpcService` 取代（tars-generator v0.9 已直接产出新注解） |
| `kuiper\jsonrpc\attribute\JsonRpcClient` | 由 `kuiper\rpc\attribute\RpcClient` 取代；注意 v0.8 的 `ComponentCollection` 按**精确类名**扫描，客户端接口必须用 tars-generator v0.9 重新生成（v0.7 生成的 `#[JsonRpcClient]` 在 v0.9 不可用） |
| `kuiper\jsonrpc\core\BinaryString` | 由 `kuiper\serializer\BinaryString` 取代（取值方法从 `__toString()` 变为 `getData()`） |
| `kuiper\jsonrpc\config\JsonRpcClientConfiguration`、`JsonRpcServerConfiguration` | 由 `kuiper\rpc\RpcClientConfiguration` / `RpcServerConfiguration` 取代（容器配置类名变化，`container.php` 需同步） |
| `kuiper\swoole\task\*`（`AbstractTask`、`Queue`、`QueueInterface`、`DispatcherInterface`、`ProcessorInterface`、`CallbackProcessor`）、`kuiper\swoole\server\workers\Task` / `TaskWorker`、`kuiper\swoole\attribute\TaskProcessor`、`kuiper\swoole\event\TaskEvent`、`WorkerStartEvent` 及其监听器 | task 队列 / 处理器体系已由 `kuiper/task` 组件恢复（swoole / 进程文件 / beanstalkd / db / redis 驱动，调度语义与 v0.8 一致；v0.9 P1 起投递签名改 `put(task, ?PutOptions): TaskHandle`），见[第六节「后台与定时任务」](#background-tasks)与 [Task 组件文档](/modules/task/)；`server\workers\*`（fork 自管进程）未恢复，由 `console task-worker` 常驻命令承接 |
| `kuiper\metrics\*`（`Metrics`、`MetricsConfiguration`、Prometheus / Statsd exporter）、`kuiper\tracing\*`（以及依赖的 `kuiper/tracing-client` 外部包） | v0.8 单体时代的指标 / 链路组件，v0.9 **不再提供**（随附的 `kuiper/metrics` 包已从仓库删除），功能由 `kuiper/otel` 承接（OTel traces + metrics 统一出口）。旧 `container.php` 里引用 `MetricsConfiguration` 等类会**启动即 fatal**（类不存在），见[第八节必做项](#八、迁移动作清单) |
| `kuiper\di\attribute\Controller` | 由 `kuiper\web\attribute\Controller` 取代（控制器 use 语句需同步） |
| `kuiper\web\AbstractController` | 由 `kuiper\web\controller\AbstractController` 取代（控制器 use 语句需同步） |

## 四、v0.8 升级者无需改动的部分

下列 v0.8 用法在 v0.9 保持原样可用（v0.9 提供了兼容实现），迁移时不必改动：

| v0.8 用法 | v0.9 的兼容做法 |
|---|---|
| `extra.kuiper`（库包声明 configuration / component-scan，由 component-installer 插件聚合） | 插件改为运行时聚合（`AutoConfigurationLoader` 读 `installed.json`，不再改写 container.php）；kuiper 单体包自带全部组件声明，应用 `container.php` 可以只留自己的 `component_scan`。设 `AUTO_CONFIGURATION_ENABLED=false` 关闭 |
| `#[JsonRpcClient(service: 'X', ns: 'Y')]`（客户端接口） | v0.9 的客户端扫描改为 `IS_INSTANCEOF`，可识别 `RpcClient` 的子类；项目里自定义一个 3 行的兼容 attribute 即可继续用 tars-generator 0.7 生成的代码，不必重新生成契约 |
| `#[JsonRpcService(service: 'X')]`（服务端接口） | 同上（`RpcService` 扫描本来就是 `IS_INSTANCEOF`） |
| `kuiper\jsonrpc\core\BinaryString`（DTO 里的二进制字段） | 改用 `kuiper\serializer\BinaryString`（构造与 `__toString()` 兼容，多了 `getData()`）；或项目内自定义一个继承它的同名类 |
| `kuiper\jsonrpc\config\JsonRpcClientConfiguration` / `JsonRpcServerConfiguration` | 改用 `kuiper\rpc\RpcClientConfiguration` / `RpcServerConfiguration`（非 final，可继承）；或在项目内写一个继承新类的同名 shim |
| `#[Command('query')]` + `configure()`/`execute()`（命令类） | v0.9 保留了 `kuiper\di\attribute\Command`，`ConsoleApplicationConfiguration` 同时扫描它与 `#[AsCommand]`，命令类无需改写 |
| `#[RpcClient(endpoint: 'http://host:8000/rpc')]` | `endpoint` 参数已恢复并生效（优先级低于 `application.rpc.services` 与环境变量） |
| `getEndpoint()` / `getProtocol()` / `getNamespace()`（attribute 读取） | 三个方法均已恢复 |
| `JSONRPC_CLIENT_{接口全类名}__*` 环境变量 | 仍然生效（新前缀优先）。v0.8 的 `__ENDPOINT` 是完整 URL（`http://host:port/path`），v0.9 会把它拆成 host / port / path / tls 再用 |
| `RpcServerRpcRequestHandler::serve()` 的子类覆写 | 已恢复 public，覆写继续有效 |
| `new RpcClient('IpObj', '1.0', 'ns')`（位置传参） | 构造参数顺序与 v0.8 保持一致（`service, version, ns`），升级后语义不变 |

## 五、与 v0.8 的互操作

v0.9 的 TARS 报文与 v0.8 服务协议逐字节对齐，以下结论均经真实进程端到端验证
（v0.9 客户端 ↔ 临时拉起的 v0.8 服务端；v0.8 客户端 ↔ v0.9 ip-server，见
`winwin/ip-server-client` 的 `feature/kuiper-v08-client` 分支与 `docs/migration-v0.8.md`）：

**兼容的部分**

- 报文：v0.8 客户端固定发 `{"id": &lt;int&gt;, "jsonrpc": "2.0", "method": "Svc.m", "params": [...], "@extended": "1.0"}`，
  v0.9 服务端见 `@extended` 即回显并返回完整 `[返回值, ...out 参数]`；
- 业务错误码：`error.code` 两端都使用业务异常的 `getCode()`，升级不改变调用方看到的错误码；
- HTTP 状态码：两端客户端都不依赖状态码（v0.9 恒返回 200，错误在响应体里）。

**唯一的已知差异：`error.data` 的编码格式**

| 方向 | 行为 |
|---|---|
| v0.9 服务端 → v0.9 客户端 | `base64(json{class,message,code})`（v0.9 的 `ExceptionNormalizer`），可还原异常对象 |
| **v0.9 服务端 → v0.8 客户端** | v0.8 客户端按 `base64(serialize(异常对象))` 反序列化，必然失败，回退为抛
  `ServerException($message, $code)`——业务码与消息**正确透传**，但不能还原服务端的原始异常类，
  且运行时会触发一条 `unserialize` notice（预期行为，可忽略） |
| **v0.8 服务端 → v0.9 客户端** | 对称的不兼容：v0.9 客户端解析 `base64(serialize(...))` 失败后同样回退，
  错误码与消息仍透传（已实测：v0.9 客户端调用 v0.8 ip-server 可正常取到业务错误码 `1011400`） |

服务端升级到 v0.9 后，存量 v0.8 客户端无需任何改动即可继续调用；
若调用方依赖 `error.data` 还原异常类，需将调用方也升级到 v0.9 客户端。

## 六、运行时入口

v0.8 的入口是 `kuiper\swoole\Application::run()`（`src/index.php`，命令行与服务器共用，
`#[Command]` 由其扫描注册）；v0.9 统一通过 `SERVER_MODE` 选择运行模式：

```bash
SERVER_MODE=php        # php -S / php-fpm
SERVER_MODE=swoole     # Swoole HTTP 服务器
SERVER_MODE=frankenphp # FrankenPHP worker 模式
```

标准入口：

```php
<?php
// public/index.php
require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return function (Psr\Container\ContainerInterface $container) {
    return $container->get(\kuiper\runtime\MappedRequestHandler::class);
};
```

::: warning 根目录必须有 `.env`
symfony/runtime 的 `bootEnv()` 会读取 `project_dir/.env`，文件缺失直接抛
`PathException` 导致 500（只有 `.env.local` 不够）。新项目请至少提交一份
只含非敏感默认值的 `.env`（或部署流程里 `cp .env.example .env`）。
:::

命令行入口对照：v0.8 的 `kuiper\di\attribute\Command` + `configure()/execute()` 写法，
换成 v0.9 的 Symfony `#[AsCommand]` + `__invoke()`，由 `kuiper\console\ConsoleApplicationConfiguration`
扫描注册到 Symfony Console（v0.8 没有独立的 console 组件，命令与服务器共用一个入口）。

### 后台与定时任务：swoole 与进程驱动均已由 kuiper/task 恢复 {#background-tasks}

v0.8 的 `kuiper\swoole\Application::run()` 带一整套后台任务设施：task 队列
（`kuiper\swoole\task\*`）、独立 task worker 进程（`server\workers\Task` /
`TaskWorker`）、`WorkerStartEvent`（task 调度常挂在这里）。v0.9 早期版本
整体移除；**v0.9.5 起以独立组件 `kuiper/task` 恢复**（调度语义与 v0.8 一致，
装配改为可选组件模式），详见 [Task 组件文档](/modules/task/)。

同一套任务 API（`AbstractTask` + `#[TaskProcessor]` + `QueueInterface::put()`）
按部署形态选驱动，迁移时按 `SERVER_MODE` / 中间件对号入座：

| 部署形态 | 路径 |
|---|---|
| `SERVER_MODE=swoole` + `SWOOLE_TASK_WORKER_NUM>0` | swoole 驱动：任务在 Swoole task worker 进程消费（定时调度挂 `WorkerStartEvent` + `Swoole\Timer::tick`） |
| `SERVER_MODE=php` / `frankenphp` | 进程文件驱动：`put()` 写队列文件，`php bin/console task-worker` 常驻消费（sidecar 容器共享 storage 卷） |
| `SERVER_MODE=swoole` 但不想开 task worker | 同上走文件驱动（`SWOOLE_TASK_WORKER_NUM` 不设置即兜底；`TASK_DRIVER=file` 可显式指定） |
| 已有 beanstalkd 中间件 / 需要多实例消费 | beanstalkd 驱动：`TASK_DRIVER=beanstalkd` + `composer require pda/pheanstalk`（reserve 原子抢占，多实例安全；k8s 部署 beanstalkd 需 `-b` 开 binlog 持久化）；beanstalkd 多实例生产形态用 `task-worker-pool` 命令（master + fork worker、SRV 端点自愈），消费编排详见 [Task 组件文档「beanstalkd 增强」](/modules/task/#beanstalkd-增强-多端点-srv-消费编排池-埋点) |
| 应用自有 MySQL 8 / 持久化敏感场景 / 需要 stat 与多实例消费 | db 驱动：`TASK_DRIVER=db` + `composer require kuiper/db`（连接复用 db 组件；按 Task 组件文档「db 驱动」节 DDL 手工建表，SKIP LOCKED 抢占多实例安全，`task-cleanup` 命令管理 buried 保留策略） |
| 已有 redis 实例 / 延迟与多实例消费场景 / 不想建表 | redis 驱动：`TASK_DRIVER=redis` + `composer require predis/predis`（或用 ext-redis 扩展；Lua 脚本原子抢占 / 搬运 / 回收多实例安全，键前缀与容量规划见 Task 组件文档「redis 驱动」节） |

v0.9 P1 起投递签名统一为 `put(task, ?PutOptions): TaskHandle`
（v0.8 的 `put(task, workerId, onFinish): int` 中 workerId 移除、
onFinish 进 `PutOptions`，delay / priority / tube / ttr 也由 `PutOptions`
携带；各驱动经 `capabilities()` 声明能力位，能力错配在 put() 期显式抛
异常）。能力矩阵、驱动选择与重试语义详见
[Task 组件文档](/modules/task/)。

**RetryException 重试上限语义变化（v0.9.5 起）**：`maxRetries = N`
表示任务总运行 **N+2 次**（四驱动统一 `计数 > maxRetries` 判定：
beanstalkd 用原生 `releases`、db / redis / file 用 `attempts`，均与
job-queue 现网一致）；P1 冻结时的实现为总运行 N+1 次（beanstalkd /
file），db / redis 早期实现为 `>=` 判定同样少跑一次，均已修正——升级后
重试类任务会比此前多运行一次，对"最多重试 3 次"的预期按 N+2 校准。

swoole 模式迁移改动集中在：

- `kuiper\swoole\task\*` → `kuiper\task\*`（类名不变，use 语句同步）；
- `kuiper\swoole\event\WorkerStartEvent` →
  `kuiper\runtime\event\WorkerStartEvent`；
- v0.8 配置 `application.swoole.task_worker_num` →
  环境变量 `SWOOLE_TASK_WORKER_NUM`；
- `server\workers\*`（fork 自管进程体系）没有恢复：由 `console task-worker`
  常驻命令承接（队列驱动换为文件队列，任务类与处理器代码不变）。

php / frankenphp 模式迁移改动集中：

- 定时任务：v0.8 挂 `WorkerStartEvent` tick 的周期任务改由 task-worker
  常驻进程承接（或保留独立 CronJob 形态——「每天跑一次」类任务不受影响）；
- 请求侧投递：v0.8 直接调 task 队列的代码改 `QueueInterface::put()`，
  投递即写队列文件立即返回，消费由 task-worker 进程异步完成。

「每天跑一次」类任务也可以继续用独立进程（systemd timer、k8s CronJob、
`crontab`）或 `task-worker --once` 配合调度器；跨服务的异步处理仍推荐
独立消费进程，HTTP 进程只负责投递。

已按 sync-daemon（自管 server + tick）或 RequestStarted 懒启动 Timer 迁移
的项目（如 packagist-proxy、metric-exporter），可择机迁回 `kuiper/task`：
语义等价（packagist-proxy 的 sync-daemon 正是文件驱动的语义参照——
rename 原子抢占 + 每秒轮询 + SIGTERM 优雅退出），各自手写的
注册表/节流逻辑可交给框架组件。

::: warning swoole 模式的已知缺陷
v0.9 系列（含 0.9.4-RC3）在 `SERVER_MODE=swoole` 下存在 **`POST /rpc` 全 404**
的已知缺陷（worker 重建时绕过入口 handler，修复随 v0.9.4 正式版合入），
详见 [RPC 服务端文档](/modules/rpc/server#swoole-rpc-404)。
纯 RPC 服务升级后请先用 curl 自查。
:::

## 七、依赖按组件安装

v0.9 起 Kuiper 按 monorepo 组件独立发包，应用按需引入子包；
每个子包自带自己的硬依赖，装包即装依赖：

| 能力 | 安装子包 | 自动带入的硬依赖 | 仍需自选的可选依赖 |
|---|---|---|---|
| Web（路由/控制器/中间件/视图） | `kuiper/web` | `slim/slim`、PSR-17 实现 `nyholm/psr7`（默认） | 换 PSR-7 实现可装 `slim/psr7` 等（配 `WEB_HTTP_FACTORY`）；Twig 视图需 `twig/twig`；完整应用还需 `kuiper/runtime`（运行时入口） |
| http-client / RPC 客户端 | `kuiper/http-client` / `kuiper/rpc` | — | HTTP 传输需 `guzzlehttp/guzzle` |
| 命令行（`#[AsCommand]`） | `kuiper/console` | `symfony/console` | — |
| 日志 | `kuiper/logger` | `monolog/monolog` | — |
| OTel 链路与指标 | `kuiper/otel` | `open-telemetry/sdk`、`exporter-otlp`、`sem-conv` | — |
| db | `kuiper/db` | `aura/sqlquery`、`nesbot/carbon` | — |
| serializer | `kuiper/serializer` | `cuyz/valinor` | — |
| 缓存 | `kuiper/cache` | `predis/predis` | — |
| 后台任务（swoole / 进程 / beanstalkd / db / redis 驱动） | `kuiper/task` | `kuiper/runtime`、`symfony/console` | swoole 驱动需 `ext-swoole`；进程文件驱动默认启用，`task-worker` / `task-worker-pool` 命令的优雅退出需 `ext-pcntl`；beanstalkd 驱动需 `pda/pheanstalk`（suggest）；db 驱动需 `kuiper/db`（suggest）；redis 驱动需 `ext-redis` 或 `predis/predis`（suggest，二选一）；埋点需 `kuiper/otel`（suggest，未安装不装配） |
| 反射 | `kuiper/reflection` | `nikic/php-parser`、`phpstan/phpdoc-parser` | — |

组件的装配与否由**装了哪个子包**决定：未安装的组件不参与自动装配
（配置类带 `#[ConditionalOnClass]`，依赖缺失时整体不装配，不会抛"类不存在"）；
已安装的组件由运行时的自动装配清单接入，无需在 `src/container.php` 里手动列出
（显式列出仅用于覆盖或调整顺序）。

> 升级已有应用时：若升级后某个功能"静默消失"，多半是对应组件的依赖没装
> （例如原先由框架间接带来的 `guzzlehttp/guzzle`）。两类典型症状：
> - 缺 `monolog/monolog`：日志组件不装配，后续依赖 LoggerFactory 的配置类
>   抛出隐晦的 TypeError（如 `Argument #2 ($loggerFactory) must be of type
>   LoggerFactoryInterface`）；
> - 控制器继承了 `winwin\support\controller\AbstractController`（ValidationTrait
>   注入 NormalizerInterface）→ 必须装 `cuyz/valinor`，否则
>   `NormalizerInterface cannot be resolved`。

### `.env` 加载：vlucas/phpdotenv 可以删除

v0.9 的运行时（`kuiper\runtime\Runtime` → `symfony/runtime` → `symfony/dotenv`）已经自动加载
项目根目录的 `.env`，应用不再需要显式调用 dotenv 库。

v0.8 常见的引导写法：

```php
// v0.8：src/index.php
use Dotenv\Dotenv;

Dotenv::createUnsafeImmutable(dirname(__DIR__))->safeLoad();
```

升级到 v0.9 后：

1. 删除上面这段引导代码（`symfony/runtime` 接管后再加载一次属于重复加载）。
2. 从 `composer.json` 的 `require` 中移除 `vlucas/phpdotenv`（`composer remove vlucas/phpdotenv`）。
3. 读取环境变量改用 `kuiper\helper\env()`（读 `$_ENV` / `$_SERVER`）或直接读 `$_ENV`，
   **不要用 `getenv()`**：

   | 读取方式 | 能读到 `.env` 里的值 | 说明 |
   |---|---|---|
   | `kuiper\helper\env('APP_NAME')` | ✅ | 推荐，内部读 `$_ENV` → `$_SERVER` |
   | `$_ENV['APP_NAME']` | ✅ | 同上 |
   | `getenv('APP_NAME')` | ❌ | symfony/dotenv 默认只写 `$_ENV` + `$_SERVER`，不写 putenv（避免线程不安全） |

   确需让 `getenv()` 也能读到时，可给 runtime 传 `use_putenv => true`（官方标注不推荐），
   或改用 `kuiper\helper\env()`。

> 不要两个库同时加载：symfony/dotenv 判断"变量已存在"只看 `$_SERVER` / `$_ENV`，
> 而 vlucas 的 immutable 系列会把 `getenv()` 一起纳入判断，双加载时加载先后会影响变量取值。

**测试用的 `tests/.env`**：如果测试套件依赖单独的 `tests/.env`（常见于 CI 流水线生成），
把 v0.8 的 `Dotenv::createUnsafeImmutable(__DIR__)->load()` 改成 symfony/dotenv 的写法。

推荐**只加载 `tests/.env`、不加载项目根目录的 `.env`**——根目录 `.env` 指向的是开发/生产
环境的数据库与缓存，测试误用可能造成数据丢失：

```php
use Symfony\Component\Dotenv\Dotenv;

$dotenv = new Dotenv();
if (is_file(__DIR__.'/.env')) {    // 只认 tests/.env
    $dotenv->load(__DIR__.'/.env');
}
```

同时给 runtime 传 `disable_dotenv => true`，避免 `symfony/runtime` 再把根目录 `.env` 加载进来：

```php
$runtime = new Runtime([
    'project_dir' => dirname(__DIR__),
    'disable_dotenv' => true,
]);
```

此时测试进程的变量来源只有两处：**进程/CI 注入的环境变量**（优先级最高，
symfony/dotenv 默认不覆盖已存在的变量）与 **`tests/.env`**；
`tests/.env` 不存在时，组件一律走 kuiper 的默认值（内存缓存、本地文件日志等）。

## 八、迁移动作清单

**必做**（无法用兼容层消除）

1. 替换 `->connect()` 为 `->connectToDatabase()`（PHP 8.4 起 `PDO::connect()` 是静态方法，
   `Connection extends PDO` 无法再声明同名实例方法）。
2. 自定义 `StatementInterface` 实现类补齐 `getLastInsertId(): ?string`。
3. 自定义 `ConnectionInterface`、`HttpProxyClientFactory` 子类按新签名调整。
4. ~~依赖 `src/resilience/` 的代码迁移到独立实现~~ —— v0.9 已重新并入 `src/resilience/`，只需把配置键从 `application.client.circuitbreaker` / `application.client.retry` 改为 `application.resilience.circuitbreaker` / `application.resilience.retry`。
5. 依赖 `#[Async]` / `#[Enumerated]` 的代码改为同步实现或新的等价方案。
6. 服务端若用 v0.8 的 `application.server.ports` + `jsonRpcHttpRequestListener` 双端口模型，
   改为 `application.http.rpc_path` / `rpc_port`（v0.9 已保留双端口兼容，
   设 `APP_JSONRPC_PORT` 即可沿用旧部署）。
7. 删除 v0.8 的 `vlucas/phpdotenv` 引导代码，并把 `vlucas/phpdotenv` 从 `composer.json` 中移除
   （v0.9 由 `symfony/runtime` 自动加载 `.env`；同时把读环境变量的 `getenv()` 改成
   `kuiper\helper\env()`，见第七节）。
8. 依赖「主键未赋值时按 `#[NaturalId]` 兜底」的 `update()` / `delete()` 调用，
   改为 `updateBy()` / `deleteAllBy()` / `deleteFirstBy()` 等 criteria 接口
   （v0.9 对主键未赋值的实体直接抛异常，见第二节）。
9. 调用 PSR-6 缓存池 / PSR-16 `SimpleCache` 前确保键非空且至少含一个非空分段
   （`''`、`'/'`、`'//'` 会抛 `InvalidArgumentException`）；
   `getItems()` / `deleteItems()` 在任一键非法时不再部分生效，见第二节。
10. v0.8 期间往 Redis 缓存过**对象**的业务：升级后这些条目按 miss 处理
   （`allowed_classes` 默认从 `true` 收紧为 `false`），把涉及的类或命名空间
   前缀列入 `application.cache.redis.allowed_classes` 白名单；纯标量 / 数组
   缓存不受影响，见第二节。
11. **清理 `container.php` 里引用已删除组件的配置类**：v0.8 由 component-installer
    生成的 configuration 清单里若有 `MetricsConfiguration`、`TracingConfiguration`
    等 v0.9 已删除的类，升级后启动即 **fatal（类不存在）**。v0.9 的组件装配改为
    运行时聚合（`AutoConfigurationLoader` 读 `installed.json`），`container.php`
    可以只保留自己的 `component_scan`——**先清空 configuration 列表再启动**，
    是升级后第一个要跑通的动作。
12. v0.8 跑在 `kuiper\swoole\Application` 的 **task 队列 / 定时任务**：
    v0.9 早期版本移除了整套 task 体系且官方 runtime 无启动钩子；
    v0.9.5 起装 `kuiper/task` 按部署形态迁移（swoole 驱动 / 进程文件驱动 +
    `console task-worker` 命令），见 [「后台与定时任务」](#background-tasks)。

**可选**（有兼容实现，不改也能跑）

13. 客户端契约不必用 tars-generator 0.9 重新生成：v0.9 的客户端扫描支持 `RpcClient` 的子类，
   项目里加一个 3 行的 `JsonRpcClient` 兼容 attribute 即可继续用 0.7 生成的代码
   （见第四节）。
14. `container.php` 里的 `JsonRpcClientConfiguration` / `JsonRpcServerConfiguration`
   可以保留——写成继承 `RpcClientConfiguration` / `RpcServerConfiguration` 的同名 shim 即可。
15. 客户端地址环境变量 `JSONRPC_CLIENT_*__*` 仍然生效，不必改成 `RPC_{NS}_{SERVICE}__*`。
16. 命令类可以保留 v0.8 的 `kuiper\di\attribute\Command` + `configure()`/`execute()` 写法。
17. 自定义 RPC 中间件、`#[RpcClient]` 的 attribute 读取（含位置传参，顺序与 v0.8 一致；
    `getEndpoint()` / `getProtocol()` / `getNamespace()`）、`serve()` 的子类覆写都不需要改。

**升级后建议**

18. 执行 `composer update`，并用 `COMPONENT_SCAN_CACHE_TYPE=file` 跑一次冷/热两次启动，
    确认组件扫描缓存路径正常。
