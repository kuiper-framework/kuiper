# 安装指南

本文指南将帮助您在 5 分钟内完成 Kuiper 框架的安装和配置。

## 系统要求

### PHP 版本

- **最低版本**: PHP 8.2
- **推荐版本**: PHP 8.2 或更高

::: tip 为什么需要 PHP 8.2+？
Kuiper 框架大量使用 PHP 8 的特性，包括：
- **属性（Attributes）**: 用于声明式配置，替代传统的注解
- **联合类型**: 提供更好的类型安全
- **构造器属性提升**: 简化代码编写
- **命名参数**: 提高代码可读性
:::

### 必需扩展

以下扩展在框架的 `composer.json` 中强制要求（`composer install` 时会自动检查）：

| 扩展名 | 用途 | 检查命令 |
|--------|------|----------|
| `json` | 配置文件解析 | `php -m \| grep json` |
| `pdo` | 数据库抽象层 | `php -m \| grep pdo` |

`pcntl` 与 `posix` 已下沉为可选：`pcntl` 主要用于 Swoole 多进程模式与信号处理，
`posix` 仅在文件缓存属主校验时使用（缺失时退回 `getmyuid()`），二者都不再是
`composer install` 的硬性前置条件。

### 可选扩展

| 扩展名 | 用途 | 适用场景 |
|--------|------|----------|
| `swoole` | Swoole 服务器模式与协程连接池（`SERVER_MODE=swoole` 必需） | 生产环境、高并发应用 |
| `pdo_mysql` 等具体驱动 | 对应数据库的连接驱动 | 使用 MySQL 时安装 `pdo_mysql` |
| `redis` | Redis 客户端（缓存 L3 驱动的 `redis` Bean 需要） | 启用 Redis 缓存时；未装扩展可用纯 PHP 的 predis/predis（仅 `RedisFactory::createConnection` 支持，`redis` Bean 不支持） |

## 通过 Composer 安装

### 创建新项目

Kuiper 目前没有官方项目骨架包，手动初始化：

```bash
# 创建项目目录
mkdir my-app && cd my-app

# 创建 composer.json（含运行时入口声明）
cat > composer.json <<'EOF'
{
    "require": {
        "php": "^8.2",
        "kuiper/runtime": "^0.9",
        "kuiper/web": "^0.9"
    },
    "autoload": {
        "psr-4": {
            "App\\": "src/"
        }
    },
    "extra": {
        "runtime": {
            "class": "kuiper\\runtime\\Runtime"
        }
    }
}
EOF

# 安装依赖
composer install
```

> Kuiper 是 monorepo，按组件独立发包（`kuiper/runtime`、`kuiper/web`、`kuiper/rpc` 等）。
> 子包自带各自的第三方依赖（如 `kuiper/web` 带入 slim/slim、`kuiper/logger` 带入 monolog/monolog），
> 只需按需引入子包。上例用 `kuiper/runtime`（运行时入口 + 容器/日志等基础设施）
> 加 `kuiper/web`（路由/控制器/中间件）组成一个最小 Web 应用。
> 也可以安装聚合根包 `kuiper/kuiper`（它 replace 了全部 16 个子包，装根包即得到完整框架）。
>
> 一个**可运行**的 Web 应用需要两样东西，二者都随上述声明自动到位：
>
> 1. `kuiper/runtime`——生成 `vendor/autoload_runtime.php` 运行时入口（应用引导层，
>    不装它 PHP 进程无法启动，`composer require kuiper/web` 单独装会缺该入口）；
>    `kuiper/web` 已把它列为 suggest，完整应用请显式 require；
> 2. PSR-17 实现——`kuiper/web` 已自带 `nyholm/psr7`（默认实现），
>    也可改用 slim/psr7 或 laminas/laminas-diactoros（设 `WEB_HTTP_FACTORY` 切换）。

完整的目录结构与配置文件说明见 [项目结构](/guide/project-structure.md)，
第一个应用见 [快速开始](/guide/getting-started.md)。

::: details Windows 用户注意事项
在 Windows 上，确保：
1. PHP 已添加到系统 PATH
2. Composer 已正确安装
3. 可选：安装 Git 以获得更好的依赖管理体验
:::

### 添加到现有项目

Kuiper 是 monorepo，每个组件都是独立包（当前版本系列为 0.9）。按需引入：

