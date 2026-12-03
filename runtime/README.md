# Kuiper Runtime

Kuiper 应用的启动入口，基于 [Symfony Runtime](https://symfony.com/doc/current/components/runtime.html) 扩展：加载配置与 `.env`、构建 DI 容器、自动装配框架模块，并按运行环境选择 runner——普通 PHP SAPI、Swoole HTTP 服务器或 FrankenPHP worker。

## 安装

```bash
composer require kuiper/runtime
```

## 使用示例

入口是一个返回闭包的 PHP 文件。闭包接收 DI 容器，返回应用对象——返回 `RequestHandlerInterface` 即为 HTTP 服务，返回 Symfony Console 应用则走命令行：

```php
<?php

declare(strict_types=1);

// public/index.php
use kuiper\runtime\MappedRequestHandler;
use Psr\Container\ContainerInterface;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return function (ContainerInterface $container): MappedRequestHandler {
    return $container->get(MappedRequestHandler::class);
};
```

```bash
# PHP 内置服务器（开发）
php -S localhost:8000 -t public vendor/autoload_runtime.php

# Swoole HTTP 服务器（生产，需 ext-swoole）
SERVER_MODE=swoole php public/index.php
```

## 文档

[运行时模块](https://kuiper-framework.github.io/modules/runtime/)
