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
use Symfony\Component\Console\CommandLoader\FactoryCommandLoader;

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
                return $container->get($id);
            };
        };
        $commandMap = [];
        $commands = $this->config->get('application.commands');
        if (null !== $commands) {
            if (!is_array($commands)) {
                throw new \InvalidArgumentException('application.commands should be an array');
            }
            foreach ($commands as $name => $id) {
                $commandMap[$name] = $factory($id);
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
            $commandMap[$attribute->getName()] = static function () use ($container, $component, $attribute) {
                /** @var \Symfony\Component\Console\Command\Command $command */
                $command = $container->get($component->getComponentClass()->getName());
                if (!$command->getName()) {
                    $command->setName($attribute->getName());
                }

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
}
