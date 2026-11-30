# 安装指南

本文指南将帮助您在 5 分钟内完成 Kuiper 框架的安装和配置。

## 系统要求

### PHP 版本

- **最低版本**: PHP 8.1
- **推荐版本**: PHP 8.2 或更高

::: tip 为什么需要 PHP 8.1+？
Kuiper 框架大量使用 PHP 8 的特性，包括：
- **属性（Attributes）**: 用于声明式配置，替代传统的注解
- **联合类型**: 提供更好的类型安全
- **构造器属性提升**: 简化代码编写
- **命名参数**: 提高代码可读性
:::

### 必需扩展

| 扩展名 | 用途 | 检查命令 |
|--------|------|----------|
| `json` | 配置文件解析 | `php -m \| grep json` |
| `mbstring` | 字符串处理 | `php -m \| grep mbstring` |
| `reflection` | 依赖注入容器 | `php -m \| grep reflection` |

### 可选扩展

| 扩展名 | 用途 | 适用场景 |
|--------|------|----------|
| `swoole` | 高性能服务器和协程支持 | 生产环境、高并发应用 |
| `redis` | Redis 缓存支持 | 需要使用 Redis 缓存时 |
| `pdo_*` | 数据库连接 | 需要数据库操作时 |

## 通过 Composer 安装

### 创建新项目

使用 Composer 创建全新的 Kuiper 应用：

```bash
# 创建项目
composer create-project kuiper/app my-app

# 进入项目目录
cd my-app

# 安装依赖
composer install
```

::: details Windows 用户注意事项
在 Windows 上，确保：
1. PHP 已添加到系统 PATH
2. Composer 已正确安装
3. 可选：安装 Git 以获得更好的依赖管理体验
:::

### 添加到现有项目

如果您已有项目，可以将 Kuiper 作为依赖添加：

```bash
# 使用最新稳定版
composer require kuiper/kuiper

# 或指定版本
composer require kuiper/kuiper:^1.0
```

### 手动安装（不推荐）

如果无法使用 Composer，可以手动下载框架文件：

```bash
# 下载框架
git clone https://github.com/kuiper-framework/kuiper.git

# 安装依赖
cd kuiper
composer install

# 将框架文件复制到项目的 vendor 目录
cp -r . /path/to/your-project/vendor/kuiper/kuiper
```

::: warning 手动安装的风险
手动安装可能导致依赖冲突和更新困难。强烈建议使用 Composer 进行管理。
:::

## 验证安装

### 方法一：使用命令行检查

```bash
# 检查 PHP 版本
php -v  # 应显示 PHP 8.1 或更高版本

# 检查必需扩展
php -m | grep -E 'json|mbstring|reflection'

# 检查 Composer
composer --version
```

### 方法二：创建测试文件

在项目根目录创建 `test.php`：

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use kuiper\di\ContainerBuilder;

try {
    $container = ContainerBuilder::build();
    echo "✓ Kuiper Framework 安装成功！\n";
    echo "✓ 依赖注入容器正常运行\n";
} catch (Exception $e) {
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
| **PHPStorm** | 全功能 PHP IDE | 启用 PHP 8.1+ 支持，安装 Symfony 插件 |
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
APP_ENV=development
APP_DEBUG=true
LOGGING_PATH=logs
```

#### 4. 启动开发服务器

```bash
# 使用 PHP 内置服务器
php -S localhost:8000 -t public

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

# 重新尝试安装
composer require kuiper/kuiper
```

### PHP 扩展缺失

**问题**: 运行时提示缺少必需扩展

**解决方案**:

```bash
# Ubuntu/Debian
sudo apt-get install php8.2-json php8.2-mbstring

# CentOS/RHEL
sudo yum install php-json php-mbstring

# macOS (Homebrew)
brew install php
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

# 启动 Swoole 服务器
php bin/swoole-server.php
```

#### 3. 配置 Redis 缓存

```php
// config.php
return [
    'cache' => [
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
