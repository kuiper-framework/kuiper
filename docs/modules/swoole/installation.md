# Swoole 安装和配置

本指南介绍如何安装和配置 Swoole 扩展，以及 Kuiper 框架中的 Swoole 集成配置。

## Swoole 简介

Swoole 是一个 PHP 的异步、并行、高性能网络通信引擎，使用纯 C 语言编写。它为 PHP 提供了：

- **协程 (Coroutine)**: 轻量级线程，单进程可创建数万个协程
- **异步 I/O**: 异步 TCP/UDP、HTTP、WebSocket 客户端/服务器
- **连接池**: 数据库连接池、Redis 连接池等
- **进程管理**: 多进程管理、进程间通信
- **定时器**: 高精度毫秒级定时器

## 环境要求

### 系统要求

- **操作系统**: Linux、macOS、Windows (WSL)
- **PHP 版本**: PHP 7.4+ 或 PHP 8.0+
- **Swoole 版本**: Swoole 5.0+ (推荐) 或 4.x
- **依赖库**:
  - Linux: glibc-2.17+, pthread
  - macOS: Xcode Command Line Tools
  - 编译工具: gcc/clang, make, autoconf

### 检查 PHP 版本

```bash
# 检查 PHP 版本
php -v

# 检查 PHP 配置
php --ini

# 检查已安装的扩展
php -m
```

## 安装 Swoole

### 方法 1: 通过 PECL 安装 (推荐)

PECL (PHP Extension Community Library) 是安装 PHP 扩展的最简单方法。

#### 安装 PECL

```bash
# Ubuntu/Debian
sudo apt-get update
sudo apt-get install php-pear php-dev

# CentOS/RHEL
sudo yum install php-pear php-devel

# macOS
brew install php
```

#### 安装 Swoole

```bash
# 安装最新稳定版
sudo pecl install swoole

# 安装特定版本
sudo pecl install swoole-5.0.0

# 安装开发版（不推荐生产环境）
sudo pecl install swoole-beta
```

### 方法 2: 从源码编译安装

如果 PECL 安装失败，或需要自定义编译选项，可以从源码编译。

#### 下载源码

```bash
# 下载最新稳定版
wget https://github.com/swoole/swoole-src/archive/v5.0.0.tar.gz
tar -xzvf v5.0.0.tar.gz
cd swoole-src-5.0.0

# 或使用 git
git clone https://github.com/swoole/swoole-src.git
cd swoole-src
git checkout v5.0.0
```

#### 编译安装

```bash
# 准备编译环境
phpize

# 配置编译选项
./configure \
    --enable-swoole-curl \
    --enable-swoole-pgsql \
    --enable-sockets \
    --enable-openssl

# 编译
make -j$(nproc)

# 安装
sudo make install
```

#### 编译选项说明

```bash
--enable-swoole-curl      # 启用协程 curl 支持
--enable-swoole-pgsql     # 启用 PostgreSQL 协程客户端
--enable-sockets          # 启用 sockets 支持
--enable-openssl          # 启用 SSL/TLS 支持
--enable-swoole-thread    # 启用多线程支持
--enable-debug            # 启用调试模式（仅开发环境）
```

### 方法 3: 使用包管理器

#### Ubuntu/Debian

```bash
# 添加 PPA 源
sudo add-apt-repository ppa:ondrej/php
sudo apt-get update

# 安装 Swoole
sudo apt-get install php-swoole
```

#### CentOS/RHEL

```bash
# 安装 EPEL 源
sudo yum install epel-release

# 安装 Swoole
sudo yum install php-swoole
```

#### macOS

```bash
# 使用 Homebrew
brew install php
brew install swoole
```

## 配置 PHP

### 启用 Swoole 扩展

#### 编辑 php.ini

找到 php.ini 文件位置：

```bash
php --ini
```

在 php.ini 中添加：

```ini
; Swoole 扩展
extension=swoole.so

; 或者使用绝对路径
; extension=/usr/lib/php/20210902/swoole.so
```

#### 创建 swoole.ini (推荐)

在 PHP 配置目录中创建 `swoole.ini`：

```bash
# Ubuntu/Debian
sudo nano /etc/php/8.1/mods-available/swoole.ini

# 添加内容
extension=swoole.so

# 启用扩展
sudo phpenmod swoole
```

