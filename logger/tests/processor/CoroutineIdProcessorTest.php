<?php

declare(strict_types=1);

namespace kuiper\logger\processor;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use PHPUnit\Framework\TestCase;

class CoroutineIdProcessorTest extends TestCase
{
    public function testImplementsProcessorInterface(): void
    {
        $processor = new CoroutineIdProcessor();

        $this->assertInstanceOf(ProcessorInterface::class, $processor);
    }

    public function testAddsProcessId(): void
    {
        $processor = new CoroutineIdProcessor();
        $record = new LogRecord(
            new \DateTimeImmutable(),
            'test',
            \Monolog\Level::Debug,
            'Test message',
            [],  // context
            []   // extra
        );

        $result = $processor($record);

        $this->assertInstanceOf(LogRecord::class, $result);
        $this->assertArrayHasKey('pid', $result->extra);
        $this->assertIsInt($result->extra['pid']);
        $this->assertGreaterThan(0, $result->extra['pid']);
    }

    public function testGetReturnsArrayWithPid(): void
    {
        $processor = new CoroutineIdProcessor();
        $result = $processor->get();

        $this->assertIsArray($result);
        $this->assertArrayHasKey('pid', $result);
        $this->assertIsInt($result['pid']);
        $this->assertSame(getmypid(), $result['pid']);
    }

    public function testGetFiltersNullValues(): void
    {
        $processor = new CoroutineIdProcessor();
        $result = $processor->get();

        // 验证没有 null 值
        foreach ($result as $value) {
            $this->assertNotNull($value, 'Result should not contain null values');
        }
    }

    public function testAddsProcessIdToRecordExtra(): void
    {
        $processor = new CoroutineIdProcessor();
        $record = $this->createLogRecord();

        $result = $processor($record);

        $this->assertArrayHasKey('pid', $result->extra);
        $this->assertSame(getmypid(), $result->extra['pid']);
    }

    public function testPreservesExistingExtraData(): void
    {
        $processor = new CoroutineIdProcessor();
        $record = $this->createLogRecord(['existing_key' => 'existing_value']);

        $result = $processor($record);

        $this->assertArrayHasKey('existing_key', $result->extra);
        $this->assertSame('existing_value', $result->extra['existing_key']);
        $this->assertArrayHasKey('pid', $result->extra);
    }

    public function testProcessIdIsInteger(): void
    {
        $processor = new CoroutineIdProcessor();
        $result = $processor->get();

        $this->assertIsInt($result['pid']);
    }

    public function testProcessIdIsPositive(): void
    {
        $processor = new CoroutineIdProcessor();
        $result = $processor->get();

        $this->assertGreaterThan(0, $result['pid']);
    }

    public function testGetReturnsArray(): void
    {
        $processor = new CoroutineIdProcessor();
        $result = $processor->get();

        $this->assertIsArray($result);
    }

    public function testInvokeReturnsLogRecord(): void
    {
        $processor = new CoroutineIdProcessor();
        $record = $this->createLogRecord();

        $result = $processor($record);

        $this->assertInstanceOf(LogRecord::class, $result);
    }

    public function testMultipleCallsReturnSamePid(): void
    {
        $processor = new CoroutineIdProcessor();
        $result1 = $processor->get();
        $result2 = $processor->get();

        $this->assertSame($result1['pid'], $result2['pid']);
    }

    public function testInvokeIsCallable(): void
    {
        $processor = new CoroutineIdProcessor();

        $this->assertIsCallable($processor);
    }

    public function testHandlesEmptyExtra(): void
    {
        $processor = new CoroutineIdProcessor();
        $record = $this->createLogRecord();

        $result = $processor($record);

        $this->assertNotEmpty($result->extra);
    }

    public function testHandlesMultipleProcessors(): void
    {
        $processor = new CoroutineIdProcessor();
        $record = $this->createLogRecord(['key1' => 'value1']);

        $result1 = $processor($record);
        $result2 = $processor($result1);

        $this->assertArrayHasKey('pid', $result2->extra);
        $this->assertArrayHasKey('key1', $result2->extra);
        // pid 不应该重复添加
        // 在协程环境下,会有 pid 和 cid 两个字段,加上 key1 共 3 个
        // 在非协程环境下,只有 pid 一个字段,加上 key1 共 2 个
        if (\kuiper\swoole\coroutine\Coroutine::isEnabled()) {
            $this->assertCount(3, $result2->extra); // pid, cid, key1
            $this->assertArrayHasKey('cid', $result2->extra);
        } else {
            $this->assertCount(2, $result2->extra); // pid, key1
        }
    }

    /**
     * 创建一个 LogRecord 用于测试
     */
    private function createLogRecord(array $extra = []): LogRecord
    {
        return new LogRecord(
            new \DateTimeImmutable(),
            'test',
            \Monolog\Level::Debug,
            'Test message',
            [],  // context
            $extra  // extra
        );
    }

    public function testWithDifferentLogLevels(): void
    {
        $processor = new CoroutineIdProcessor();
        $levels = [
            \Monolog\Level::Debug,
            \Monolog\Level::Info,
            \Monolog\Level::Warning,
            \Monolog\Level::Error,
        ];

        foreach ($levels as $level) {
            $record = new LogRecord(
                new \DateTimeImmutable(),
                'test',
                $level,
                'Test message',
                [],  // context
                []   // extra
            );

            $result = $processor($record);

            $this->assertArrayHasKey('pid', $result->extra);
        }
    }

    public function testProcessorDoesNotModifyMessage(): void
    {
        $processor = new CoroutineIdProcessor();
        $record = $this->createLogRecord();
        $originalMessage = $record->message;

        $result = $processor($record);

        $this->assertSame($originalMessage, $result->message);
    }

    public function testProcessorDoesNotModifyLevel(): void
    {
        $processor = new CoroutineIdProcessor();
        $record = $this->createLogRecord();
        $originalLevel = $record->level;

        $result = $processor($record);

        $this->assertSame($originalLevel, $result->level);
    }

    public function testProcessorDoesNotModifyChannel(): void
    {
        $processor = new CoroutineIdProcessor();
        $record = $this->createLogRecord();
        $originalChannel = $record->channel;

        $result = $processor($record);

        $this->assertSame($originalChannel, $result->channel);
    }

    public function testGetDoesNotThrowException(): void
    {
        $processor = new CoroutineIdProcessor();

        $this->expectNotToPerformAssertions();

        $processor->get();
    }

    public function testInvokeDoesNotThrowException(): void
    {
        $processor = new CoroutineIdProcessor();
        $record = $this->createLogRecord();

        $this->expectNotToPerformAssertions();

        $processor($record);
    }

    public function testProcessorIdMatchesSystemPid(): void
    {
        $processor = new CoroutineIdProcessor();
        $result = $processor->get();
        $systemPid = getmypid();

        $this->assertSame($systemPid, $result['pid']);
    }
}
