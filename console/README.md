# Kuiper Console

基于 [Symfony Console](https://symfony.com/doc/current/console.html) 的命令行组件：命令类标 `#[AsCommand]` 即被组件扫描自动发现并注册，无需手工维护命令清单；命令实例由容器懒加载创建，构造函数依赖照常注入。

## 安装

```bash
composer require kuiper/console
```

## 使用示例

```php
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

应用入口由 runtime 模块提供，命令行下直接执行：

```bash
php bin/app.php app:hello kuiper
```

## 文档

[命令行模块](https://kuiper-framework.github.io/modules/console/)
