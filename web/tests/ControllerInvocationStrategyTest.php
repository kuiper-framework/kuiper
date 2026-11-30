<?php

declare(strict_types=1);

namespace kuiper\web\test;

use kuiper\web\controller\ControllerInterface;
use kuiper\web\ControllerInvocationStrategy;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class ControllerInvocationStrategyTest extends TestCase
{
    public function testInvokeNonControllerCallable(): void
    {
        $strategy = new ControllerInvocationStrategy();

        $request = $this->createMock(ServerRequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);

        $called = false;
        $callable = function ($req, $resp) use (&$called, $request, $response) {
            $called = true;
            $this->assertSame($request, $req);
            $this->assertSame($response, $resp);

            return $response;
        };

        $result = $strategy($callable, $request, $response, []);
        $this->assertTrue($called);
        $this->assertSame($response, $result);
    }

    public function testInvokeControllerWithInitializeReturningNull(): void
    {
        $strategy = new ControllerInvocationStrategy();

        $request = $this->createMock(ServerRequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);

        $controller = new StrategyTestController();
        $controller->initializeResult = null;
        $controller->actionResult = $response;

        $result = $strategy([$controller, 'testAction'], $request, $response, []);

        $this->assertSame($response, $result);
        $this->assertSame($request, $controller->request);
        $this->assertSame($response, $controller->response);
    }

    public function testInvokeControllerWithInitializeReturningResponse(): void
    {
        $strategy = new ControllerInvocationStrategy();

        $request = $this->createMock(ServerRequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $initResponse = $this->createMock(ResponseInterface::class);

        $controller = new StrategyTestController();
        $controller->initializeResult = $initResponse;

        $result = $strategy([$controller, 'testAction'], $request, $response, []);

        $this->assertSame($initResponse, $result);
        $this->assertSame([], $controller->actionArgs, 'action should not be called');
    }

    public function testInvokeControllerWithInitializeReturningInvalidValue(): void
    {
        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessageMatches('/initialize\(\) should return/');

        $strategy = new ControllerInvocationStrategy();

        $controller = new StrategyTestController();
        $controller->initializeResult = 'invalid-value';

        $strategy(
            [$controller, 'testAction'],
            $this->createMock(ServerRequestInterface::class),
            $this->createMock(ResponseInterface::class),
            []
        );
    }

    public function testInvokeControllerWithActionReturningNull(): void
    {
        $strategy = new ControllerInvocationStrategy();

        $response = $this->createMock(ResponseInterface::class);

        $controller = new StrategyTestController();
        $controller->actionResult = null;

        $result = $strategy(
            [$controller, 'testAction'],
            $this->createMock(ServerRequestInterface::class),
            $response,
            []
        );

        $this->assertSame($response, $result);
    }

    public function testInvokeControllerWithActionReturningResponse(): void
    {
        $strategy = new ControllerInvocationStrategy();

        $actionResponse = $this->createMock(ResponseInterface::class);

        $controller = new StrategyTestController();
        $controller->actionResult = $actionResponse;

        $result = $strategy(
            [$controller, 'testAction'],
            $this->createMock(ServerRequestInterface::class),
            $this->createMock(ResponseInterface::class),
            []
        );

        $this->assertSame($actionResponse, $result);
    }

    public function testInvokeControllerWithActionReturningInvalidValue(): void
    {
        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessageMatches('/should return null or/');

        $strategy = new ControllerInvocationStrategy();

        $controller = new StrategyTestController();
        $controller->actionResult = 'invalid-return';

        $strategy(
            [$controller, 'testAction'],
            $this->createMock(ServerRequestInterface::class),
            $this->createMock(ResponseInterface::class),
            []
        );
    }

    public function testInvokeControllerWithRouteArguments(): void
    {
        $strategy = new ControllerInvocationStrategy();

        $response = $this->createMock(ResponseInterface::class);

        $controller = new StrategyTestController();
        $controller->actionResult = $response;

        $result = $strategy(
            [$controller, 'testAction'],
            $this->createMock(ServerRequestInterface::class),
            $response,
            ['id' => 123, 'name' => 'test']
        );

        $this->assertSame($response, $result);
        $this->assertSame([123, 'test'], $controller->actionArgs);
    }

    public function testInvokeWithCallableReceivingRouteArguments(): void
    {
        $strategy = new ControllerInvocationStrategy();

        $request = $this->createMock(ServerRequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);

        $receivedArgs = [];
        $callable = function ($req, $resp, ...$args) use (&$receivedArgs, $request, $response) {
            $receivedArgs = $args;
            $this->assertSame($request, $req);
            $this->assertSame($response, $resp);

            return $response;
        };

        $strategy($callable, $request, $response, ['id' => 456, 'slug' => 'test-slug']);

        $this->assertEquals([456, 'test-slug'], $receivedArgs);
    }
}

/**
 * 测试用控制器：行为由公开属性控制.
 */
class StrategyTestController implements ControllerInterface
{
    public mixed $initializeResult = null;

    public mixed $actionResult = null;

    public array $actionArgs = [];

    public ?ServerRequestInterface $request = null;

    public ?ResponseInterface $response = null;

    public function initialize(): mixed
    {
        return $this->initializeResult;
    }

    public function withRequest(ServerRequestInterface $request): static
    {
        $this->request = $request;

        return $this;
    }

    public function withResponse(ResponseInterface $response): static
    {
        $this->response = $response;

        return $this;
    }

    public function getResponse(): ResponseInterface
    {
        if (null === $this->response) {
            throw new \LogicException('response is not set');
        }

        return $this->response;
    }

    public function testAction(mixed ...$args): mixed
    {
        $this->actionArgs = $args;

        return $this->actionResult;
    }
}
