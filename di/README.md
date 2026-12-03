# Kuiper Di

基于 [PHP-DI](https://php-di.org/) 的依赖注入组件：用 PHP 8 Attribute 声明式定义组件（`#[Component]` / `#[Service]` / `#[Configuration]` / `#[Bean]`），配合组件扫描自动注册到容器。

## 安装

```bash
composer require kuiper/di
```

## 使用示例

```php
use kuiper\di\attribute\Service;

#[Service]
class UserService
{
    public function createUser(string $name): User
    {
        return new User($name);
    }
}
```

配置类中用 `#[Bean]` 方法定义复杂对象：

```php
use kuiper\di\attribute\Configuration;
use kuiper\di\attribute\Bean;

#[Configuration]
class AppConfiguration
{
    #[Bean]
    public function databaseConnection(): Connection
    {
        return new Connection('localhost', 3306);
    }
}
```

## 文档

[依赖注入模块](https://kuiper-framework.github.io/modules/di/)