| 能力 | 包 |
|------|------|
| 运行时入口（autoload_runtime.php、容器、配置加载） | `kuiper/runtime` |
| 依赖注入容器 | `kuiper/di` |
| Web 框架（路由/控制器/中间件/视图） | `kuiper/web` |
| RPC（声明式客户端/服务端/TARS） | `kuiper/rpc` |
| 缓存（PSR-6/16、多级缓存） | `kuiper/cache` |
| 日志（PSR-3/Monolog） | `kuiper/logger` |
| 数据库 | `kuiper/db` |
| 序列化 | `kuiper/serializer` |
| 反射与 DocBlock 类型解析 | `kuiper/reflection` |
| Swoole 集成（协程连接池等） | `kuiper/swoole` |
| 可观测性（OpenTelemetry） | `kuiper/otel` |
| 弹性（熔断/重试） | `kuiper/resilience` |
| 事件 | `kuiper/event` |
| HTTP 客户端 | `kuiper/http-client` |
| 控制台命令 | `kuiper/console` |
| 通用工具（配置、数组、文本、枚举助手） | `kuiper/helper` |

```bash
# 最小 Web 应用（kuiper/web 自带 PSR-17 实现 nyholm/psr7，
# kuiper/runtime 提供 autoload_runtime.php 运行时入口）
composer require kuiper/runtime:^0.9 kuiper/web:^0.9

# 只需要容器能力
composer require kuiper/di:^0.9

# RPC 服务
composer require kuiper/runtime:^0.9 kuiper/rpc:^0.9
```

::: tip 组件依赖
子包会自动带上各自的硬依赖（`kuiper/web` → slim/slim + nyholm/psr7，`kuiper/logger` → monolog/monolog，
`kuiper/console` → symfony/console，`kuiper/otel` → open-telemetry/sdk 等）。
以下依赖**不会**随子包自动安装，需要时按需显式安装：

```bash
composer require guzzlehttp/guzzle   # HTTP 传输：kuiper/http-client 与 RPC 客户端
composer require twig/twig           # Twig 视图：kuiper/web
composer require slim/psr7           # 换用 slim/psr7 实现（默认已自带 nyholm/psr7，配 WEB_HTTP_FACTORY=slim）
composer require predis/predis       # Predis 连接：kuiper/cache 的 RedisFactory::createConnection
composer require cuyz/valinor        # valinor 序列化：kuiper/serializer（SERIALIZER_TYPE=valinor）
```
:::

### 手动安装

不支持绕过 Composer 手动复制框架文件：组件以独立包发布，手工复制会造成依赖缺失和
autoload 失效。请始终使用 `composer require` 引入所需的子包。

## 验证安装

### 方法一：使用命令行检查

```bash
# 检查 PHP 版本
php -v  # 应显示 PHP 8.2 或更高版本

# 检查必需扩展
php -m | grep -E 'json|pdo'

# 检查 Composer
composer --version
```

### 方法二：创建测试文件

在项目根目录创建 `test.php`，构建一次容器验证装配链路：

```php
<?php
declare(strict_types=1);

use kuiper\runtime\Runtime;

require __DIR__ . '/vendor/autoload.php';

try {
    $runtime = new Runtime(['project_dir' => __DIR__]);
    $container = $runtime->buildContainer();
    echo "✓ Kuiper Framework 安装成功！\n";
    echo "✓ 依赖注入容器正常运行\n";
} catch (Throwable $e) {
    echo "✗ 安装验证失败: " . $e->getMessage() . "\n";
    exit(1);
}
```

运行测试：

```bash
php test.php
```

预期输出：

```
✓ Kuiper Framework 安装成功！
✓ 依赖注入容器正常运行
```

## 开发环境设置

### 推荐的开发工具

| 工具 | 用途 | 推荐配置 |
|------|------|----------|
| **PHPStorm** | 全功能 PHP IDE | 启用 PHP 8.2+ 支持，安装 Symfony 插件 |
| **VS Code** | 轻量级编辑器 | 安装 PHP Intelephense、PHP DocBlocker 扩展 |
| **Xdebug** | 调试工具 | 配置远程调试或步进调试 |

### 配置开发环境

#### 1. 启用错误显示

在开发环境下，建议启用详细的错误报告：

