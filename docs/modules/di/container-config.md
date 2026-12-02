# 容器配置

## 概述

容器配置是 Kuiper DI 模块的核心，它定义了如何构建和配置依赖注入容器。本节详细介绍容器配置的各种选项和最佳实践。

## ContainerBuilder

`ContainerBuilder` 是构建 DI 容器的主要入口点，提供了链式调用接口来配置容器。

### 基本使用

```php
use kuiper\di\ContainerBuilder;
use Composer\Autoload\ClassLoader;
use kuiper\helper\ConfigInterface;

// 创建容器构建器
$builder = new ContainerBuilder(
    $classLoader,  // Composer ClassLoader 实例
    $config        // 配置对象
);

// 配置容器
$builder->useAutowiring(true)
        ->useAttributes(true)
        ->componentScan(['App\\']);

// 构建容器
$container = $builder->build();
```

## 配置选项

### 自动装配 (Autowiring)

自动装配是 PHP-DI 的核心特性，可以根据类型提示自动解析依赖。

```php
// 启用自动装配（默认启用）
$builder->useAutowiring(true);

// 禁用自动装配
$builder->useAutowiring(false);
```

**建议**：保持自动装配启用，以减少配置工作量。

::: warning 两个开关不是独立的
`ContainerBuilder::build()` 中属性分支优先：`useAttributes(true)`（默认值）时直接
使用 `AttributeBasedAutowiring`，此时 `useAutowiring(false)` **不会生效**。
只有 `useAttributes(false)` 且 `useAutowiring(true)` 时才会回退到
`ReflectionBasedAutowiring`；两个开关都关掉则容器没有任何自动装配来源。
:::

### 属性支持 (Attributes)

控制是否使用 PHP 8 Attribute 进行依赖注入配置。

```php
// 启用属性支持
$builder->useAttributes(true);

// 禁用属性支持（回退到反射）
$builder->useAttributes(false);
```

**注意**：禁用属性支持后，将无法使用 `#[Inject]` 等属性进行依赖注入。

### 代理文件缓存

在 PHP 8.4 以下的版本中，可以将代理类写入文件以提高性能。

```php
// 开发环境：不写入代理文件（默认值）
$builder->writeProxiesToFile(false);

// 生产环境（PHP < 8.4）：写入代理文件
$builder->writeProxiesToFile(true, 'tmp/proxies');
```

::: warning PHP >= 8.4 不能写代理文件
PHP 8.4 起 PHP-DI 改用**原生惰性代理**（`DI\Proxy\NativeProxyFactory`），
代理对象永远不落盘。Kuiper 的 `ContainerBuilder::writeProxiesToFile(true, $dir)`
在 PHP >= 8.4 上会**直接抛出 `InvalidArgumentException`**
（见 `di/src/ContainerBuilder.php`）。

因此在 PHP 8.4+ 上请保持 `writeProxiesToFile(false)`（默认值）或干脆不调用该方法；
需要生产环境优化时可改为预热容器、缓存配置等其它手段。
:::

**性能影响**：
- 开发环境：`false` - 代理类在内存中生成，便于调试
- 生产环境（PHP < 8.4）：`true` - 代理类写入磁盘，提高启动速度
- PHP >= 8.4：不支持写盘，只能用 `false`

### 容器包装

如果 PHP-DI 容器被另一个容器包装，可以设置包装容器。

```php
$builder->wrapContainer($otherContainer);
```

**使用场景**：当需要与其他容器集成时使用。

## 组件扫描

组件扫描是自动发现和注册组件的关键功能。

### 配置命名空间扫描

```php
// 扫描单个命名空间
$builder->componentScan(['App\\']);

// 扫描多个命名空间
$builder->componentScan([
    'App\\services',
    'App\\repositories',
    'App\\controllers'
]);
```

### 排除命名空间

```php
// 排除测试命名空间
$builder->componentScanExclude('App\\tests');

// 排除多个命名空间
$builder->componentScanExclude('App\\tests');
$builder->componentScanExclude('App\\fixtures');
```

**使用场景**：避免扫描测试类、fixtures 等不需要的组件。

::: tip 只能在代码里排除
`componentScanExclude()` 只能编程式调用——`src/container.php` 里没有对应配置键
（Runtime 只识别 `configuration` 与 `component_scan`），详见下文「配置文件结构」。
:::

## 添加定义

### 通过数组添加定义

```php
$builder->addDefinitions([
    UserService::class => DI\create(UserService::class)
        ->constructor(DI\get('logger')),

    'logger' => DI\create(MonologLogger::class)
        ->constructor('app'),
]);
```

### 通过文件添加定义

```php
// 从 PHP 文件加载定义
$builder->addDefinitions('config/di-definitions.php');
```

`config/di-definitions.php` 示例：

```php
use DI\get;
use DI\create;

return [
    UserService::class => create(UserService::class)
        ->constructor(get('logger')),

    'logger' => create(MonologLogger::class)
        ->constructor('app'),
];
```

### 通过 DefinitionSource 添加

```php
use DI\Definition\Source\DefinitionArray;

$source = new DefinitionArray([
    UserService::class => DI\create(UserService::class),
]);

$builder->addDefinitions($source);
```

## 添加配置类

配置类是包含 `#[Bean]` 方法的特殊组件类。

### 基本配置类

```php

#[Configuration]
class DatabaseConfiguration
{
    #[Bean]
    public function connection(): Connection
    {
        return new Connection('localhost', 3306);
    }
}
```

### 添加配置类到容器

```php
// 直接添加配置类实例
$builder->addConfiguration(new DatabaseConfiguration());

// 添加多个配置类
$builder->addConfiguration(new DatabaseConfiguration());
$builder->addConfiguration(new CacheConfiguration());
```

## 配置文件结构

