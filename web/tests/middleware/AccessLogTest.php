<?php

declare(strict_types=1);

namespace kuiper\web\test\middleware;

use kuiper\web\logging\LogContext;
use kuiper\web\logging\LogFormatterInterface;
use kuiper\web\middleware\AccessLog;
use PHPUnit\Framework\TestCase;
use Prophecy\PhpUnit\ProphecyTrait;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

class AccessLogTest extends TestCase
{
    use ProphecyTrait;

    public function testProcessWithDefaultSampleRate()
    {
        $formatter = $this->prophesize(LogFormatterInterface::class);
        $formatter->format(\Prophecy\Argument::type(LogContext::class))
            ->willReturn(['message'])
            ->shouldBeCalledOnce();

        $logger = $this->prophesize(LoggerInterface::class);
        $logger->info('message')->shouldBeCalledOnce();

        $middleware = new AccessLog(
            $formatter->reveal(),
            null,
            1.0 // 100% 采样率
        );
        $middleware->setLogger($logger->reveal());

        $request = $this->createMock(ServerRequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($response);

        $result = $middleware->process($request, $handler);
        $this->assertSame($response, $result);
    }

    public function testProcessWithZeroSampleRate()
    {
        $formatter = $this->prophesize(LogFormatterInterface::class);
        $formatter->format(\Prophecy\Argument::type(LogContext::class))
            ->willReturn(['message'])
            ->shouldNotBeCalled();

        $logger = $this->prophesize(LoggerInterface::class);
        $logger->info(\Prophecy\Argument::any())->shouldNotBeCalled();

        $middleware = new AccessLog(
            $formatter->reveal(),
            null,
            0.0 // 0% 采样率
        );

        $request = $this->createMock(ServerRequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($response);

        $result = $middleware->process($request, $handler);
        $this->assertSame($response, $result);
    }

    public function testProcessWithRequestFilter()
    {
        $formatter = $this->prophesize(LogFormatterInterface::class);
        $formatter->format(\Prophecy\Argument::type(LogContext::class))
            ->willReturn(['message'])
            ->shouldNotBeCalled();

        $logger = $this->prophesize(LoggerInterface::class);

        $filterCalled = false;
        $filter = function ($request, $response) use (&$filterCalled) {
            $filterCalled = true;
            return false; // 不记录日志
        };

        $middleware = new AccessLog(
            $formatter->reveal(),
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
        $formatter = $this->prophesize(LogFormatterInterface::class);
        $formatter->format(\Prophecy\Argument::type(LogContext::class))
            ->willReturn(['message']);

        $logger = $this->prophesize(LoggerInterface::class);
        $logger->info('message');

        $middleware = new AccessLog(
            $formatter->reveal(),
            null,
            0.5 // 50% 采样率
        );
        $middleware->setLogger($logger->reveal());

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

        $formatter = $this->prophesize(LogFormatterInterface::class);
        new AccessLog($formatter->reveal(), null, 1.5);
    }

    public function testConstructWithNegativeSampleRate()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('sampleRate must be between 0.0 and 1.0');

        $formatter = $this->prophesize(LogFormatterInterface::class);
        new AccessLog($formatter->reveal(), null, -0.1);
    }

    public function testShouldSampleBoundaryConditions()
    {
        $formatter = $this->prophesize(LogFormatterInterface::class);
        $formatter->format(\Prophecy\Argument::any())->willReturn(['test']);

        $logger = $this->prophesize(LoggerInterface::class);

        // 测试采样率边界
        $testCases = [
            [0.0, false], // 0% 采样率
            [1.0, true],  // 100% 采样率
        ];

        foreach ($testCases as [$sampleRate, $shouldLog]) {
            $middleware = new AccessLog(
                $formatter->reveal(),
                null,
                $sampleRate
            );

            $request = $this->createMock(ServerRequestInterface::class);
            $response = $this->createMock(ResponseInterface::class);
            $handler = $this->createMock(RequestHandlerInterface::class);
            $handler->method('handle')->willReturn($response);

            if ($shouldLog) {
                $logger->info('test')->shouldBeCalled();
            } else {
                $logger->info('test')->shouldNotBeCalled();
            }

            $middleware->setLogger($logger->reveal());
            $middleware->process($request, $handler);
        }
    }
}
