# 命令行模块

Kuiper 框架的命令行模块基于 [Symfony Console](https://symfony.com/doc/current/console.html) 构建，为应用提供统一的命令行入口。命令以「组件」的形式写在业务代码里，由组件扫描自动发现并注册到 Symfony Console 应用，无需手工维护命令清单。

## 特性

- **基于 Symfony Console**: 完整复用 Symfony Console 6.4 / 7.x 的输入解析、选项、帮助信息等能力
- **属性驱动注册**: 命令类标上 `#[AsCommand]` 即被组件扫描发现，自动注册
- **懒加载命令**: 通过 `FactoryCommandLoader` 注册命令工厂，命令实例只在真正执行时才从容器创建
- **v0.8 兼容**: v0.8 风格的 `kuiper\di\attribute\Command` 命令无需改写即可继续使用
- **配置注册**: 支持 `application.commands` 配置，把容器里已有的服务注册为命令
- **跨版本兼容**: 只实现 `__invoke()` 的命令在 Symfony 6.4 ~ 7.2 上也能正常运行

## 快速开始

### 定义一个命令

命令就是一个普通的 Symfony `Command` 类，类上用 `#[AsCommand]` 声明命令名与描述，执行逻辑写在 `__invoke()` 方法里：

```php
<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:hello', description: '向指定的人问好')]
class HelloCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::REQUIRED, '要问候的人');
    }

    public function __invoke(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(sprintf('hello, %s', $input->getArgument('name')));

        return Command::SUCCESS;
    }
}
```

不需要在任何地方手工注册这个类：`kuiper/console` 的配置类会把带 `#[AsCommand]` 属性的组件自动接到 Symfony Console 上（组件扫描器把 `AsCommand` 视为内置组件属性，见 `kuiper\di\ComponentScanner`）。命令实例由容器创建，构造函数依赖照常注入：

```php
<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\UserService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:user:count', description: '统计用户数')]
class CountUserCommand extends Command
{
    public function __construct(
        private readonly UserService $userService
    ) {
        parent::__construct();
    }

    public function __invoke(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln((string) $this->userService->count());

        return Command::SUCCESS;
    }
}
```

### 运行命令

应用入口由 [runtime 模块](/modules/runtime/) 提供。命令行下直接执行：

```bash
php bin/app.php app:hello kuiper
php bin/app.php list   # Symfony Console 内置命令：列出所有命令
```

## 命令注册的三种来源

`ConsoleApplicationConfiguration` 把三个来源的命令合并交给 `FactoryCommandLoader`：

| 来源 | 写法 | 命令名来源 |
|------|------|-----------|
| `#[AsCommand]` 组件 | 命令类标 Symfony 的 `#[AsCommand(name: ...)]` | 属性的 `name` 参数 |
| v0.8 兼容组件 | 命令类标 `kuiper\di\attribute\Command`，实现 `configure()` / `execute()` | 属性名，缺省时回退类上的 `#[AsCommand]`；都没有则启动报错 |
| `application.commands` 配置 | `命令名 => 容器服务 ID` 键值对 | 配置键 |

合并规则：

1. **同名时组件命令优先于配置条目**——被组件覆盖的配置条目跳过「键必须等于命令自身名字」的校验，避免误报。也就是说，**配置路径生效的前提是命令类不在组件扫描路径里**（或类上不带 `#[AsCommand]`）：扫描路径里的 `#[AsCommand]` 组件会以同名注册并覆盖配置条目
2. `application.commands` 的值必须是字符串（容器服务 ID）；键必须与命令自身的名字一致（命令类带 `#[AsCommand]` 时会校验），不一致在容器构建期即抛 `InvalidArgumentException`，而不是等到运行时以 `CommandNotFoundException` 暴露
3. v0.8 兼容命令如果既没有在 `#[Command]` 里给名字、类上也没有 `#[AsCommand]`，注册阶段直接报错并指明类名

```php
<?php

declare(strict_types=1);

// src/config.php —— 通过配置注册命令
return [
    'application' => [
        'commands' => [
            'app:import' => App\Command\ImportCommand::class,
        ],
    ],
];
```

## 架构概览

```mermaid
graph TB
    subgraph 命令来源
        A1["#[AsCommand] 组件命令"]
        A2["v0.8 #[Command] 兼容命令"]
        A3["application.commands 配置"]
    end

    subgraph kuiper/console
        CAC[ConsoleApplicationConfiguration<br/>收集命令工厂]
        FCL[FactoryCommandLoader<br/>懒加载命令]
        APP[Symfony Console Application<br/>应用名 = application.name]
    end

    subgraph 运行期
        R[Runtime / Symfony Console Runner]
        CMD[命令实例<br/>容器创建，依赖注入]
    end

    A1 --> CAC
    A2 --> CAC
    A3 --> CAC
    CAC --> FCL
    FCL --> APP
    APP --> R
    R -->|执行命令时| CMD
```

**数据流向说明**：

1. **收集期**: `ConsoleApplicationConfiguration` 从组件集合与 `application.commands` 配置收集「命令名 → 命令工厂」映射
2. **装配期**: `FactoryCommandLoader` 挂到 Symfony Console 应用上；此时命令尚未实例化
3. **运行期**: 命令第一次被使用时才从容器创建实例，并再次校验命令名一致

## Symfony Console 6.4 / 7.x 兼容性

`kuiper/console` 对 Symfony Console 的版本约束是 `^6.4 || ^7.4`。两代版本之间有一个影响命令写法的行为差异，模块做了统一兼容：

**只实现 `__invoke()` 的命令**（不写 `execute()`）：

- Symfony **7.3+**: `Command` 构造器发现「未重写 `execute()`」且类自身可调用时，自动把 `__invoke` 包装成 `InvokableCommand`
- Symfony **6.4 / 7.0 ~ 7.2**: 没有该能力，运行时会抛 `You must override the execute() method in the concrete command class.`

`kuiper/console` 在命令实例化后补齐了同样的语义（判定条件与新版构造器一致）：检测到旧版本且命令可调用时，自动 `setCode()` 包装 `__invoke`；7.3+ 已经自动包装过，不会重复处理。因此上面的 `HelloCommand` 写法在所有支持的 Symfony 版本上行为一致。

## 文档导航

- [配置指南](configuration) - 命令行相关配置键
- [测试](testing) - 如何测试命令

## 相关资源

- [Symfony Console 文档](https://symfony.com/doc/current/console.html)
- [runtime 模块](/modules/runtime/) - 应用入口与运行模式
- [依赖注入模块](/modules/di/) - 组件扫描的工作方式