### container.php

`src/container.php` 是容器配置的主要文件：

```php
return [
    // 组件扫描配置
    'component_scan' => [
        'App\\attributes',
        'App\\services',
    ],

    // 配置类列表
    'configuration' => [
        AppConfiguration::class,
        DatabaseConfiguration::class,
    ],
];
```

::: warning Runtime 只识别 `configuration` 与 `component_scan` 两个键
`runtime/src/Runtime.php` 读取 `src/container.php` 时**只识别** `configuration`
与 `component_scan` 两个键。其它键（包括 `component_scan_exclude`）会被**静默忽略**——
既不报错也不生效，测试替身类、fixtures 等仍会被扫描进容器。

需要排除命名空间时，请在创建 `ContainerBuilder` 之后调用
`componentScanExclude()`（见下文「排除命名空间」），或在不使用 Runtime 的场景下
自行读取配置文件并转成 `ContainerBuilder` 调用。
:::

### 配置文件使用

```php
use kuiper\di\ContainerBuilder;

// 加载配置文件
$containerConfig = require 'src/container.php';

// 应用配置（只有这两个键会被 Runtime 读取）
$builder = new ContainerBuilder($classLoader, $config);

if (isset($containerConfig['component_scan'])) {
    $builder->componentScan($containerConfig['component_scan']);
}

if (isset($containerConfig['configuration'])) {
    foreach ($containerConfig['configuration'] as $configClass) {
        $builder->addConfiguration(new $configClass());
    }
}

// 排除命名空间不在配置文件里配置，只能编程式调用
$builder->componentScanExclude('App\\tests');
```

## Bean 感知注入

Kuiper 支持自定义 Bean 感知注入策略。

```php
use kuiper\di\BeanAwareInjection;
use Psr\Log\LoggerAwareInterface;

$injection = BeanAwareInjection::create(LoggerAwareInterface::class);

$builder->addBeanAwareInjection($injection);
```

**使用场景**：当需要根据类型自动注入特定 Bean 时使用。

**说明**：`BeanAwareInjection::create()` 方法会自动分析接口的 setter 方法和参数类型，创建相应的注入定义。例如对于 `LoggerAwareInterface::setLogger(LoggerInterface $logger)`，它会自动注入名为 `LoggerInterface` 的 Bean。

## 环境特定配置

### 开发环境

```php
$builder = new ContainerBuilder($classLoader, $config);
$builder->useAutowiring(true)
        ->useAttributes(true)
        ->writeProxiesToFile(false);  // 开发环境不缓存代理
```

### 生产环境

```php
$builder = new ContainerBuilder($classLoader, $config);
$builder->useAutowiring(true)
        ->useAttributes(true);

if (\PHP_VERSION_ID < 80400) {
    // 仅 PHP < 8.4 支持把代理类写到磁盘；PHP >= 8.4 调用会抛 InvalidArgumentException
    $builder->writeProxiesToFile(true, 'tmp/proxies');
}
```

::: warning PHP >= 8.4 请勿调用 `writeProxiesToFile(true, ...)`
PHP 8.4 起代理使用原生惰性加载，永不落盘，调用 `writeProxiesToFile(true, $dir)`
会抛 `InvalidArgumentException`。详见上文「代理文件缓存」。
:::

## 配置最佳实践

### 1. 按功能组织配置类

```php
// 数据库配置
#[Configuration]
class DatabaseConfiguration
{
    #[Bean]
    public function connection(): Connection { /* ... */ }
}

// 缓存配置
#[Configuration]
class CacheConfiguration
{
    #[Bean]
    public function cache(): CacheInterface { /* ... */ }
}
```

### 2. 使用接口而非实现

```php
#[Bean]
public function cache(): CacheInterface  // 接口类型
{
    return new RedisCache('redis://localhost');
}
```

### 3. 命名空间清晰分离

```php
$builder->componentScan([
    'App\\Service',      // 服务层
    'App\\Repository',   // 数据访问层
    'App\\Controller',   // 控制器层
]);
```

### 4. 排除不需要扫描的命名空间

```php
// componentScanExclude() 每次只接受单个命名空间（签名：string $namespace），链式调用
$builder
    ->componentScanExclude('App\\Tests')     // 测试类
    ->componentScanExclude('App\\Fixtures')  // 测试数据
    ->componentScanExclude('App\\Entity');   // 实体类
```

## 配置验证

### 检查配置是否正确

```php
try {
    $container = $builder->build();

    // 验证关键服务可用
    $userService = $container->get(UserService::class);
    echo "Container configured successfully\n";

} catch (\Exception $e) {
    echo "Container configuration failed: " . $e->getMessage() . "\n";
}
```

### 常见配置错误

1. **循环依赖**：配置类之间存在循环依赖
2. **类不存在**：引用的类不存在或命名空间错误
3. **接口无实现**：接口类型没有对应的实现
4. **参数缺失**：构造函数参数无法自动解析

## 高级配置

### 自定义容器类

```php
use DI\Container;

class CustomContainer extends Container
{
    // 自定义实现
}

$builder = new ContainerBuilder($classLoader, $config, CustomContainer::class);
```

### 多定义源优先级

```php
// 添加顺序决定优先级（后添加的优先级更高）
$builder->addDefinitions('config/base-definitions.php');
$builder->addDefinitions('config/override-definitions.php');
```

### 条件配置

```php
if ($config->get('app.debug')) {
    $builder->addDefinitions('config/debug-definitions.php');
} else {
    $builder->addDefinitions('config/production-definitions.php');
}
```

## 相关文档

- [组件扫描](./component-scan.md)：详细了解组件扫描机制
- [Bean 定义](./bean-definition.md)：学习如何定义和管理 Bean
- [高级特性](./advanced.md)：探索更多高级配置选项
