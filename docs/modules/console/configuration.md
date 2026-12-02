# 命令行配置

## 概述

`kuiper/console` 自身没有独立于全局配置的配置类字段——所有配置都挂在 `application.*` 命名空间下，由 `ConsoleApplicationConfiguration` 在装配 Symfony Console 应用时读取。该配置类本身不产生额外的 DI 定义（`getDefinitions()` 返回空数组），命令全部通过组件扫描与命令加载器注册。

配置类通过 `#[ConditionalOnClass(SymfonyConsoleApplication::class)]` 声明条件装配：项目没有安装 `symfony/console` 时，整个命令行模块不生效。

## 配置键

全部配置键（`ConsoleApplicationConfiguration` 源码逐一核对）：

| 配置键 | 类型 | 默认值 | 说明 |
|--------|------|--------|------|
| `application.name` | string | `'app'` | Symfony Console 应用名，显示在命令列表与帮助信息顶部 |
| `application.default_command` | string | `''`（空） | 默认命令名；为空字符串时不调用 `setDefaultCommand()` |
| `application.commands` | array | 不配置（null） | 命令名 => 容器服务 ID 的映射，见下文 |

### application.name

```php
<?php

declare(strict_types=1);

// src/config.php
return [
    'application' => [
        'name' => 'myapp',
    ],
];
```

配置值不是字符串时（例如误配成数组），回退为默认值 `'app'`。

### application.default_command

```php
<?php

declare(strict_types=1);

// src/config.php
return [
    'application' => [
        // 不带参数执行 php bin/app.php 时默认运行 app:hello
        'default_command' => 'app:hello',
    ],
];
```

- 值为空字符串（或不配置）时不设置默认命令，行为与 Symfony Console 原生一致
- 命令名不做存在性校验：指向不存在的命令时，错误要等到执行时才暴露

### application.commands

把容器里已有的服务注册为命令，键是命令名，值是容器服务 ID（通常是类名）：

```php
<?php

declare(strict_types=1);

// src/config.php
return [
    'application' => [
        'commands' => [
            'app:import' => App\Command\ImportCommand::class,
        ],
    ],
];
```

约束与行为（均由 `ConsoleApplicationConfiguration` 强制）：

1. **值必须是数组**：`application.commands` 配置成非数组值时抛 `InvalidArgumentException('application.commands should be an array')`
2. **每个条目的值必须是字符串**：配置成对象或其他类型时抛 `InvalidArgumentException`，提示条目必须是 service id 字符串
3. **键必须与命令自身的名字一致**：命令类带 `#[AsCommand]` 时，装配期校验配置键与 `#[AsCommand]` 的 `name` 一致，不一致抛 `InvalidArgumentException`（例如 `Command App\Command\ImportCommand is registered as "app:import" but its own name is "app:import-users"`）
4. **同名条目可被组件命令覆盖**：`#[AsCommand]` / v0.8 `#[Command]` 组件与配置条目同名时，组件命令优先生效，被覆盖的配置条目跳过第 3 条校验

配置路径生效的前提是命令类**不在组件扫描路径里**（或类上不带 `#[AsCommand]`）——扫描路径里的 `#[AsCommand]` 组件会以同名注册，覆盖配置条目。

适用场景：命令类不在组件扫描路径里（第三方包的命令），或者想按环境切换命令实现——把不同环境的实现类都注册为容器服务，再在配置里指向当前环境的那个。

## 条件装配

```php
// console/src/ConsoleApplicationConfiguration.php
#[ConditionalOnClass(SymfonyConsoleApplication::class)]
class ConsoleApplicationConfiguration implements DefinitionConfiguration, ConfigAwareInterface
```

类级 `#[ConditionalOnClass]` 表示：容器里没有 `Symfony\Component\Console\Application` 这个类（项目没有安装 `symfony/console`）时，该配置类整体跳过，不会创建 `consoleApplication` bean。

## 与其他模块的关系

- 配置值的读取统一走 `kuiper\helper` 的 `ConfigInterface`（[helper 模块](/modules/helper/)），配置键支持点路径
- 配置类的装配规则由 [依赖注入模块](/modules/di/) 的 `DefinitionConfiguration` 机制驱动
