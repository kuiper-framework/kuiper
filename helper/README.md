# Kuiper Helper

Kuiper 框架的基础工具包：点路径配置容器（`Config`）、环境变量读取函数（`env()` / `env_bool()`）与数组（`Arrays`）、字符串（`Text`）、枚举（`EnumHelper`）工具类。不依赖框架其他包，可单独引入。

## 安装

```bash
composer require kuiper/helper
```

## 使用示例

```php
use kuiper\helper\Config;
use kuiper\helper\EnumHelper;
use function kuiper\helper\env;

$config = Config::create([
    'application' => [
        'database' => ['host' => 'localhost'],
    ],
]);

$config->get('application.database.host');   // 'localhost'
$config->get('application.cache.driver', 'array');  // 不存在时取默认值

env('APP_WORKERS', 4);                       // $_ENV → $_SERVER → getenv()，未设置返回默认值

enum Status: string
{
    case Active = 'active';
}
EnumHelper::tryFrom(Status::class, 'active');  // Status::Active
```

## 文档

[工具模块](https://kuiper-framework.github.io/modules/helper/)
