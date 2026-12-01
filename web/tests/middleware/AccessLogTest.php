<?php

declare(strict_types=1);

namespace kuiper\web\test\middleware;

use kuiper\web\logging\LogContext;
use kuiper\web\logging\LogFormatterInterface;
use kuiper\web\middleware\AccessLog;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

class AccessLogTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    public function testProcessWithDefaultSampleRate()
    {
        $formatter = \Mockery::mock(LogFormatterInterface::class);
        $formatter->shouldReceive('format')
            ->with(\Mockery::type(LogContext::class))
            ->andReturn(['message'])
            ->once();

        $logger = \Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('info')->with('message')->once();

        $middleware = new AccessLog(
            $formatter,
            null,
            1.0 // 100% 采样率
        );
        $middleware->setLogger($logger);

        $request = $this->createMock(ServerRequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($response);

        $result = $middleware->process($request, $handler);
        $this->assertSame($response, $result);
    }

    public function testProcessWithZeroSampleRate()
    {
        $formatter = \Mockery::mock(LogFormatterInterface::class);
        $formatter->shouldReceive('format')
            ->with(\Mockery::type(LogContext::class))
            ->andReturn(['message'])
            ->never();

        $logger = \Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('info')->with(\Mockery::any())->never();

        $middleware = new AccessLog(
            $formatter,
            null,
            0.0 // 0% 采样率
        );
        // 必须注入 logger：middleware 的 logger 为 null 时，即便实现错误地
        // 记录了日志，never() 断言也无从察觉（null 静默吞掉调用）
        $middleware->setLogger($logger);

        $request = $this->createMock(ServerRequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($response);

        $result = $middleware->process($request, $handler);
        $this->assertSame($response, $result);
    }

    public function testProcessWithRequestFilter()
    {
        $formatter = \Mockery::mock(LogFormatterInterface::class);
        $formatter->shouldReceive('format')
            ->with(\Mockery::type(LogContext::class))
            ->andReturn(['message'])
            ->never();

        $logger = \Mockery::mock(LoggerInterface::class);

        $filterCalled = false;
        $filter = function ($request, $response) use (&$filterCalled) {
            $filterCalled = true;

            return false; // 不记录日志
        };

        $middleware = new AccessLog(
            $formatter,
            $filter,
            1.0
        );

        $request = $this->createMock(ServerRequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($response);

        $result = $middleware->process($request, $handler);
        $this->assertSame($response, $result);
        $this->assertTrue($filterCalled, 'Filter should be called');
    }

    public function testProcessWithValidSampleRate()
    {
        $formatter = \Mockery::mock(LogFormatterInterface::class);
        $formatter->shouldReceive('format')
            ->with(\Mockery::type(LogContext::class))
            ->andReturn(['message']);

        $logger = \Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('info')->with('message');

        $middleware = new AccessLog(
            $formatter,
            null,
            0.5 // 50% 采样率
        );
        $middleware->setLogger($logger);

        $request = $this->createMock(ServerRequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($response);

        $result = $middleware->process($request, $handler);
        $this->assertSame($response, $result);
    }

    public function testConstructWithInvalidSampleRate()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('sampleRate must be between 0.0 and 1.0');

        $formatter = \Mockery::mock(LogFormatterInterface::class);
        new AccessLog($formatter, null, 1.5);
    }

    public function testConstructWithNegativeSampleRate()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('sampleRate must be between 0.0 and 1.0');

        $formatter = \Mockery::mock(LogFormatterInterface::class);
        new AccessLog($formatter, null, -0.1);
    }

    public function testShouldSampleBoundaryConditions()
    {
        $formatter = \Mockery::mock(LogFormatterInterface::class);
        $formatter->shouldReceive('format')->with(\Mockery::any())->andReturn(['test']);

        // 测试采样率边界
        $testCases = [
            [0.0, false], // 0% 采样率
            [1.0, true],  // 100% 采样率
        ];

        foreach ($testCases as [$sampleRate, $shouldLog]) {
            // 每轮使用独立的 logger mock：Prophecy 中同一个 prophecy 的多次
            // should()/shouldNotBeCalled() 会相互覆盖，只有最后一次断言生效；
            // 这里拆成独立 mock，才能对每一轮独立断言"该轮是否记录日志"
            $logger = \Mockery::mock(LoggerInterface::class);
            if ($shouldLog) {
                $logger->shouldReceive('info')->with('test')->atLeast()->once();
            } else {
                $logger->shouldReceive('info')->with('test')->never();
            }

            $middleware = new AccessLog(
                $formatter,
                null,
                $sampleRate
            );

            $request = $this->createMock(ServerRequestInterface::class);
            $response = $this->createMock(ResponseInterface::class);
            $handler = $this->createMock(RequestHandlerInterface::class);
            $handler->method('handle')->willReturn($response);

            $middleware->setLogger($logger);
            $middleware->process($request, $handler);
        }
    }
}
