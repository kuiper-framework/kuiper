<?php

declare(strict_types=1);

namespace kuiper\console;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Command as LegacyCommand;
use kuiper\di\attribute\ConditionalOnClass;
use kuiper\di\ComponentCollection;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Application as SymfonyConsoleApplication;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\InvokableCommand;
use Symfony\Component\Console\CommandLoader\FactoryCommandLoader;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[ConditionalOnClass(SymfonyConsoleApplication::class)]
class ConsoleApplicationConfiguration implements DefinitionConfiguration, ConfigAwareInterface
{
    use ConfigAwareTrait;

    /**
     * @return array<mixed>
     */
    public function getDefinitions(): array
    {
        return [];
    }

    #[Bean]
    public function consoleApplication(ContainerInterface $container): SymfonyConsoleApplication
    {
        $appName = $this->config->get('application.name', 'app');
        $console = new SymfonyConsoleApplication(is_string($appName) ? $appName : 'app');

        $factory = static function ($id) use ($container): callable {
            return static function () use ($container, $id) {
                $command = $container->get($id);
                if ($command instanceof Command) {
                    self::supportInvokableCommand($command);
                }

                return $command;
            };
        };
        $commandMap = [];
        // 组件里声明的命令名优先于配置里的同名条目
        $componentCommandNames = $this->collectComponentCommandNames();
        $commands = $this->config->get('application.commands');
        if (null !== $commands) {
            if (!is_array($commands)) {
                throw new \InvalidArgumentException('application.commands should be an array');
            }
            foreach ($commands as $name => $id) {
                $name = (string) $name;
                if (!is_string($id)) {
                    throw new \InvalidArgumentException(sprintf('application.commands entry "%s" must be a service id string', $name));
                }
                if (!isset($componentCommandNames[$name])) {
                    // 配置里的键必须与命令自身的名字一致，
                    // 否则要等到运行时用命令名查找命令时才会以 CommandNotFoundException 暴露
                    $this->assertCommandName($name, $id);
                }
                $commandMap[$name] = $this->createCommandFactory($container, $id, $name);
            }
        }
        foreach (ComponentCollection::getComponents(AsCommand::class, \ReflectionAttribute::IS_INSTANCEOF) as $component) {
            /** @var AsCommand $attribute */
            $attribute = $component->getComponentAttribute();
            $commandMap[$attribute->name] = $factory($component->getComponentClass()->getName());
        }
        // v0.8 风格的命令（kuiper\di\attribute\Command + configure/execute）也照常注册，
        // 让 v0.8 的命令类升级后无需改写。实例创建后补 setName：
        // Symfony 只从 #[AsCommand]/构造参数取名，LegacyCommand 类自身没有名字
        foreach (ComponentCollection::getComponents(LegacyCommand::class, \ReflectionAttribute::IS_INSTANCEOF) as $component) {
            /** @var LegacyCommand $attribute */
            $attribute = $component->getComponentAttribute();
            $className = $component->getComponentClass()->getName();
            $name = $this->resolveLegacyCommandName($className, $attribute);
            $commandMap[$name] = static function () use ($container, $component, $name) {
                /** @var Command $command */
                $command = $container->get($component->getComponentClass()->getName());
                if (!$command->getName()) {
                    $command->setName($name);
                }
                if ($command->getName() !== $name) {
                    throw new \InvalidArgumentException(sprintf('Command %s is registered as "%s" but its own name is "%s"', get_class($command), $name, $command->getName()));
                }
                self::supportInvokableCommand($command);

                return $command;
            };
        }
        $console->setCommandLoader(new FactoryCommandLoader($commandMap));
        $defaultCommand = $this->config->getString('application.default_command');
        if ('' !== $defaultCommand) {
            $console->setDefaultCommand($defaultCommand);
        }

        return $console;
    }

