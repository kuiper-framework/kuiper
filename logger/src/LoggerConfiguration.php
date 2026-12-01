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

namespace kuiper\logger;

use DI\Definition\ObjectDefinition;

use function DI\factory;

use kuiper\di\attribute\Bean;
use kuiper\di\attribute\ConditionalOnClass;
use kuiper\di\BeanAwareInjection;
use kuiper\di\ContainerBuilderAwareInterface;
use kuiper\di\ContainerBuilderAwareTrait;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;

use function kuiper\helper\env;

use kuiper\logger\processor\CoroutineIdProcessor;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;

#[ConditionalOnClass(\Monolog\Logger::class)]
class LoggerConfiguration implements DefinitionConfiguration, ConfigAwareInterface, ContainerBuilderAwareInterface
{
    use ContainerBuilderAwareTrait;
    use ConfigAwareTrait;

    public function getDefinitions(): array
    {
        if (null === $this->containerBuilder) {
            throw new \LogicException('ContainerBuilder is not injected');
        }
        $this->containerBuilder->addBeanAwareInjection(new BeanAwareInjection(
            LoggerAwareInterface::class,
            'setLogger',
            static function (ObjectDefinition $definition): array {
                return [factory(function (LoggerFactoryInterface $loggerFactory) use ($definition) {
                    return $loggerFactory->create($definition->getClassName());
                })->getDefinition($definition->getClassName().'.logger')];
            }
        ));

        return [
            LoggerInterface::class => factory(static function (LoggerFactoryInterface $loggerFactory): LoggerInterface {
                return $loggerFactory->create();
            }),
        ];
    }

    #[Bean]
    public function loggerFactory(ContainerInterface $container): LoggerFactoryInterface
    {
        $this->config->mergeWhenAbsent([
            'application' => [
                'logging' => [
                    'path' => env('LOGGING_PATH'),
                    'loggers' => [
                        'root' => [
                            'console' => 'true' === env('LOGGING_CONSOLE'),
                            'level' => env('LOGGING_LEVEL', 'info'),
                            'log_file' => env('LOGGING_LOG_FILE', 'default.log'),
                            'error_log_file' => env('LOGGING_ERROR_LOG_FILE', 'error.log'),
                            // 恒用 CoroutineIdProcessor：它在运行期探测协程（非协程时省略 cid、
                            // 保留 pid）。若在这里按容器构建期求值的 isCoroutineEnabled() 选择，
                            // Swoole worker 启动时 getCid() === -1 会永远选中 ProcessIdProcessor，
                            // 协程 ID 生产环境永远采集不到。
                            'processors' => [CoroutineIdProcessor::class],
                        ],
                    ],
                ],
            ],
        ]);
        /** @var array<string, mixed> $loggingConfig */
        $loggingConfig = $this->config->get('application.logging');
        $loggers = $loggingConfig['loggers'] ?? [];
        if (!is_array($loggers)) {
            $loggers = [];
        }
        $appName = $this->config->get('application.name', 'app');
        $loggers['root'] = $this->createRootLogger(is_string($appName) ? $appName : 'app', $loggingConfig);
        $loggingConfig['loggers'] = $loggers;

        return new LoggerFactory($container, $loggingConfig);
    }

    /**
     * @param array<mixed> $config
     *
     * @return array<mixed>
     */
    protected function createRootLogger(string $name, array $config): array
    {
        $loggerConfigs = $config['loggers'] ?? [];
        $rootLoggerConfig = is_array($loggerConfigs) ? ($loggerConfigs['root'] ?? []) : [];
        if (!is_array($rootLoggerConfig)) {
            $rootLoggerConfig = [];
        }
        /** @var array<string, mixed> $rootLoggerConfig */
        $levelName = $rootLoggerConfig['level'] ?? 'error';
        // @phpstan-ignore argument.type (fromName 的 @param 是字面量联合，未知值由 match 抛 UnhandledMatchError)
        $loggerLevel = Level::fromName(is_string($levelName) ? $levelName : 'error');
        $handlers = [];
        if (!empty($rootLoggerConfig['console'])) {
            $handlers[] = $this->createStreamHandler('php://stderr', $loggerLevel);
        }
        if (isset($config['path'])) {
            $logFile = $rootLoggerConfig['log_file'] ?? null;
            if (!empty($logFile) && is_string($logFile) && isset($config['path']) && is_string($config['path'])) {
                $handlers[] = $this->createStreamHandler(
                    $this->validateLogPath($config['path'], $logFile),
                    $loggerLevel
                );
            }
            $errorLogFile = $rootLoggerConfig['error_log_file'] ?? null;
            if (!empty($errorLogFile) && is_string($errorLogFile) && isset($config['path']) && is_string($config['path'])) {
                $handlers[] = $this->createStreamHandler(
                    $this->validateLogPath($config['path'], $errorLogFile),
                    Level::Error
                );
            }
        }

        return [
            'name' => $name,
            'handlers' => $handlers,
            'processors' => $rootLoggerConfig['processors'] ?? [],
        ];
    }

