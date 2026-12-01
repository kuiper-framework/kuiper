<?php

declare(strict_types=1);

namespace kuiper\web\test;

use kuiper\helper\Config;
use kuiper\web\WebConfiguration;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * WebConfiguration 的生产环境强制策略测试.
 *
 * 审核 F4：生产环境强制 NEVER 策略时的提醒此前用 @trigger_error 输出，
 * 没有 set_error_handler 时会被静默吞掉——用户以为配置生效了。
 */
class WebConfigurationTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $previousEnv = [];

    /** @var array<string, mixed> */
    private array $previousServerEnv = [];

    protected function setUp(): void
    {
        // env() 的取值顺序是 $_ENV → $_SERVER → getenv()，三者都要覆盖：
        // 其他测试（如 runtime 的 Symfony Runtime 用例）会把 APP_ENV/APP_DEBUG
        // 写进 $_SERVER
        foreach (['APP_ENV', 'APP_DEBUG'] as $name) {
            $this->previousEnv[$name] = getenv($name);
            $this->previousServerEnv[$name] = $_SERVER[$name] ?? null;
            unset($_ENV[$name]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previousEnv as $name => $value) {
            unset($_ENV[$name]);
            if (false === $value) {
                putenv($name);
            } else {
                putenv($name.'='.$value);
            }
        }
        foreach ($this->previousServerEnv as $name => $value) {
            if (null === $value) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $value;
            }
        }
    }

    private function setEnvironment(string $appEnv): void
    {
        putenv('APP_ENV='.$appEnv);
        putenv('APP_DEBUG=0');
        $_ENV['APP_ENV'] = $appEnv;
        $_ENV['APP_DEBUG'] = '0';
        $_SERVER['APP_ENV'] = $appEnv;
        $_SERVER['APP_DEBUG'] = '0';
    }

    public function testProductionForcesNeverAndWarnsViaLogger(): void
    {
        $this->setEnvironment('production');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('生产环境不允许启用堆栈跟踪显示'));

        $strategy = $this->resolveStrategy('always', $logger);

        $this->assertSame('never', $strategy);
    }

    public function testProductionNeverDoesNotWarn(): void
    {
        $this->setEnvironment('production');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        $this->assertSame('never', $this->resolveStrategy('never', $logger));
    }

    public function testDevelopmentKeepsConfiguredStrategy(): void
    {
        $this->setEnvironment('dev');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        $this->assertSame('always', $this->resolveStrategy('always', $logger));
    }

    private function resolveStrategy(string $configured, LoggerInterface $logger): string
    {
        $configuration = new WebConfiguration();
        $configuration->setConfig(Config::create());
        $configuration->setContainerBuilder($this->createMock(\kuiper\di\ContainerBuilderInterface::class));

        $method = new \ReflectionMethod($configuration, 'determineIncludeStacktraceStrategy');

        return $method->invoke($configuration, $configured, $logger);
    }
}