```php
// 在 public/index.php 或入口文件中
ini_set('display_errors', '1');
error_reporting(E_ALL);
```

#### 2. 配置自动加载

```bash
# 重新生成自动加载文件
composer dump-autoload

# 优化自动加载（生产环境）
composer dump-autoload --optimize
```

#### 3. 配置环境变量

创建 `.env` 文件：

```bash
# .env
APP_NAME=my-app
APP_ENV=dev
LOGGING_PATH=logs
```

> 项目没有 `.env` 也能启动：运行时对缺失的 `.env`（含 `dotenv_path`、
> `dotenv_extra_paths` 中不存在的文件）静默跳过加载，应用回落到各配置项默认值。
> 建议仍用 `.env` 管理环境变量；不需要时也可设 `disable_dotenv: true` 显式关闭。

#### 4. 启动开发服务器

```bash
# 使用 PHP 内置服务器（最后参数为运行时入口）
php -S localhost:8000 -t public vendor/autoload_runtime.php

# 访问应用
open http://localhost:8000
```

## 常见问题

### Composer 版本不兼容

**问题**: `composer require` 时出现版本冲突错误

**解决方案**:

```bash
# 更新 Composer 到最新版本
composer self-update

# 清除缓存
composer clear-cache

# 重新尝试安装（按项目所需子包）
composer require kuiper/runtime:^0.9 kuiper/web:^0.9
```

### PHP 扩展缺失

**问题**: 运行时提示缺少必需扩展

**解决方案**:

```bash
# Ubuntu/Debian（json 默认内置，无需单独安装）
sudo apt-get install php8.2-pcntl php8.2-redis php8.2-mysql

# CentOS/RHEL
sudo yum install php-pcntl php-redis php-mysqlnd

# macOS (Homebrew)
brew install php
brew tap shivammathur/php && brew install shivammathur/extensions/redis@8.2
```

### 权限问题

**问题**: 无法写入 `logs/` 或 `cache/` 目录

**解决方案**:

```bash
# 设置正确的目录权限
chmod -R 755 logs cache
chown -R www-data:www-data logs cache  # Linux

# 或者在开发环境
chmod -R 777 logs cache  # 不推荐用于生产环境
```

### Windows 特定问题

**问题**: 路径分隔符错误

**解决方案**:

```php
// 使用 DIRECTORY_SEPARATOR 常量
$logPath = __DIR__ . DIRECTORY_SEPARATOR . 'logs';

// 或使用正斜杠（PHP 会自动转换）
$logPath = __DIR__ . '/logs';
```

## 生产环境建议

### 性能优化

#### 1. 启用 OPcache

在 `php.ini` 中配置：

```ini
[opcache]
opcache.enable=1
opcache.memory_consumption=128
opcache.interned_strings_buffer=8
opcache.max_accelerated_files=10000
opcache.revalidate_freq=2
```

#### 2. 使用 Swoole 服务器

```bash
# 安装 Swoole 扩展
pecl install swoole

# 启动 Swoole 常驻进程（端口由 SWOOLE_PORT 控制，默认 8080）
SERVER_MODE=swoole php public/index.php
```

#### 3. 配置 Redis 缓存

```php
// src/config.php —— 注意必须放在 application 键下
return [
    'application' => [
        'cache' => [
            // 逗号分隔的驱动简写，等价于开启对应驱动的 CACHE_*_ENABLED
            'implementation' => 'memory,file,redis',
        ],
        // Redis 连接信息（缓存与框架其他组件共用）
        'redis' => [
            'host' => '127.0.0.1',
            'port' => 6379,
            'database' => 0,
        ],
    ],
];
```

### 安全配置

#### 1. 禁用错误显示

```php
// 生产环境必须禁用
ini_set('display_errors', '0');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
```

#### 2. 使用环境变量

```bash
# .env (不要提交到版本控制)
DB_PASSWORD=your_secure_password
API_SECRET_KEY=your_secret_key
```

#### 3. 定期更新依赖

```bash
# 检查可更新的包
composer outdated

# 更新依赖
composer update

# 审计安全漏洞
composer audit
```

## 下一步

安装完成后，您可以：

- [快速开始](/guide/getting-started.md) - 创建您的第一个应用
- [项目结构](/guide/project-structure.md) - 了解项目组织方式
- [核心概念](/concepts/dependency-injection.md) - 理解框架原理