    /**
     * 组件里声明的命令名.
     *
     * @return array<string, true>
     */
    private function collectComponentCommandNames(): array
    {
        $names = [];
        foreach (ComponentCollection::getComponents(AsCommand::class, \ReflectionAttribute::IS_INSTANCEOF) as $component) {
            /** @var AsCommand $attribute */
            $attribute = $component->getComponentAttribute();
            $names[$attribute->name] = true;
        }
        foreach (ComponentCollection::getComponents(LegacyCommand::class, \ReflectionAttribute::IS_INSTANCEOF) as $component) {
            /** @var LegacyCommand $attribute */
            $attribute = $component->getComponentAttribute();
            $names[$this->resolveLegacyCommandName($component->getComponentClass()->getName(), $attribute)] = true;
        }

        return $names;
    }

    /**
     * v0.8 风格命令的命令名.
     *
     * attribute 里没有名字时看类上有没有 #[AsCommand]，
     * 都没有就明确报错，而不是等到实例化时抛一个不含类名的 "Command name "" is invalid".
     */
    private function resolveLegacyCommandName(string $className, LegacyCommand $attribute): string
    {
        $name = $attribute->getName();
        if ('' !== $name) {
            return $name;
        }
        $asCommandName = $this->findAsCommandName($className);
        if ('' !== $asCommandName) {
            return $asCommandName;
        }

        throw new \InvalidArgumentException(sprintf('Command %s has no name: declare it with #[AsCommand(name: "...")] or #[Command("...")]', $className));
    }

    /**
     * 命令类上 #[AsCommand] 声明的命令名，没有则返回空字符串.
     */
    private function findAsCommandName(string $className): string
    {
        if (!class_exists($className)) {
            return '';
        }
        $attributes = (new \ReflectionClass($className))->getAttributes(AsCommand::class, \ReflectionAttribute::IS_INSTANCEOF);
        if (0 === count($attributes)) {
            return '';
        }
        $attribute = $attributes[0]->newInstance();
        if (!$attribute instanceof AsCommand) {
            return '';
        }

        return $attribute->name;
    }

    /**
     * 校验配置里的命令名与命令自身的名字是否一致.
     */
    private function assertCommandName(string $name, string $id): void
    {
        $commandName = $this->findAsCommandName($id);
        if ('' === $commandName || $commandName === $name) {
            return;
        }

        throw new \InvalidArgumentException(sprintf('application.commands key "%s" does not match the name "%s" of command %s', $name, $commandName, $id));
    }

    /**
     * 让"只实现 __invoke() 的命令"在旧版 Symfony 上也能跑.
     *
     * Symfony 7.3 起 Command 构造器发现"没重写 execute()"且自身可调用时，
     * 会自动把 __invoke 包装成 InvokableCommand；更低的版本（6.4、7.0~7.2）
     * 没有这个能力，运行时会抛
     * "You must override the execute() method in the concrete command class."。
     *
     * 这里给旧版本补上同样的语义，判定条件与新版构造器保持一致；
     * 7.3+ 已经自动包装过，不重复 setCode（否则会覆盖新版的参数解析）。
     */
    private static function supportInvokableCommand(Command $command): void
    {
        if (class_exists(InvokableCommand::class)) {
            return;
        }
        if (!\is_callable($command)
            || Command::class !== (new \ReflectionMethod($command, 'execute'))->getDeclaringClass()->getName()) {
            return;
        }

        $command->setCode(static fn (InputInterface $input, OutputInterface $output) => $command($input, $output));
    }

    /**
     * 创建命令工厂，命令名已知时在实例化后再次校验.
     */
    private function createCommandFactory(ContainerInterface $container, string $id, string $expectedName): callable
    {
        return static function () use ($container, $id, $expectedName) {
            $command = $container->get($id);
            if ($command instanceof Command) {
                $actualName = $command->getName();
                if (null === $actualName || '' === $actualName) {
                    throw new \InvalidArgumentException(sprintf('Command %s is registered as "%s" but it has no name', get_class($command), $expectedName));
                }
                if ($actualName !== $expectedName) {
                    throw new \InvalidArgumentException(sprintf('Command %s is registered as "%s" but its own name is "%s"', get_class($command), $expectedName, $actualName));
                }
                self::supportInvokableCommand($command);
            }

            return $command;
        };
    }
}
