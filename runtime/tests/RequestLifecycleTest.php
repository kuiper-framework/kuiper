<?php

declare(strict_types=1);

namespace kuiper\runtime\tests;

use kuiper\runtime\event\RequestFinished;
use kuiper\runtime\event\RequestStarted;
use kuiper\runtime\Psr15Runner;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 请求生命周期事件：三种 runtime 共用的语义由 Psr15Runner 代表验证.
 */
class RequestLifecycleTest extends TestCase
{
    public function testDispatchesStartedAndFinishedOnSuccess(): void
    {
        $events = [];
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $event) use (&$events): void {
            $events[] = $event;
        });

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($this->response(200));

        $runner = new Psr15Runner($handler, $this->requestCreator(), $dispatcher);
        $runner->run();

        $this->assertCount(2, $events);
        $this->assertInstanceOf(RequestStarted::class, $events[0]);
        $this->assertInstanceOf(RequestFinished::class, $events[1]);
        $this->assertSame('php', $events[0]->getRuntime());
        $this->assertSame('php', $events[1]->getRuntime());
        $this->assertFalse($events[1]->isFailed());
        $this->assertNotNull($events[1]->getResponse());
        $this->assertNull($events[1]->getException());
        $this->assertGreaterThanOrEqual(0.0, $events[1]->getDuration());
    }

    public function testDispatchesFinishedWithExceptionOnFailure(): void
    {
        $events = [];
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $event) use (&$events): void {
            $events[] = $event;
        });

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new \RuntimeException('boom'));

        $runner = new Psr15Runner($handler, $this->requestCreator(), $dispatcher);

        try {
            $runner->run();
            $this->fail('异常应该继续向上抛出');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertCount(2, $events);
        $finished = $events[1];
        $this->assertInstanceOf(RequestFinished::class, $finished);
        $this->assertTrue($finished->isFailed());
        $this->assertNull($finished->getResponse());
        $this->assertInstanceOf(\RuntimeException::class, $finished->getException());
    }

    public function testWorksWithoutDispatcher(): void
    {
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($this->response(204));

        $runner = new Psr15Runner($handler, $this->requestCreator());

        $this->assertSame(0, $runner->run());
    }

    public function testDispatcherFailureDoesNotBreakRequest(): void
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willThrowException(new \RuntimeException('listener failed'));

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn($this->response(200));

        $runner = new Psr15Runner($handler, $this->requestCreator(), $dispatcher);

        $this->assertSame(0, $runner->run());
    }

    private function requestCreator(): ServerRequestCreator
    {
        $psr17 = new Psr17Factory();

        return new ServerRequestCreator(
            $psr17,
            $psr17,
            $psr17,
            $psr17
        );
    }

    private function response(int $status): ResponseInterface
    {
        $psr17 = new Psr17Factory();

        return $psr17->createResponse($status);
    }
}
