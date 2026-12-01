<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\console;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\Command as LegacyCommand;
use kuiper\di\attribute\ConditionalOnClass;
use kuiper\di\ComponentCollection;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;
use kuiper\reflection\ReflectionClassInterface;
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
     * 命令全部通过 #[Bean]/组件扫描注册，不走定义数组，
     * 因此该配置类没有额外的 DI 定义.
     *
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
        $console->setCommandLoader(new FactoryCommandLoader($this->collectCommands($container)));
        $defaultCommand = $this->config->getString('application.default_command');
        if ('' !== $defaultCommand) {
            $console->setDefaultCommand($defaultCommand);
        }

        return $console;
    }

    /**
     * 合并命令的三个来源：application.commands 配置、#[AsCommand] 组件、
     * v0.8 legacy 组件；同名时组件命令优先于配置条目，被覆盖的配置条目
     * 不做名字校验.
     *
     * @return array<string, callable>
     */
    private function collectCommands(ContainerInterface $container): array
    {
        $attributeCommands = $this->collectAttributeCommands($container);
        $legacyCommands = $this->collectLegacyCommands($container);

        return array_merge(
            $this->collectConfiguredCommands($container, array_fill_keys(array_keys($attributeCommands + $legacyCommands), true)),
            $attributeCommands,
            $legacyCommands,
        );
    }

    /**
     * #[AsCommand] 组件命令.
     *
     * @return array<string, callable>
     */
    private function collectAttributeCommands(ContainerInterface $container): array
    {
        $commands = [];
        foreach (ComponentCollection::getComponents(AsCommand::class, \ReflectionAttribute::IS_INSTANCEOF) as $component) {
            /** @var AsCommand $attribute */
            $attribute = $component->getComponentAttribute();
            $commands[$attribute->name] = $this->createCommandFactory($container, $component->getComponentClass(), $attribute->name);
        }

        return $commands;
    }

    /**
     * v0.8 风格的命令（kuiper\di\attribute\Command + configure/execute）.
     *
     * 让 v0.8 的命令类升级后无需改写。实例创建后补 setName：
     * Symfony 只从 #[AsCommand]/构造参数取名，LegacyCommand 类自身没有名字.
     *
     * @return array<string, callable>
     */
    private function collectLegacyCommands(ContainerInterface $container): array
    {
        $commands = [];
        foreach (ComponentCollection::getComponents(LegacyCommand::class, \ReflectionAttribute::IS_INSTANCEOF) as $component) {
            /** @var LegacyCommand $attribute */
            $attribute = $component->getComponentAttribute();
            $componentClass = $component->getComponentClass();
            $name = $this->resolveLegacyCommandName($componentClass, $attribute);
            $commands[$name] = static function () use ($container, $componentClass, $name) {
                $command = $container->get($componentClass->getName());
                if (!$command instanceof Command) {
                    throw new \InvalidArgumentException(sprintf('Command %s must implement %s', $componentClass->getName(), Command::class));
                }
                if (!$command->getName()) {
                    $command->setName($name);
                }
                self::assertMatchesName($command->getName(), $name, $command::class);
                self::supportInvokableCommand($command);

                return $command;
            };
        }

        return $commands;
    }

    /**
     * application.commands 配置命令.
     *
     * @param array<string, true> $componentCommandNames 组件命令名，同名配置条目会被覆盖、跳过校验
     *
     * @return array<string, callable>
     */
    private function collectConfiguredCommands(ContainerInterface $container, array $componentCommandNames): array
    {
        $commands = $this->config->get('application.commands');
        if (null === $commands) {
            return [];
        }
        if (!is_array($commands)) {
            throw new \InvalidArgumentException('application.commands should be an array');
        }

        $map = [];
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
            $map[$name] = $this->createCommandFactory($container, $id, $name);
        }

        return $map;
    }

    /**
     * v0.8 风格命令的命令名.
     *
     * attribute 里没有名字时看类上有没有 #[AsCommand]，
     * 都没有就明确报错，而不是等到实例化时抛一个不含类名的 "Command name "" is invalid".
     */
    private function resolveLegacyCommandName(ReflectionClassInterface $componentClass, LegacyCommand $attribute): string
    {
        $name = $attribute->getName();
        if ('' !== $name) {
            return $name;
        }
        $asCommandName = $this->findAsCommandName($componentClass);
        if ('' !== $asCommandName) {
            return $asCommandName;
        }

        throw new \InvalidArgumentException(sprintf('Command %s has no name: declare it with #[AsCommand(name: "...")] or #[Command("...")]', $componentClass->getName()));
    }

    /**
     * 命令类上 #[AsCommand] 声明的命令名，没有则返回空字符串.
     *
     * 反射访问统一走 kuiper\reflection 的封装（toReflectionClass()，
     * 与 AttributeProcessor 一致）；配置命令的服务 id 只能从字符串
     * 创建原生 ReflectionClass（服务 id 不一定是类名）.
     *
     * @param ReflectionClassInterface|string $class 组件反射对象或类名/服务 id
     */
    private function findAsCommandName(ReflectionClassInterface|string $class): string
    {
        if (is_string($class) && !class_exists($class)) {
            // 服务 id 不是类名（DI 别名等）时无从比对
            return '';
        }
        // 组件的 ReflectionClassInterface 是扫描期收集的元数据，attribute
        // 可能不全，转成原生 ReflectionClass 保证与直接实例化一致
        $reflectionClass = $class instanceof ReflectionClassInterface
            ? $class->toReflectionClass()
            : new \ReflectionClass($class);
        $attributes = $reflectionClass->getAttributes(AsCommand::class, \ReflectionAttribute::IS_INSTANCEOF);
        foreach ($attributes as $attribute) {
            $instance = $attribute->newInstance();
            if ($instance instanceof AsCommand) {
                return $instance->name;
            }
        }

        return '';
    }

    /**
     * 校验配置里的命令名与命令自身的名字是否一致.
     */
    private function assertCommandName(string $name, string $id): void
    {
        $commandName = $this->findAsCommandName($id);
        if ('' === $commandName) {
            // 命令类没有 #[AsCommand]（如 v0.8 legacy 命令经配置注册）时无从比对
            return;
        }
        self::assertMatchesName($commandName, $name, $id);
    }

    /**
     * 校验命令自身的名字与注册名一致.
     */
    private static function assertMatchesName(?string $actualName, string $expectedName, string $commandClass): void
    {
        if (null === $actualName || '' === $actualName) {
            throw new \InvalidArgumentException(sprintf('Command %s is registered as "%s" but it has no name', $commandClass, $expectedName));
        }
        if ($actualName !== $expectedName) {
            throw new \InvalidArgumentException(sprintf('Command %s is registered as "%s" but its own name is "%s"', $commandClass, $expectedName, $actualName));
        }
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
     *
     * @param ReflectionClassInterface|string $id 组件反射对象或容器服务 id
     */
    private function createCommandFactory(ContainerInterface $container, ReflectionClassInterface|string $id, string $expectedName): callable
    {
        return static function () use ($container, $id, $expectedName) {
            $command = $container->get($id instanceof ReflectionClassInterface ? $id->getName() : $id);
            if ($command instanceof Command) {
                self::assertMatchesName($command->getName(), $expectedName, $command::class);
                self::supportInvokableCommand($command);
            }

            return $command;
        };
    }
}
