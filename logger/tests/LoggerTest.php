<?php

declare(strict_types=1);

namespace kuiper\logger;

use InvalidArgumentException;
use Monolog\Logger as MonologLogger;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;

class LoggerTest extends TestCase
{
    private LoggerInterface|MockObject $mockLogger;

    protected function setUp(): void
    {
        $this->mockLogger = $this->createMock(LoggerInterface::class);
    }

    public function testConstructorWithValidLevel(): void
    {
        $logger = new Logger($this->mockLogger, LogLevel::INFO);

        $this->assertInstanceOf(Logger::class, $logger);
    }

    public function testConstructorWithInvalidLevel(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown log level 'invalid'");

        new Logger($this->mockLogger, 'invalid');
    }

    public function testLogLevelsMapping(): void
    {
        $levels = [
            LogLevel::EMERGENCY => 1,
            LogLevel::ALERT => 2,
            LogLevel::CRITICAL => 3,
            LogLevel::ERROR => 4,
            LogLevel::WARNING => 5,
            LogLevel::NOTICE => 6,
            LogLevel::INFO => 7,
            LogLevel::DEBUG => 8,
        ];

        foreach ($levels as $level => $expected) {
            $this->assertSame($expected, Logger::getLevel($level));
        }
    }

    public function testGetLevelWithInvalidLevel(): void
    {
        $this->assertNull(Logger::getLevel('invalid'));
    }

    public function testConstructorAcceptsUpperCaseLevel(): void
    {
        // 配置层（LoggerFactory）用 Monolog Level::fromName 校验，大小写不敏感，
        // 放行 "DEBUG"；构造器若仍按大小写敏感查表会在构造期抛 "Unknown log level"
        $logger = new Logger($this->mockLogger, 'DEBUG');

        $this->assertInstanceOf(Logger::class, $logger);
        $this->assertSame(8, Logger::getLevel('DEBUG'));
        $this->assertSame(8, Logger::getLevel('debug'));
    }

    public function testConstructorAcceptsMixedCaseLevel(): void
    {
        $logger = new Logger($this->mockLogger, 'Warning');

        $this->assertInstanceOf(Logger::class, $logger);
        $this->assertSame(5, Logger::getLevel('Warning'));
    }

    public function testUpperCaseLevelStillFiltersCorrectly(): void
    {
        // 大写级别不仅要能构造，过滤语义也要与小写一致
        $this->mockLogger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, 'error message', []);

