# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.


## 仓库布局与文档维护

本仓库是**唯一的开发来源**，采用 monorepo 布局：每个组件一个独立包（`<包>/src/`，
各自 `composer.json`，可拆包发布到 `kuiper-framework/<包>`），测试在 `<包>/tests/`。

- **文档**：`docs/`（VitePress），与代码同仓。改文档后推 `v0.9`，
  `Deploy Docs` workflow 会构建并把产物推送到
  [kuiper-framework.github.io](https://github.com/kuiper-framework/kuiper-framework.github.io)，
  由 Pages 的分支模式发布到 https://kuiper-framework.github.io/
- **文档中的源码链接**统一指向本仓库的包路径：
  `https://github.com/kuiper-framework/kuiper/blob/v0.9/<包>/src/…`
- **PHPDoc 泛型尖括号**（`iterable<string, mixed>`）在正文里必须转义，
  否则 VitePress 的 Vue 编译器会把它当成 HTML 标签导致构建失败；
  API 文档由 `composer docs:api` 生成，生成器已统一转义
- `docs/reviews/`、`docs/ideas/`、`docs/superpowers/` 是内部归档，
  通过 `.vitepress/config.ts` 的 `srcExclude` 排除出构建


## 项目概述

Kuiper 是一个现代化的 PHP 微服务框架，类似 Spring Boot 的开发体验。框架基于 PSR 标准实现，大量使用 PHP 8 Attribute 进行配置。

**要求**: PHP 8.1+
**文档**: https://kuiper-framework.github.io/

## 常用开发命令

### 测试
```bash
# 运行所有测试
./vendor/bin/phpunit

# 运行单个测试文件
./vendor/bin/phpunit di/tests/ConfigurationTest.php

# 运行特定测试方法
./vendor/bin/phpunit --filter testMethodName <包>/tests/path/to/Test.php
```

### 代码质量
```bash
# 自动修复代码风格问题
./vendor/bin/php-cs-fixer fix

# 检查代码风格（不修改文件）
./vendor/bin/php-cs-fixer fix --dry-run --diff
```

## 项目架构

### 应用初始化流程

1. **应用创建** (`src/Application.php`)
   - `Application::create()` 自动检测项目路径
   - 加载配置文件：`src/config.php`
   - 构建依赖注入容器

2. **配置系统**
   - `src/config.php`: 应用配置（数据库、缓存、日志等）
   - `src/container.php`: 容器配置（组件扫描、配置类）
   - 支持环境变量替换：`ENV.APP_NAME`

3. **容器配置** (`src/container.php`)
   ```php
   return [
       'component_scan' => [
           'App\\attributes', // 扫描带 @Component 的类
       ],
       'configuration' => [
           AppConfiguration::class, // 加载 @Configuration 配置类
       ],
   ];
   ```

### 核心模块

#### 依赖注入 (`src/di/`)
- 基于 PHP-DI 容器
- `@Component`: 标记为组件类
- `@Configuration`: 配置类（包含 `@Bean` 方法）
- `@Bean`: 定义 Bean
- 组件扫描自动注册组件

#### Web 框架 (`src/web/`)
- 基于 Slim 4
- `@Controller`: 标记控制器类
- 路由属性：
  - `@GetMapping("/path")`
  - `@PostMapping("/path")`
  - `@PutMapping("/path")`
  - `@DeleteMapping("/path")`
  - `@RequestMapping(path="/path", methods={"GET", "POST"})`
- 中间件：`@CsrfToken`, `@PreAuthorize`, `@LoginOnly`
- 视图支持：PHP (`PhpView`) 和 Twig (`TwigView`)

#### RPC 框架 (`src/rpc/`)
- 客户端：`RpcClient` + 传输器 (`TransporterInterface`)
- 传输器类型：
  - `GuzzleHttpTransporter`: 基于 Guzzle HTTP
  - `SocketTcpTransporter`: TCP Socket
  - `SwooleTcpTransporter`: Swoole TCP
  - `SwooleCoroutineTcpTransporter`: Swoole 协程 TCP
- 连接池：`PooledTransporter`
- 中间件：`RetryMiddleware`, `CircuitBreakerMiddleware`
- 服务发现接口：`ServiceDiscoveryInterface`

#### 缓存系统 (`src/cache/`)
- PSR-6/PSR-16 缓存接口
- 缓存实现：
  - `RedisCache`: Redis 缓存
  - `ArrayCache`: 内存缓存
  - `SwooleTableCache`: Swoole Table 缓存
- `ChainCache`: 链式缓存（多级缓存）

#### 反射系统 (`src/reflection/`)
- `ReflectionType`: PHP 类型解析
- `PhpstanTypeParser`: 解析 Phpstan 类型注解
- `ReflectionDocBlockFactory`: 解析 PHPDoc 注解

#### 日志系统 (`src/logger/`)
- 基于 Monolog
- 配置文件：`application.logging`
- 日志路径：`application.logging.path` (默认 `logs/`)

#### Swoole 支持 (`src/swoole/`)
- `ConnectionPool`: 连接池管理
- `Coroutine`: 协程支持
- 连接代理生成器

## 代码风格

### PHP 版本
- 使用 PHP 8.1+ 特性
- 所有文件必须包含 `declare(strict_types=1);`

### 编码标准
- 遵循 Symfony 编码标准
- 使用 PHP-CS-Fixer 进行格式化
- 配置文件：`.php-cs-fixer.dist.php`
- 短数组语法：`[]` 而非 `array()`
- 严格类型声明：所有方法参数和返回值类型

### 属性使用
框架大量使用 PHP 8 Attribute（注解），而非 DocBlock 注解：
- 优先使用 `#[Attribute]` 语法
- 命名空间：`kuiper\di\attribute`, `kuiper\web\attribute`, 等

### 测试
- 测试类继承 `kuiper\TestCase`
- 测试文件命名：`*Test.php`
- 测试目录：`tests/`

## 组件扫描缓存配置

框架支持通过环境变量配置组件扫描缓存，提升启动性能：

### 环境变量

| 环境变量 | 默认值 | 说明 |
|---------|--------|------|
| `COMPONENT_SCAN_CACHE_ENABLED` | `"true"` | 是否启用组件扫描缓存 |
| `COMPONENT_SCAN_CACHE_TYPE` | `"ephemeral"` | 缓存类型：`ephemeral`（内存）或 `file`（文件） |
| `COMPONENT_SCAN_CACHE_DIR` | `sys_get_temp_dir()/kuiper-component-scan` | 文件缓存目录 |

### 配置示例

```bash
# 开发环境：禁用缓存
export COMPONENT_SCAN_CACHE_ENABLED=false

# 生产环境：使用文件缓存
export COMPONENT_SCAN_CACHE_ENABLED=true
export COMPONENT_SCAN_CACHE_TYPE=file
export COMPONENT_SCAN_CACHE_DIR=/var/cache/kuiper/component-scan
```

### 程序化配置

如需手动配置缓存，可在 `container.php` 中：

```php
$builder->setComponentScanCache($customCache);
```

## 重要文件路径

```
src/
├── Application.php              # 应用入口
├── config.php                   # 应用配置（项目级）
├── container.php                # 容器配置（项目级）
├── di/                          # 依赖注入
│   ├── ContainerBuilder.php     # 容器构建器
│   └── attribute/               # DI 相关属性
├── web/                         # Web 框架
│   ├── WebConfiguration.php     # Web 配置类
│   ├── attribute/               # Web 相关属性
│   ├── controller/              # 控制器基类
│   └── middleware/              # 中间件
├── rpc/                         # RPC 框架
│   ├── client/                  # RPC 客户端
│   ├── server/                  # RPC 服务端
│   ├── transporter/             # 传输器
│   └── middleware/              # RPC 中间件
├── cache/                       # 缓存系统
├── logger/                      # 日志系统
├── reflection/                  # 反射和类型解析
├── serializer/                  # 序列化
└── swoole/                      # Swoole 支持
```

## 环境变量

- `APP_ENV`: 应用环境（默认：dev）
- `APP_NAME`: 应用名称（默认：app）
- `APP_CONFIG_FILE`: 配置文件路径（默认：src/config.php）
- `APP_CONTAINER_CONFIG`: 容器配置文件路径（默认：src/container.php）
- `LOGGING_PATH`: 日志目录（默认：{basePath}/logs）
- `SYMFONY_DOTENV_PATH`: .env 文件路径（用于项目路径检测）

## 配置示例

### 创建配置类
```php
use kuiper\di\attribute\Configuration;
use kuiper\di\attribute\Bean;

#[Configuration]
class AppConfiguration
{
    #[Bean]
    public function myService(): MyService
    {
        return new MyService();
    }
}
```

### 创建 Web 控制器
```php
use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;

#[Controller]  // 已继承 Component，只需使用这一个
class UserController
{
    #[GetMapping("/users")]
    public function list(): array
    {
        return ['users' => []];
    }
}
```

### 创建 RPC 客户端
```php
use kuiper\rpc\client\RpcClient;
use kuiper\rpc\transporter\GuzzleHttpTransporter;

$transporter = new GuzzleHttpTransporter('http://service-endpoint');
$client = new RpcClient($transporter, $responseFactory);
```

## 本地规则

项目遵循 Claude Code 本地规则，位于 `~/.claude/rules/` 目录：

- `common/` - 通用的编码规范、测试要求、性能优化等
- `documentation.md` - 文档编写规范

详细规则请参考对应目录下的 Markdown 文件。
