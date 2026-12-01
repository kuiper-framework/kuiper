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

use Monolog\Level;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;

class Logger extends AbstractLogger
{
    /**
     * @var array<string, int>
     */
    private const LEVELS = [
        LogLevel::EMERGENCY => 1,
        LogLevel::ALERT => 2,
        LogLevel::CRITICAL => 3,
        LogLevel::ERROR => 4,
        LogLevel::WARNING => 5,
        LogLevel::NOTICE => 6,
        LogLevel::INFO => 7,
        LogLevel::DEBUG => 8,
    ];

    /**
     * @var int
     */
    private int $logLevel;

    private static NullLogger $NULL_LOGGER;

    public function __construct(private readonly LoggerInterface $logger, string $logLevel)
    {
        $normalized = self::normalizeLevelName($logLevel);
        if (null === $normalized) {
            throw new \InvalidArgumentException("Unknown log level '$logLevel'");
        }
        $this->logLevel = self::LEVELS[$normalized];
    }

    /**
     * 把级别名归一化为 PSR-3 级别名；未知级别返回 null.
     *
     * 与 Monolog 的 Level::fromName 保持一致（大小写不敏感）：配置层
     * （LoggerFactory）用 Level::fromName 校验并放行大写级别名，若这里
     * 仍按大小写敏感查表，logging.level=DEBUG 会在构造期抛
     * "Unknown log level"。
     */
    private static function normalizeLevelName(string $level): ?string
    {
        try {
            // @phpstan-ignore argument.type (fromName 的 @param 是字面量联合，未知值由 match 抛 UnhandledMatchError)
            return Level::fromName($level)->toPsrLogLevel();
        } catch (\UnhandledMatchError) {
            return null;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if (self::resolveLevelValue($level) <= $this->logLevel) {
            $this->logger->log($level, $message, $context);
        }
    }

    /**
     * 把 PSR-3 级别名或 Monolog 级别（Level 枚举/int）归一化为 1..8.
     *
     * 未知/非法级别按 0（最高优先级）处理，始终记录——不能因为级别类型
     * 不是字符串就绕过级别过滤把日志全部放行（0 <= 任意 logLevel）。
     */
    private static function resolveLevelValue(mixed $level): int
    {
        if ($level instanceof Level) {
            return self::LEVELS[strtolower($level->getName())] ?? 0;
        }
        if (is_int($level) && null !== ($monologLevel = Level::tryFrom($level))) {
            return self::LEVELS[strtolower($monologLevel->getName())] ?? 0;
        }

        return is_string($level) && isset(self::LEVELS[$level]) ? self::LEVELS[$level] : 0;
    }

    public static function getLevel(string $level): ?int
    {
        $normalized = self::normalizeLevelName($level);

        return null === $normalized ? null : (self::LEVELS[$normalized] ?? null);
    }

    public static function nullLogger(): LoggerInterface
    {
        return self::$NULL_LOGGER ??= new NullLogger();
    }
}
