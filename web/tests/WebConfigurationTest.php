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
    private string|false $previousAppEnv;

    protected function setUp(): void
    {
        $this->previousAppEnv = getenv('APP_ENV');
    }

    protected function tearDown(): void
    {
        if (false === $this->previousAppEnv) {
            putenv('APP_ENV');
        } else {
            putenv('APP_ENV='.$this->previousAppEnv);
        }
    }

    public function testProductionForcesNeverAndWarnsViaLogger(): void
    {
        putenv('APP_ENV=production');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('生产环境不允许启用堆栈跟踪显示'));

        $strategy = $this->resolveStrategy('always', $logger);

        $this->assertSame('never', $strategy);
    }

    public function testProductionNeverDoesNotWarn(): void
    {
        putenv('APP_ENV=production');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        $this->assertSame('never', $this->resolveStrategy('never', $logger));
    }

    public function testDevelopmentKeepsConfiguredStrategy(): void
    {
        putenv('APP_ENV=dev');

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
