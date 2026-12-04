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

namespace kuiper\runtime\tests;

use kuiper\logger\LoggerConfiguration;
use kuiper\runtime\fixtures\TempProject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * component-scan 临时容器的 logger 创建.
 *
 * 临时容器只装 LoggerConfiguration，而 logger 配置里的 'otel' handler
 * 实现类由 kuiper/otel 的 OtelConfiguration 提供 Bean（依赖
 * LoggerProviderInterface），临时容器没有这些 Bean → PHP-DI 解析失败 →
 * 临时容器构建失败 → 每次启动刷一条 stderr 噪音（TODO #52）。
 *
 * 断言方式：error_log() 写入 ini error_log 指定的文件（CLI 默认写 stderr），
 * 捕获该文件内容即可判断有没有刷噪音。
 */
class ComponentScanLoggerTest extends TestCase
{
    /**
     * 'otel' handler 的实现类随 kuiper/otel 的 logs 信号发布；拆包仓独立 CI
     * 可能装到不含该类的旧版 kuiper/otel，此时本组用例跳过。monorepo 内
     * kuiper/otel 与 runtime 同仓同版，用例全量执行。
     */
    private function requireOtelLogHandler(): void
    {
        if (!class_exists(LoggerConfiguration::OTEL_HANDLER_CLASS)) {
            self::markTestSkipped(sprintf('已安装的 kuiper/otel 不含 %s（logs 信号未发布），跳过', LoggerConfiguration::OTEL_HANDLER_CLASS));
        }
    }

    /**
     * root logger 显式声明 'otel' handler：临时容器不应因此失败刷 stderr.
     */
    public function testExplicitOtelHandlerTypeDoesNotProduceStderrNoise(): void
    {
        $this->requireOtelLogHandler();

        $errorLog = $this->captureErrorLog(function (): void {
            $project = TempProject::create([
                'config' => [
                    'application' => [
                        'logging' => [
                            'loggers' => [
                                'root' => [
                                    'level' => 'info',
                                    'handlers' => [['type' => 'otel']],
                                ],
                            ],
                        ],
                    ],
                ],
            ]);

            try {
                $container = $project->runtime()->buildContainer();
                $this->assertInstanceOf(ContainerInterface::class, $container);
            } finally {
                $project->cleanup();
            }
        });

        $this->assertSame('', $errorLog, 'component-scan 临时容器不应刷 stderr 噪音');
    }

    /**
     * application.otel.logs.enabled 打开时 logger 自动挂 otel handler，
     * 临时容器同样不应因此失败刷 stderr.
     */
    public function testEnabledOtelLogsDoesNotProduceStderrNoise(): void
    {
        $this->requireOtelLogHandler();

        $errorLog = $this->captureErrorLog(function (): void {
            $project = TempProject::create([
                'config' => [
                    'application' => [
                        'otel' => ['logs' => ['enabled' => true]],
                        'logging' => [
                            'loggers' => [
                                'root' => ['level' => 'info'],
                            ],
                        ],
                    ],
                ],
            ]);

            try {
                $container = $project->runtime()->buildContainer();
                $this->assertInstanceOf(ContainerInterface::class, $container);
            } finally {
                $project->cleanup();
            }
        });

        $this->assertSame('', $errorLog, 'component-scan 临时容器不应刷 stderr 噪音');
    }

    /**
     * 未启用 otel 时临时容器的 logger 照常创建（原路径不受影响）.
     */
    public function testScanLoggerIsCreatedWithoutOtelConfig(): void
    {
        $errorLog = $this->captureErrorLog(function (): void {
            $project = TempProject::create([
                'config' => [
                    'application' => [
                        'logging' => [
                            'loggers' => [
                                'root' => ['level' => 'info'],
                            ],
                        ],
                    ],
                ],
            ]);

            try {
                $container = $project->runtime()->buildContainer();
                $this->assertInstanceOf(ContainerInterface::class, $container);
            } finally {
                $project->cleanup();
            }
        });

        $this->assertSame('', $errorLog, 'component-scan 临时容器不应刷 stderr 噪音');
    }

    /**
     * 捕获 error_log() 的输出（CLI 下默认写 stderr）.
     */
    private function captureErrorLog(callable $callback): string
    {
        $file = tempnam(sys_get_temp_dir(), 'kuiper-error-log-');
        if (false === $file) {
            self::fail('无法创建临时文件捕获 error_log 输出');
        }
        $previous = ini_get('error_log');
        ini_set('error_log', $file);

        try {
            $callback();
        } finally {
            if (is_string($previous) && '' !== $previous) {
                ini_set('error_log', $previous);
            } else {
                ini_restore('error_log');
            }
        }

        $content = (string) file_get_contents($file);
        @unlink($file);

        return $content;
    }
}