### 配置 Swoole 选项

在 php.ini 或 swoole.ini 中添加：

```ini
[swoole]
; 协程钩子标志
swoole.enable_coroutine=On

; 协程钩子选项
swoole.enable_preemptive_scheduler=Off

; 日志级别 (0=DEBUG, 1=TRACE, 2=INFO, 3=NOTICE, 4=WARNING, 5=ERROR)
swoole.log_level=SWOOLE_LOG_INFO

; 日志输出文件
swoole.log_file=/var/log/swoole.log

; 显示详细错误信息
swoole.display_errors=On
```

## 验证安装

### 检查 Swoole 是否加载

```bash
# 检查扩展列表
php -m | grep swoole

# 查看扩展信息
php --ri swoole

# 运行 PHP 代码检查
php -r "echo swoole_version();"
```

### 运行测试脚本

创建测试文件 `test_swoole.php`：

```php
<?php

declare(strict_types=1);

use kuiper\swoole\SwooleHelper;
use kuiper\swoole\coroutine\Coroutine;

// 检查 Swoole 扩展
if (!SwooleHelper::isEnabled()) {
    echo "Swoole 扩展未安装\n";
    exit(1);
}

echo "Swoole 版本: " . swoole_version() . "\n";
echo "Swoole 扩展已安装\n";

// 测试协程
\Swoole\Coroutine\run(function () {
    echo "协程 ID: " . Coroutine::getCoroutineId() . "\n";
    echo "协程环境检测: " . (Coroutine::isEnabled() ? 'OK' : 'FAIL') . "\n";

    // 测试延迟执行
    Coroutine::defer(function () {
        echo "延迟执行成功\n";
    });
});

echo "测试完成\n";
```

运行测试：

```bash
php test_swoole.php
```

## SwooleHelper

`SwooleHelper` 提供了便捷的 Swoole 扩展检测功能。

### 基本使用

```php
<?php

declare(strict_types=1);

use kuiper\swoole\SwooleHelper;

// 检查 Swoole 是否可用
if (SwooleHelper::isEnabled()) {
    echo "Swoole 可用\n";
} else {
    echo "Swoole 不可用\n";
}

// 要求 Swoole 必须可用，否则抛出异常
try {
    SwooleHelper::requireSwoole();
    echo "Swoole 检查通过\n";
} catch (\RuntimeException $e) {
    echo "错误: " . $e->getMessage() . "\n";
}
```

### 在应用中使用

```php
<?php

declare(strict_types=1);

use kuiper\swoole\SwooleHelper;
use kuiper\swoole\coroutine\Coroutine;

class Application
{
    public function run(): void
    {
        // 检查 Swoole 可用性
        if (!SwooleHelper::isEnabled()) {
            $this->runInFpmMode();
        } else {
            $this->runInSwooleMode();
        }
    }

    private function runInFpmMode(): void
    {
        echo "运行在传统 PHP-FPM 模式\n";
        // 传统模式的逻辑
    }

    private function runInSwooleMode(): void
    {
        echo "运行在 Swoole 模式\n";
        // Swoole 模式的逻辑
    }
}
```

## 常见问题

### 1. 编译错误: 'pcre2.h' file not found

**问题**: 编译时找不到 PCRE2 头文件。

**解决方案**:

```bash
# Ubuntu/Debian
sudo apt-get install libpcre3-dev

# CentOS/RHEL
sudo yum install pcre-devel

# macOS
brew install pcre
```

### 2. 运行时错误: Class 'Swoole\Coroutine' not found

**问题**: Swoole 扩展未正确加载。

**解决方案**:

1. 检查扩展是否安装:

```bash
php -m | grep swoole
```

2. 检查 php.ini 配置:

```bash
php --ini
cat /etc/php/8.1/mods-available/swoole.ini
```

3. 重启 PHP-FPM:

```bash
sudo systemctl restart php-fpm
```

### 3. 协程不生效

**问题**: 协程功能不工作。

**解决方案**:

1. 检查 PHP 版本 (需要 7.4+):

```bash
php -v
```

2. 检查 Swoole 版本 (需要 4.0+):

```bash
php -r "echo swoole_version();"
```

3. 确保在协程环境中运行:

```php
\Swoole\Coroutine\run(function () {
    // 在协程中执行代码
});
```

