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

use Monolog\Formatter\FormatterInterface;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class LoggerFactory implements LoggerFactoryInterface
{
    private const ROOT = '__root';

    private const ROOT_LOGGER = 'root';

    /**
     * @var LoggerInterface[]
     */
    private array $loggers;

    /**
     * @var array<mixed>
     */
    private array $logLevels;
    /**
     * @var array<mixed>
     */
    private array $logNames;

    /**
     * Creates a new LoggerFactory instance.
     *
     * @param ContainerInterface   $container     The DI container for creating handlers and processors
     * @param array<string, mixed> $loggingConfig The logging configuration array
     *
     * @throws \InvalidArgumentException if 'loggers.root' is not configured
     */
    public function __construct(private readonly ContainerInterface $container, array $loggingConfig)
    {
        $loggers = $loggingConfig['loggers'] ?? [];
        if (!is_array($loggers) || !isset($loggers[self::ROOT_LOGGER])) {
            throw new \InvalidArgumentException('loggers.root is required');
        }
        $this->createLoggers($loggers);
        $levels = $loggingConfig['level'] ?? [];
        $logNames = $loggingConfig['logger'] ?? [];
        $this->logLevels = self::createLogConfig(is_array($levels) ? $levels : [], [$this, 'validateLogLevels']);
        $this->logNames = self::createLogConfig(is_array($logNames) ? $logNames : [], [$this, 'validateLogNames']);
    }

    /**
     * Creates a logger instance for the given class name.
     *
     * The logger is selected based on:
     * 1. Logger name configuration (if configured for the class/namespace)
     * 2. Log level configuration (if configured for the class/namespace)
     * 3. Falls back to the root logger
     *
     * @param string|null $className The fully qualified class name, or null for root logger
     *
     * @return LoggerInterface The logger instance, possibly wrapped with level filtering
     */
    public function create(?string $className = null): LoggerInterface
    {
        $logLevel = $this->getLogLevel($className);
        $logger = $this->getLogger($className);

        return isset($logLevel) ? new Logger($logger, $logLevel) : $logger;
    }

    /**
     * Gets all created logger instances.
     *
     * @return LoggerInterface[] Array of all logger instances
     *
     * @internal 仅供测试与诊断使用，不构成 LoggerFactory 的公共契约
     */
    public function getLoggers(): array
    {
        return array_values($this->loggers);
    }

    private function getLogLevel(?string $className): ?string
    {
        if (!isset($className)) {
            return null;
        }

        return $this->getLogConfig($className, $this->logLevels);
    }

    private function getLogger(?string $className): LoggerInterface
    {
        if (!isset($className)) {
            return $this->loggers[self::ROOT_LOGGER];
        }
        $logName = $this->getLogConfig($className, $this->logNames);

        return $this->loggers[$logName] ?? $this->loggers[self::ROOT_LOGGER];
    }

    /**
     * @param array<mixed> $logConfig
     */
    private function getLogConfig(string $className, array $logConfig): ?string
    {
        $parts = explode('\\', trim($className, '\\'));

        $i = 0;
        while (isset($parts[$i], $logConfig[$parts[$i]]) && is_array($logConfig[$parts[$i]])) {
            $logConfig = $logConfig[$parts[$i]];
            ++$i;
        }
        $config = isset($logConfig[self::ROOT]) ? $logConfig[self::ROOT] : null;

        return is_string($config) ? $config : null;
    }

    /**
     * 将命名空间配置写入嵌套数组.
     *
     * @param array<mixed>       $config 配置树；子树键运行时可能是 int（用户配置数组），不保证 string
     * @param array<int, string> $parts
     */
    private static function assignLogConfig(array &$config, array $parts, mixed $value): void
    {
        $first = array_shift($parts);
        if (null === $first) {
            $config[self::ROOT] = $value;

            return;
        }
        $next = $config[$first] ?? [];
        if (!is_array($next)) {
            $next = [];
        }
        self::assignLogConfig($next, $parts, $value);
        $config[$first] = $next;
    }

    /**
     * 把命名空间子树深合并进配置（同层已有配置保留，冲突键以后写入的为准）.
     *
     * @param array<mixed>       $config 配置树；子树键运行时可能是 int（用户配置数组），不保证 string
     * @param array<int, string> $parts
     * @param array<mixed>       $value
     */
    private static function mergeLogConfig(array &$config, array $parts, array $value): void
    {
        $first = array_shift($parts);
        if (null === $first) {
            $config = array_replace_recursive($config, $value);

            return;
        }
        $next = $config[$first] ?? [];
        if (!is_array($next)) {
            $next = [];
        }
        self::mergeLogConfig($next, $parts, $value);
        $config[$first] = $next;
    }

    /**
     * @param array<array-key, mixed> $config
     *
     * @return array<mixed> 配置树；数组形式的子树键运行时可能是 int，与下游消费方注解一致
     *
     * @internal 仅供本类构造器与测试使用
     */
    public static function createLogConfig(array $config, callable $checker): array
    {
        $logConfig = [];
        foreach ($config as $name => $value) {
            if (!is_string($name)) {
                throw new \InvalidArgumentException('Log config value should only contain string key');
            }
            // 键统一按命名空间层级展开：数组形式同样参与深合并，
            // 否则 'App\Foo' => 'debug' 与 'App' => [...] 会因书写顺序互相覆盖
            $parts = explode('\\', $name);
            $parts = array_values(array_filter($parts, static fn ($part) => '' !== $part)); // Filter empty strings
            if (in_array(self::ROOT, $parts, true)) {
                throw new \InvalidArgumentException("The namespace '$name' is invalid");
            }
            if (is_array($value)) {
                $checker($value, $name);
                self::mergeLogConfig($logConfig, $parts, $value);
            } else {
                $checker([self::ROOT => $value], $name);
                self::assignLogConfig($logConfig, $parts, $value);
            }
        }

        return $logConfig;
    }

    /**
     * 递归校验命名空间配置树：__root 叶子交给 $checkLeaf，中间节点必须是数组.
     *
     * @param array<mixed>                  $config
     * @param callable(mixed, string): void $checkLeaf
     * @param string                        $kind      错误信息里的配置类型名
     */
    private static function validateConfigTree(array $config, string $prefix, callable $checkLeaf, string $kind): void
    {
        foreach ($config as $item => $value) {
            if (!is_string($item)) {
                throw new \InvalidArgumentException(ucfirst($kind).' should only contain string key');
            }
            if (self::ROOT === $item) {
                $checkLeaf($value, $prefix.'.'.$item);
            } elseif (is_array($value)) {
                self::validateConfigTree($value, $prefix.'.'.$item, $checkLeaf, $kind);
            } else {
                throw new \InvalidArgumentException('Invalid '.$kind.' config');
            }
        }
    }

    /**
     * @param array<mixed> $logLevels
     */
    private function validateLogLevels(array $logLevels, string $prefix): void
    {
        self::validateConfigTree($logLevels, $prefix, static function (mixed $level, string $path): void {
            if (!is_string($level) || !self::isValidLogLevel($level)) {
                $levelText = is_scalar($level) ? (string) $level : get_debug_type($level);
                throw new \InvalidArgumentException("Invalid log level '{$levelText}' for '{$path}'");
            }
        }, 'log level');
    }

    /**
     * @param array<mixed> $logNames
     */
    private function validateLogNames(array $logNames, string $prefix): void
    {
        self::validateConfigTree($logNames, $prefix, function (mixed $name, string $path): void {
            if (!is_string($name) || !isset($this->loggers[$name])) {
                $nameText = is_scalar($name) ? (string) $name : get_debug_type($name);
                throw new \InvalidArgumentException("Invalid log name '{$nameText}' for '{$path}'");
            }
        }, 'log name');
    }

    /**
     * 级别名与 Monolog 一致：大小写不敏感，未知级别无效.
     */
    private static function isValidLogLevel(string $level): bool
    {
        try {
            // @phpstan-ignore argument.type (fromName 的 @param 是字面量联合，未知值由 match 抛 UnhandledMatchError)
            Level::fromName($level);

            return true;
        } catch (\UnhandledMatchError) {
            return false;
        }
    }

    /**
     * Creates and validates all logger instances from configuration.
     *
     * @param array<mixed> $loggers Array of logger configurations indexed by logger name
     *
     * @throws \InvalidArgumentException if logger name is invalid or configuration is malformed
     */
    private function createLoggers(array $loggers): void
    {
        foreach ($loggers as $name => $logConfig) {
            if (!is_string($name) || empty($name)) {
                throw new \InvalidArgumentException('Logger name must be a non-empty string');
            }

            if (!is_array($logConfig)) {
                throw new \InvalidArgumentException("Logger config for '$name' must be an array");
            }

            try {
                $this->loggers[$name] = $this->createLogger($logConfig);
            } catch (\InvalidArgumentException $e) {
                throw new \InvalidArgumentException("Invalid logger config for '$name': ".$e->getMessage(), 0, $e);
            }
        }
    }

    /**
     * 把级别名称解析为 Monolog 级别值.
     *
     * 与 Monolog Level::fromName 一致：大小写不敏感（'DEBUG'/'debug'/'Debug' 等价），
     * 未知级别抛出 InvalidArgumentException——原先经由 Monolog\Logger 常量查找，
     * 会把 Monolog 内部常量（如 API=3）当作级别并静默落为 ERROR.
     *
     * @return 100|200|250|300|400|500|550|600
     *
     * @throws \InvalidArgumentException if the log level name is invalid
     */
    private function parseLogLevel(string $level): int
    {
        try {
            // @phpstan-ignore argument.type (fromName 的 @param 是字面量联合，未知值由 match 抛 UnhandledMatchError)
            return Level::fromName($level)->value;
        } catch (\UnhandledMatchError) {
            throw new \InvalidArgumentException("Invalid log level '".strtoupper($level)."'");
        }
    }

    /**
     * Creates a Monolog logger instance from configuration settings.
     *
     * @param array<mixed> $settings Logger configuration settings
     *
     * @return LoggerInterface The configured logger instance
     *
     * @throws \InvalidArgumentException if configuration is invalid
     */
    private function createLogger(array $settings): LoggerInterface
    {
        $name = $settings['name'] ?? 'unnamed';
        $level = $settings['level'] ?? 'error';
        $logger = new \Monolog\Logger(is_string($name) ? $name : 'unnamed');
        // disable infinite logging loops, because coroutine reenter addRecord function
        $logger->useLoggingLoopDetection(false);
        $logLevel = $this->parseLogLevel(is_string($level) ? $level : 'error');

        if (!empty($settings['console'])) {
            $logger->pushHandler(new StreamHandler('php://stderr', $logLevel));
        }
        if (isset($settings['file']) && is_string($settings['file'])) {
            $rotate = $settings['rotate'] ?? null;
            $logger->pushHandler($this->createFileHandler($settings['file'], $logLevel, is_int($rotate) ? $rotate : null));
        }
        $handlers = $settings['handlers'] ?? null;
        if (is_array($handlers)) {
            foreach ($handlers as $handlerSetting) {
                if (is_array($handlerSetting) && !empty($handlerSetting['handler'])) {
                    $logger->pushHandler($this->createHandler($handlerSetting));
                } else {
                    throw new \InvalidArgumentException('handler is required');
                }
            }
        }
        if (isset($settings['processors']) && is_array($settings['processors'])) {
            foreach ($settings['processors'] as $processor) {
                if (!is_string($processor) && !is_array($processor)) {
                    // 非法条目不能静默丢弃（与 handlers 分支抛 'handler is required' 一致），
                    // 否则配置笔误没有任何提示
                    throw new \InvalidArgumentException('Processor definition must be a class name or a config array');
                }
                $processorObject = $this->createObject($processor);
                if (!is_callable($processorObject)) {
                    throw new \InvalidArgumentException(sprintf('Processor %s is not callable', get_debug_type($processorObject)));
                }
                $logger->pushProcessor($processorObject);
            }
        }

        return $logger;
    }

    /**
     * Creates a file or rotating file handler with directory validation.
     *
     * @param string                          $logFile  The path to the log file
     * @param 100|200|250|300|400|500|550|600 $logLevel The Monolog log level
     * @param int|null                        $maxFiles Maximum number of files to keep (for rotating handler), or null for non-rotating
     *
     * @return StreamHandler|RotatingFileHandler The file handler instance
     *
     * @throws \InvalidArgumentException if directory cannot be created or is not writable
     */
    private function createFileHandler(string $logFile, int $logLevel, ?int $maxFiles = null): StreamHandler
    {
        $logDir = dirname($logFile);
        if (!is_dir($logDir)) {
            if (!@mkdir($logDir, 0775, true) && !is_dir($logDir)) {
                throw new \InvalidArgumentException("Cannot create log directory: $logDir");
            }
        }
        if (!is_writable($logDir)) {
            throw new \InvalidArgumentException("Log directory is not writable: $logDir");
        }

        if (null !== $maxFiles) {
            return new RotatingFileHandler($logFile, $maxFiles, $logLevel);
        }

        return new StreamHandler($logFile, $logLevel);
    }

    /**
     * @param array<mixed> $handlerSetting
     */
    private function createHandler(array $handlerSetting): HandlerInterface
    {
        $handlerDefinition = $handlerSetting['handler'] ?? null;
        if (!is_string($handlerDefinition) && !is_array($handlerDefinition)) {
            throw new \InvalidArgumentException('Invalid handler config');
        }
        /** @var HandlerInterface $handler */
        $handler = $this->createObject($handlerDefinition);
        if (isset($handlerSetting['formatter']) && $handler instanceof FormattableHandlerInterface) {
            $formatterDefinition = $handlerSetting['formatter'];
            /** @var FormatterInterface $formatter */
            $formatter = $this->createObject(is_string($formatterDefinition) || is_array($formatterDefinition) ? $formatterDefinition : []);
            $handler->setFormatter($formatter);
        }

        return $handler;
    }

    /**
     * @param array<mixed> $definition
     */
    private function createObject(string|array $definition): mixed
    {
        if (is_string($definition)) {
            return $this->container->get($definition);
        }
        if (isset($definition['class'])) {
            $class = $definition['class'];
            if (!is_string($class)) {
                throw new \InvalidArgumentException('Invalid handler class');
            }
            $args = $definition['constructor'] ?? [];
            if (!is_array($args)) {
                $args = [];
            }
            if (!empty($args) && !isset($args[0])) {
                /** @var class-string $class */
                $args = $this->resolveConstructorParameters($class, $args);
            }

            return new $class(...$args);
        }
        throw new \InvalidArgumentException('Invalid config');
    }

    /**
     * @param class-string $class
     * @param array<mixed> $args
     *
     * @return array<mixed>
     */
    private function resolveConstructorParameters(string $class, array $args): array
    {
        $reflectionClass = new \ReflectionClass($class);
        $parameters = [];
        $constructor = $reflectionClass->getConstructor();
        if (isset($constructor)) {
            foreach ($constructor->getParameters() as $parameter) {
                if (array_key_exists($parameter->getName(), $args)) {
                    $parameters[] = $args[$parameter->getName()];
                } elseif ($parameter->isOptional()) {
                    $parameters[] = $parameter->getDefaultValue();
                } else {
                    throw new \InvalidArgumentException("Parameter '{$parameter->getName()}' of $class constructor is required. ".'Available parameters: '.implode(', ', array_keys($args)));
                }
            }
        }

        return $parameters;
    }
}
