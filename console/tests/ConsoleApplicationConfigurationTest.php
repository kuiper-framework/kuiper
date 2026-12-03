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

namespace kuiper\console\tests;

use kuiper\console\ConsoleApplicationConfiguration;
use kuiper\console\fixtures\HelloCommand;
use kuiper\console\fixtures\LegacyQueryCommand;
use kuiper\console\fixtures\NamelessCommand;
use kuiper\console\fixtures\NamelessCommandWithAsCommand;
use kuiper\di\ComponentCollection;
use kuiper\di\ComponentScanner;
use kuiper\helper\Config;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Symfony\Component\Console\Application as SymfonyConsoleApplication;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * ConsoleApplicationConfiguration 把容器里的命令接到 Symfony Console 上.
 *
 * 命令有三条来源：
 *  1. #[AsCommand] 组件（组件扫描发现）；
 *  2. v0.8 风格的 kuiper\di\attribute\Command 组件；
 *  3. application.commands 配置（命令名 => 容器服务 ID）。
 */
class ConsoleApplicationConfigurationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ComponentCollection::clearInstance();
        $this->scanFixtures();
    }

    protected function tearDown(): void
    {
        ComponentCollection::clearInstance();
        parent::tearDown();
    }

    public function testGetDefinitionsIsEmpty(): void
    {
        $configuration = new ConsoleApplicationConfiguration();

        $this->assertSame([], $configuration->getDefinitions());
    }

    public function testAsCommandComponentIsRegisteredWithItsAttributeName(): void
    {
        $console = $this->consoleApplication();

        $this->assertTrue($console->has('app:hello'));
        $this->assertInstanceOf(HelloCommand::class, $console->get('app:hello'));
    }

    public function testInvokableCommandIsCalledThroughInvoke(): void
    {
        $console = $this->consoleApplication();
        $console->setAutoExit(false);
        $output = new BufferedOutput();

        $exitCode = $console->run(new ArrayInput(['command' => 'app:hello']), $output);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('hello', $output->fetch());
    }

    public function testLegacyCommandAttributeIsRegisteredWithItsName(): void
    {
        $console = $this->consoleApplication();

        $this->assertTrue($console->has('query'));
        $this->assertInstanceOf(LegacyQueryCommand::class, $console->get('query'));
    }

    public function testLegacyCommandNameIsSetOnTheCommandInstance(): void
    {
        $console = $this->consoleApplication();

        $this->assertSame('query', $console->get('query')->getName());
    }

    public function testCommandFromApplicationCommandsConfigIsRegistered(): void
    {
        $console = $this->consoleApplication([
            'application' => [
                'commands' => [
                    'app:config' => ConfigCommand::class,
                ],
            ],
        ]);

        $this->assertTrue($console->has('app:config'));
        $this->assertInstanceOf(ConfigCommand::class, $console->get('app:config'));
    }

    public function testConfigCommandKeyMustMatchTheCommandOwnName(): void
    {
        // Symfony 的 Application::addCommand() 按命令自身的名字登记，
        // 配置里的键与命令自身名字不一致时取不到命令，
        // 所以在装配阶段就明确报错，而不是等到运行时才抛 CommandNotFoundException。
        // 原断言固化的缺陷：配置期与运行期使用两套等价但文案不同的校验
        // （"application.commands key ... does not match ..."），现已统一为
        // 与运行期相同的 assertMatchesName 文案
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is registered as "app:other" but its own name is "app:config"');

        $this->consoleApplication([
            'application' => [
                'commands' => [
                    'app:other' => ConfigCommand::class,
                ],
            ],
        ]);
    }

    public function testAsCommandComponentOverridesConfigCommandWithTheSameName(): void
    {
        // 配置里的命令先注册，#[AsCommand] 组件后注册并覆盖同名条目
        $console = $this->consoleApplication([
            'application' => [
                'commands' => [
                    'app:hello' => ConfigCommand::class,
                ],
            ],
        ]);

        $this->assertInstanceOf(HelloCommand::class, $console->get('app:hello'));
    }

    public function testApplicationCommandsMustBeAnArray(): void
    {
        $configuration = new ConsoleApplicationConfiguration();
        $configuration->setConfig(Config::create([
            'application' => [
                'commands' => 'not-an-array',
            ],
        ]));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('application.commands should be an array');

        $configuration->consoleApplication(new ArrayContainer());
    }

    public function testApplicationNameIsUsedForTheConsoleApplication(): void
    {
        $console = $this->consoleApplication([
            'application' => [
                'name' => 'my-app',
            ],
        ]);

        $this->assertSame('my-app', $console->getName());
    }

    public function testDefaultApplicationNameIsUsedWhenNotConfigured(): void
    {
        $console = $this->consoleApplication();

        $this->assertSame('app', $console->getName());
    }

    public function testDefaultCommandIsUsedWhenNoCommandIsGiven(): void
    {
        $console = $this->consoleApplication([
            'application' => [
                'default_command' => 'app:hello',
            ],
        ]);
        $console->setAutoExit(false);
        $output = new BufferedOutput();

        $exitCode = $console->run(new ArrayInput([]), $output);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('hello', $output->fetch());
    }

    public function testLegacyCommandWithoutNameIsRejectedWithItsClassName(): void
    {
        // #[Command] 不带名字时明确报错，异常信息里带上类名，方便定位是哪个命令
        $collection = ComponentCollection::getInstance();
        $collection->register(new \kuiper\di\Component(
            new \kuiper\di\attribute\Command(),
            $this->classMetadata(NamelessCommand::class)
        ));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Command '.NamelessCommand::class.' has no name');

        $this->consoleApplication();
    }

    public function testLegacyCommandWithoutNameButWithAsCommandUsesTheAsCommandName(): void
    {
        // 类上有 #[AsCommand] 时命令名以它为准
        $collection = ComponentCollection::getInstance();
        $collection->register(new \kuiper\di\Component(
            new \kuiper\di\attribute\Command(),
            $this->classMetadata(NamelessCommandWithAsCommand::class)
        ));

        $console = $this->consoleApplication();

        $this->assertTrue($console->has('app:nameless'));
    }

    /**
     * 扫描 fixture 命名空间，让 #[AsCommand] / #[Command] 组件进入 ComponentCollection.
     */
    private function scanFixtures(): void
    {
        // 优先取进程已注册的 composer 自动加载器（monorepo 根 bootstrap 或
        // 拆包仓 vendor/bin/phpunit 都会加载），不手工拼接 vendor 路径，
        // monorepo 与拆包仓布局双兼容
        $loaders = \Composer\Autoload\ClassLoader::getRegisteredLoaders();
        $classLoader = reset($loaders);
        $collection = new ComponentCollection();
        $scanner = new ComponentScanner(
            classLoader: $classLoader,
            componentCollection: $collection,
            namespacesToScan: ['kuiper\console\fixtures']
        );
        $scanner->scan();
        ComponentCollection::setInstance($collection);
    }

    private function consoleApplication(array $config = []): SymfonyConsoleApplication
    {
        $configuration = new ConsoleApplicationConfiguration();
        $configuration->setConfig(Config::create($config));

        return $configuration->consoleApplication($this->container());
    }

    private function container(): ContainerInterface
    {
        return new ArrayContainer([
            HelloCommand::class => new HelloCommand(),
            LegacyQueryCommand::class => new LegacyQueryCommand(),
            ConfigCommand::class => new ConfigCommand(),
            NamelessCommand::class => new NamelessCommand(),
            NamelessCommandWithAsCommand::class => new NamelessCommandWithAsCommand(),
        ]);
    }

    private function classMetadata(string $className): \kuiper\reflection\ReflectionClassInterface
    {
        $reflection = new \ReflectionClass($className);

        return new \kuiper\reflection\analysis\ClassMetadata(
            $reflection->getName(),
            $reflection->getNamespaceName(),
            $reflection->getFileName() ?: 'unknown',
            'class',
            $reflection->getParentClass()?->getName(),
            $reflection->getInterfaceNames(),
            $reflection->getTraitNames(),
            $reflection->isAbstract(),
            $reflection->isFinal(),
            method_exists($reflection, 'isReadOnly') ? $reflection->isReadOnly() : false
        );
    }
}

/**
 * 通过 application.commands 配置注册的命令.
 */
#[AsCommand(name: 'app:config', description: '配置里的命令')]
class ConfigCommand extends Command
{
    protected function execute(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output): int
    {
        $output->writeln('config');

        return self::SUCCESS;
    }
}

/**
 * 最小 PSR-11 容器.
 */
class ArrayContainer implements ContainerInterface
{
    /**
     * @param array<string, object> $entries
     */
    public function __construct(private readonly array $entries = [])
    {
    }

    public function get(string $id): mixed
    {
        if (!$this->has($id)) {
            throw new class(sprintf('Service "%s" not found.', $id)) extends \RuntimeException implements NotFoundExceptionInterface {
            };
        }

        return $this->entries[$id];
    }

    public function has(string $id): bool
    {
        return isset($this->entries[$id]);
    }
}