### 4. SSL/TLS 错误

**问题**: HTTPS 请求失败。

**解决方案**:

1. 重新编译 Swoole，启用 OpenSSL:

```bash
./configure --enable-openssl
make && sudo make install
```

2. 安装 OpenSSL 库:

```bash
# Ubuntu/Debian
sudo apt-get install libssl-dev

# CentOS/RHEL
sudo yum install openssl-devel
```

### 5. 内存泄漏

**问题**: 长时间运行后内存占用增加。

**解决方案**:

1. 启用协程内存跟踪:

```bash
swoole.enable_coroutine=On
swoole.enable_preemptive_scheduler=On
```

2. 定期重启 Worker 进程:

```php
$server->set([
    'max_request' => 10000,  // 处理 10000 个请求后重启
]);
```

3. 使用连接池避免频繁创建连接:

```php
$pool = new DefaultConnectionPool(
    'my-pool',
    $factory,
    new PoolConfig(['max_connections' => 10])
);
```

## 性能优化

### 协程配置

```ini
; 启用所有协程钩子
swoole.enable_coroutine=On

; 启用抢占式调度器
swoole.enable_preemptive_scheduler=On

; 协程栈大小 (默认: 8192)
swoole.coroutine_stack_size=8192
```

### 服务器配置

```php
$server->set([
    'worker_num' => swoole_cpu_num() * 2,  // Worker 进程数
    'max_request' => 10000,                 // 最大请求数
    'reload_async' => true,                 // 异步重启
]);
```

### 连接池配置

```php
$config = new PoolConfig([
    'min_connections' => 5,    // 最小连接数
    'max_connections' => 20,   // 最大连接数
    'connect_timeout' => 5.0,  // 连接超时
    'wait_timeout' => 3.0,     // 等待超时
    'heartbeat' => 60,         // 心跳间隔
]);
```

## 生产环境建议

### 1. 系统配置

```bash
# 增加文件描述符限制
sudo ulimit -n 65535

# 增加端口范围
echo "10000 65000" | sudo tee /proc/sys/net/ipv4/ip_local_port_range

# 禁用 swap
sudo swapoff -a
```

### 2. PHP 配置

```ini
; 增加内存限制
memory_limit=512M

; 禁用函数安全检查（Swoole 不需要）
disable_functions=

; 启用 OPcache
opcache.enable=1
opcache.enable_cli=1
```

### 3. Swoole 配置

```php
$server->set([
    'worker_num' => 4,
    'task_worker_num' => 2,
    'max_request' => 10000,
    'daemonize' => false,  // 生产环境使用 systemd 管理
    'log_file' => '/var/log/swoole.log',
    'log_level' => SWOOLE_LOG_INFO,
]);
```

### 4. 日志管理

```bash
# 创建日志目录
sudo mkdir -p /var/log/swoole
sudo chown www-data:www-data /var/log/swoole

# 配置 logrotate
sudo nano /etc/logrotate.d/swoole
```

`/etc/logrotate.d/swoole` 内容:

```text
/var/log/swoole/*.log {
    daily
    rotate 30
    compress
    delaycompress
    notifempty
    create 0640 www-data www-data
    sharedscripts
    postrotate
        /bin/kill -SIGUSR1 `cat /var/run/swoole.pid 2>/dev/null` 2>/dev/null || true
    endscript
}
```

## 升级 Swoole

### 通过 PECL 升级

```bash
# 卸载旧版本
sudo pecl uninstall swoole

# 安装新版本
sudo pecl install swoole

# 重启 PHP-FPM
sudo systemctl restart php-fpm
```

### 从源码升级

```bash
# 停止 Swoole 服务
sudo systemctl stop swoole

# 备份旧版本
sudo mv /usr/lib/php/swoole.so /usr/lib/php/swoole.so.bak

# 编译安装新版本
cd swoole-src
phpize
./configure
make && sudo make install

# 重启服务
sudo systemctl start swoole
```

## 更多资源

- [Swoole 官方文档](https://www.swoole.com/docs/)
- [Swoole 安装指南](https://wiki.swoole.com/#/environment)
- [Swoole 编译选项](https://github.com/swoole/swoole-src/wiki/install)
- [Kuiper 框架文档](https://kuiper-framework.github.io/)