    /**
     * Creates a stream handler configuration.
     *
     * @param string $stream The stream path (e.g., 'php://stderr', '/path/to/file.log')
     * @param Level  $level  The log level for this handler
     *
     * @return array<mixed>
     */
    protected function createStreamHandler(string $stream, Level $level): array
    {
        return [
            'handler' => [
                'class' => StreamHandler::class,
                'constructor' => [
                    'stream' => $stream,
                    'level' => $level,
                ],
            ],
            'formatter' => [
                'class' => LineFormatter::class,
                'constructor' => [
                    'allowInlineLineBreaks' => true,
                ],
            ],
        ];
    }

    /**
     * Validates that the log file path is within the base path to prevent path traversal attacks.
     *
     * @param string $basePath The base directory for log files
     * @param string $logFile  The log file name or relative path
     *
     * @return string The validated full path
     *
     * @throws \InvalidArgumentException if the path is outside the base directory
     */
    protected function validateLogPath(string $basePath, string $logFile): string
    {
        // 检查空文件名
        if ('' === trim($logFile)) {
            throw new \InvalidArgumentException('Log file name cannot be empty');
        }

        // 检查绝对路径（不允许）
        if (str_starts_with($logFile, '/') || str_starts_with($logFile, '\\')) {
            throw new \InvalidArgumentException("Invalid log file path: '$logFile'. Absolute paths are not allowed");
        }

        // 检查路径遍历攻击
        if (str_contains($logFile, '..') || str_contains($logFile, "\0")) {
            throw new \InvalidArgumentException("Invalid log file path: '$logFile'. Path traversal is not allowed");
        }

        $fullPath = $basePath.'/'.$logFile;
        $realPath = realpath($basePath);
        $realFullPath = realpath(dirname($fullPath));

        // If base path doesn't exist yet, create it first
        if (false === $realPath) {
            if (!@mkdir($basePath, 0775, true) && !is_dir($basePath)) {
                throw new \InvalidArgumentException("Cannot create log base directory: $basePath");
            }
            $realPath = realpath($basePath);
        }

        // If full path directory doesn't exist, check parent
        if (false === $realFullPath) {
            $realFullPath = realpath($basePath);
        }

        // Verify the full path is within the base path
        if (false === $realFullPath) {
            throw new \InvalidArgumentException("Invalid log file path: '$logFile'. Path must be within base directory: $basePath");
        }
        $baseRealPath = is_string($realPath) ? $realPath : $basePath;
        // 必须带分隔符做前缀比较：无分隔符的 strpos 前缀比较会放行兄弟目录
        // （base/link → base-evil 的 symlink 会把日志写到 base-evil/ 下）
        if ($realFullPath !== $baseRealPath && !str_starts_with($realFullPath, $baseRealPath.'/')) {
            throw new \InvalidArgumentException("Invalid log file path: '$logFile'. Path must be within base directory: $basePath");
        }

        return $fullPath;
    }

    /**
     * 创建访问日志 handler 配置：CLF 风格的 message + context + extra 文本.
     *
     * @return array<mixed>
     */
    public static function createAccessLogger(string $logFileName): array
    {
        return self::createLogger($logFileName, [
            'class' => LineFormatter::class,
            'constructor' => [
                'format' => '%message% %context% %extra%'."\n",
            ],
        ]);
    }

    /**
     * 创建 JSON 日志 handler 配置.
     *
     * 历史行为是输出裸 message 文本（名不副实），v0.9 起真用 JsonFormatter
     * 输出结构化 JSON；消费方如需解析请按 JSON 处理.
     *
     * @return array<mixed>
     */
    public static function createJsonLogger(string $logFileName): array
    {
        return self::createLogger($logFileName, ['class' => JsonFormatter::class]);
    }

    /**
     * @param array<mixed> $formatter handler formatter 定义
     *
     * @return array<mixed>
     */
    private static function createLogger(string $logFileName, array $formatter): array
    {
        return [
            'handlers' => [
                [
                    'handler' => [
                        'class' => StreamHandler::class,
                        'constructor' => [
                            'stream' => $logFileName,
                        ],
                    ],
                    'formatter' => $formatter,
                ],
            ],
            // 与默认 root logger 一致：恒用 CoroutineIdProcessor（非协程时省略 cid）
            'processors' => [CoroutineIdProcessor::class],
        ];
    }
}