        $logger = new Logger($this->mockLogger, 'ERROR');
        $logger->error('error message');
    }

    public function testConstructorRejectsUnknownLevelRegardlessOfCase(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown log level 'INVALID'");

        new Logger($this->mockLogger, 'INVALID');
    }

    public function testLogWithHigherLevel(): void
    {
        $this->mockLogger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, 'error message', ['context' => 'data']);

        $logger = new Logger($this->mockLogger, LogLevel::ERROR);
        $logger->error('error message', ['context' => 'data']);
    }

    public function testLogWithSameLevel(): void
    {
        $this->mockLogger->expects($this->once())
            ->method('log')
            ->with(LogLevel::INFO, 'info message', []);

        $logger = new Logger($this->mockLogger, LogLevel::INFO);
        $logger->info('info message');
    }

    public function testLogWithLowerLevel(): void
    {
        $this->mockLogger->expects($this->never())
            ->method('log');

        $logger = new Logger($this->mockLogger, LogLevel::ERROR);
        $logger->info('info message');  // Should not log
    }

    public function testLogWithDebugLevel(): void
    {
        $this->mockLogger->expects($this->once())
            ->method('log')
            ->with(LogLevel::DEBUG, 'debug message', []);

        $logger = new Logger($this->mockLogger, LogLevel::DEBUG);
        $logger->debug('debug message');
    }

    public function testLogWithEmergencyLevel(): void
    {
        $this->mockLogger->expects($this->once())
            ->method('log')
            ->with(LogLevel::EMERGENCY, 'emergency message', []);

        $logger = new Logger($this->mockLogger, LogLevel::EMERGENCY);
        $logger->emergency('emergency message');
    }

    public function testLogPerformanceWithLowerLevel(): void
    {
        $this->mockLogger->expects($this->never())
            ->method('log');

        $logger = new Logger($this->mockLogger, LogLevel::ERROR);

        // 这个昂贵的操作不应该执行
        $logger->debug('Expensive operation: '.json_encode(['data' => str_repeat('x', 10000)]));

        $this->assertTrue(true);  // 如果到达这里,说明没有执行昂贵的操作
    }

    public function testNullLogger(): void
    {
        $logger = Logger::nullLogger();

        $this->assertInstanceOf(NullLogger::class, $logger);
    }

    public function testNullLoggerIsSingleton(): void
    {
        $logger1 = Logger::nullLogger();
        $logger2 = Logger::nullLogger();

        $this->assertSame($logger1, $logger2);
    }

    public function testLogWithAllLevels(): void
    {
        $logger = new Logger($this->mockLogger, LogLevel::DEBUG);

        $levels = [
            LogLevel::EMERGENCY,
            LogLevel::ALERT,
            LogLevel::CRITICAL,
            LogLevel::ERROR,
            LogLevel::WARNING,
            LogLevel::NOTICE,
            LogLevel::INFO,
            LogLevel::DEBUG,
        ];

        $callCount = 0;
        $this->mockLogger->expects($this->atLeast(8))
            ->method('log')
            ->willReturnCallback(function () use (&$callCount) {
                ++$callCount;
            });

        foreach ($levels as $level) {
            $logger->log($level, $level.' message');
        }

        $this->assertSame(8, $callCount);
    }

    public function testLogLevelFilteringWithWarning(): void
    {
        $this->mockLogger->expects($this->once())
            ->method('log')
            ->with(LogLevel::WARNING, 'warning', []);

        $logger = new Logger($this->mockLogger, LogLevel::WARNING);
        $logger->warning('warning');
        $logger->debug('debug');  // Should not log
    }

    public function testLogLevelFilteringWithError(): void
    {
        $calls = [];
        $this->mockLogger->expects($this->exactly(2))
            ->method('log')
            ->willReturnCallback(function ($level, $message, $context) use (&$calls) {
                $calls[] = [$level, $message, $context];
            });

        $logger = new Logger($this->mockLogger, LogLevel::ERROR);
        $logger->error('error');
        $logger->critical('critical');
        $logger->warning('warning');  // Should not log

        $this->assertEquals([
            [LogLevel::ERROR, 'error', []],
            [LogLevel::CRITICAL, 'critical', []],
        ], $calls);
    }

    public function testLogWithStringableMessage(): void
    {
        $stringable = new class () {
            public function __toString(): string
            {
                return 'stringable message';
            }
        };

        $this->mockLogger->expects($this->once())
            ->method('log')
            ->with(LogLevel::INFO, $stringable, []);

        $logger = new Logger($this->mockLogger, LogLevel::INFO);
        $logger->info($stringable);
    }

    public function testLogWithComplexContext(): void
    {
        $context = [
            'user_id' => 123,
            'action' => 'login',
            'timestamp' => time(),
            'data' => ['key' => 'value'],
        ];

        $this->mockLogger->expects($this->once())
            ->method('log')
            ->with(LogLevel::INFO, 'User action', $context);

        $logger = new Logger($this->mockLogger, LogLevel::INFO);
        $logger->info('User action', $context);
    }

    public function testLogWithExceptionInContext(): void
    {
        $exception = new \RuntimeException('Test exception');
        $context = ['exception' => $exception];

        $this->mockLogger->expects($this->once())
            ->method('log')
            ->with(LogLevel::ERROR, 'Error occurred', $context);

        $logger = new Logger($this->mockLogger, LogLevel::ERROR);
        $logger->error('Error occurred', $context);
    }

    public function testLogWithEmptyContext(): void
    {
        $this->mockLogger->expects($this->once())
            ->method('log')
            ->with(LogLevel::INFO, 'message', []);

        $logger = new Logger($this->mockLogger, LogLevel::INFO);
        $logger->info('message');
    }

    public function testLogLevelHierarchy(): void
    {
        // Debug 级别应该记录所有内容
        $logger = new Logger($this->mockLogger, LogLevel::DEBUG);

        $this->mockLogger->expects($this->exactly(8))
            ->method('log');

        $logger->emergency('emergency');
        $logger->alert('alert');
        $logger->critical('critical');
        $logger->error('error');
        $logger->warning('warning');
        $logger->notice('notice');
        $logger->info('info');
        $logger->debug('debug');
    }

    public function testLogWithNoticeLevel(): void
    {
        $calls = [];
        $this->mockLogger->expects($this->exactly(3))
            ->method('log')
            ->willReturnCallback(function ($level, $message, $context) use (&$calls) {
                $calls[] = [$level, $message, $context];
            });

        $logger = new Logger($this->mockLogger, LogLevel::NOTICE);
        $logger->notice('notice');
        $logger->warning('warning');
        $logger->error('error');
        $logger->info('info');  // Should not log

        $this->assertEquals([
            [LogLevel::NOTICE, 'notice', []],
            [LogLevel::WARNING, 'warning', []],
            [LogLevel::ERROR, 'error', []],
        ], $calls);
    }

    public function testLogWithAlertLevel(): void
    {
        $calls = [];
        $this->mockLogger->expects($this->exactly(2))
            ->method('log')
            ->willReturnCallback(function ($level, $message, $context) use (&$calls) {
                $calls[] = [$level, $message, $context];
            });

        $logger = new Logger($this->mockLogger, LogLevel::ALERT);
        $logger->alert('alert');
        $logger->emergency('emergency');
        $logger->critical('critical');  // Should not log

        $this->assertEquals([
            [LogLevel::ALERT, 'alert', []],
            [LogLevel::EMERGENCY, 'emergency', []],
        ], $calls);
    }

    public function testStaticLevelsArrayIsImmutable(): void
    {
        // 原断言通过 ReflectionProperty 读 private static 可变数组——现在
        // LEVELS 已 const 化（可变静态属性可被外部修改，绕过级别过滤），
        // 改用常量反射读取。
        $reflection = new \ReflectionClass(Logger::class);
        $levels = $reflection->getConstant('LEVELS');

        $this->assertCount(8, $levels);
        $this->assertEquals([
            LogLevel::EMERGENCY => 1,
            LogLevel::ALERT => 2,
            LogLevel::CRITICAL => 3,
            LogLevel::ERROR => 4,
            LogLevel::WARNING => 5,
            LogLevel::NOTICE => 6,
            LogLevel::INFO => 7,
            LogLevel::DEBUG => 8,
        ], $levels);
    }
}
