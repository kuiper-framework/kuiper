# 配置指南

## 概述

`kuiper\helper\Config` 是框架的统一配置容器。业务配置写在 `src/config.php` 返回的 `application.*` 数组里，[runtime 模块](/modules/runtime/) 启动时把它加载进 `Config`，各模块的 `*Configuration` 类再从中读取自己的键。本文讲 `Config` 自身的行为：键语法、合并策略、占位符与类型转换。

## 键语法

`Config` 支持两种键写法，可混用：

- **点路径**: `application.database.host` 访问嵌套数组
- **数字下标**: `application.servers[0]` 或 `application.servers.0` 访问列表元素

```php
<?php

declare(strict_types=1);

use kuiper\helper\Config;

$config = Config::create([
    'application' => [
        'servers' => ['web1', 'web2'],
    ],
]);

$config->get('application.servers[0]');  // 'web1'
$config->set('application.servers[2]', 'web3');
```

键不存在时 `get()` 返回 `$default`（默认 null），不抛异常；`has()` 判断存在性。写入时中间层不存在会自动创建。

## 合并策略

`ConfigInterface` 提供三种合并方法，框架的配置叠加（默认配置 ← 模块配置 ← 业务配置）全靠它们：

| 方法 | 语义 | 索引数组（列表） | null 值 |
|------|------|------------------|---------|
| `replace()` | **覆盖合并**：已有键被新值覆盖 | 整体覆盖 | 删除已有条目 |
| `merge()` | 覆盖合并，但列表**追加**而非覆盖 | 追加到已有列表末尾 | 删除已有条目 |
| `mergeWhenAbsent()` | **仅缺失时写入**：已有键保持不变 | 键存在时不处理 | 键存在时不处理 |

关联数组（map）在 `replace()` / `merge()` 下都会递归合并子节点；索引数组（`array_values($value) === $value` 判定）按上表处理。

```php
<?php

declare(strict_types=1);

use kuiper\helper\Config;

$config = Config::create([
    'logging' => ['level' => 'info', 'channels' => ['app']],
]);

$config->replace(['logging' => ['level' => 'debug']]);
$config->get('logging.level');        // 'debug'
$config->get('logging.channels');     // ['app']（replace 不动未出现的键）

$config->merge(['logging' => ['channels' => ['api']]]);
$config->get('logging.channels');     // ['app', 'api']（merge 追加列表）

$config->mergeWhenAbsent(['logging' => ['level' => 'notice']]);
$config->get('logging.level');        // 'debug'（已存在，不覆盖）
```

## 占位符

### {XXX} 引用其他配置项

配置值里写 `{键名}` 可以引用配置里的其他条目，`replacePlaceholder()` 负责展开：

```php
<?php

declare(strict_types=1);

// src/config.php
return [
    'application' => [
        'name' => 'myapp',
        'logging' => [
            // 引用上面的 application.name
            'prefix' => '{application.name}-log',
        ],
    ],
];
```

行为约束（`Config::replacePlaceholder()` 保证）：

1. 引用的键必须存在，否则抛 `InvalidArgumentException("Unknown config entry: '...'")`
2. 占位符可以嵌套（展开结果里还有占位符会继续展开）
3. 自引用（`a => '{a}'`）抛 `Unresolvable placeholder`；互相引用成环（`a => '{b}'`、`b => '{a}'`）抛 `Circular placeholder reference`——不会挂死进程

### {ENV.XXX} 引用环境变量

[runtime 模块](/modules/runtime/) 启动时把 `$_ENV` 与 `$_SERVER` 合并写入配置顶层 `ENV` 命名空间，因此配置文件里可以用 `{ENV.FOO}` 占位符引用环境变量：

```php
<?php

declare(strict_types=1);

// src/config.php
return [
    'application' => [
        'database' => [
            // 运行期展开为环境变量 DB_DSN 的值
            'dsn' => '{ENV.DB_DSN}',
        ],
    ],
];
```

注意两点：

- 占位符引用的是**启动时**的环境变量快照，之后进程内 `putenv()` 的修改不会反映进来
- `ENV.*` 条目自身的值不做占位符展开（`replacePlaceholder()` 的 predicate 跳过 `ENV.` 前缀键），避免环境变量值里恰好包含 `{...}` 被误展开

## 类型转换语义

类型化取值方法的转换规则与 PHP 强制转换（`(int)`、`(float)`、`(bool)`、`(string)`）一致：

| 方法 | 数组转标量 | null 转 | 备注 |
|------|-----------|---------|------|
| `getInt()` | 非空数组 → 1，空数组 → 0 | 0 | bool → 1/0，字符串按 `(int)` |
| `getFloat()` | 非空数组 → 1.0，空数组 → 0.0 | 0.0 | 与 `getNumber()` 行为相同（`getNumber()` 已废弃） |
| `getBool()` | 非空数组 → true，空数组 → false | false | 字符串：非空且非 `'0'` → true（注意 `'false'` 也是 true） |
| `getString()` | 空串（数组/不可字符串化对象） | 空串 | 标量与 `\Stringable` 正常转换 |

要解析环境变量的布尔值请用 `env_bool()`（严格字面量、非法值抛异常），不要用 `getBool()` 解析 `"false"` 字符串——后者会得到 true。

## application.* 命名空间

业务配置统一挂在 `application` 命名空间下。runtime 会先写入一组默认键（业务配置可覆盖），各模块再按需读取自己的子键：

```php
<?php

declare(strict_types=1);

// src/config.php
return [
    'application' => [
        // runtime 默认注入的键（值来自对应环境变量）：
        'env' => 'dev',              // APP_ENV
        'name' => 'app',             // APP_NAME
        'config_file' => '<项目根>/src/config.php',        // APP_CONFIG_FILE
        'container_config' => '<项目根>/src/container.php', // APP_CONTAINER_CONFIG
        'base_path' => '<项目根>',

        // 各模块的子键（举例，以各模块文档为准）：
        'logging' => [...],          // 日志模块
        'cache' => [...],            // 缓存模块
        'listeners' => [...],        // 事件模块
        'commands' => [...],         // 命令行模块
    ],
];
```

各模块的完整配置键见对应模块文档（[日志](/modules/logger/configuration)、[缓存](/modules/cache/configuration)、[事件](/modules/event/configuration)、[命令行](/modules/console/configuration)、[HTTP 客户端](/modules/http-client/configuration)、[数据库](/modules/db/configuration)、[runtime](/modules/runtime/configuration)）。

## 相关页面

- [概述](index) - Config 与工具函数用法
- [runtime 配置](/modules/runtime/configuration) - 配置加载顺序与 ENV 注入
