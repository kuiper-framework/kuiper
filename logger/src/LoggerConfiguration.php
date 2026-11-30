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
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Processor\ProcessIdProcessor;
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
                            'processors' => self::isCoroutineEnabled() ? [CoroutineIdProcessor::class] : [ProcessIdProcessor::class],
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
        $loggerLevel = Level::fromName(self::normalizeLevelName(is_string($levelName) ? $levelName : 'error'));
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
     * @return array        The handler configuration array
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
        if (0 !== strpos($realFullPath, $baseRealPath)) {
            throw new \InvalidArgumentException("Invalid log file path: '$logFile'. Path must be within base directory: $basePath");
        }

        return $fullPath;
    }

    /**
     * @return array<mixed>
     */
    public static function createAccessLogger(string $logFileName): array
    {
        return self::createLogger($logFileName, false);
    }

    /**
     * @return array<mixed>
     */
    public static function createJsonLogger(string $logFileName): array
    {
        return self::createLogger($logFileName, true);
    }

    /**
     * @return array<mixed>
     */
    private static function createLogger(string $logFileName, bool $messageOnly): array
    {
        $logger = [
            'handlers' => [
                [
                    'handler' => [
                        'class' => StreamHandler::class,
                        'constructor' => [
                            'stream' => $logFileName,
                        ],
                    ],
                    'formatter' => [
                        'class' => LineFormatter::class,
                        'constructor' => [
                            'format' => $messageOnly ? "%message%\n" : "%message% %context% %extra%\n",
                        ],
                    ],
                ],
            ],
        ];
        if (!$messageOnly) {
            $logger['processors'] = self::isCoroutineEnabled() ? [CoroutineIdProcessor::class] : [ProcessIdProcessor::class];
        }

        return $logger;
    }

    /**
     * 将日志级别名称规范化为 Monolog 支持的字面量.
     *
     * 未知级别抛出 UnhandledMatchError，与 Monolog Level::fromName 的行为保持一致.
     */
    /**
     * @return 'alert'|'critical'|'debug'|'emergency'|'error'|'info'|'notice'|'warning'
     */
    private static function normalizeLevelName(string $levelName): string
    {
        return match (strtolower($levelName)) {
            'debug' => 'debug',
            'info' => 'info',
            'notice' => 'notice',
            'warning' => 'warning',
            'error' => 'error',
            'critical' => 'critical',
            'alert' => 'alert',
            'emergency' => 'emergency',
            default => throw new \UnhandledMatchError(sprintf('Unhandled log level "%s"', $levelName)),
        };
    }

    /**
     * 是否处于 Swoole 协程环境（运行时探测，不依赖 swoole 包）.
     */
    private static function isCoroutineEnabled(): bool
    {
        if (!class_exists(\Swoole\Coroutine::class)) {
            return false;
        }
        try {
            return \Swoole\Coroutine::getCid() > 0;
        } catch (\Throwable) {
            return false;
        }
    }
}
