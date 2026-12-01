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

namespace kuiper\web;

use kuiper\web\controller\ControllerInterface;
use kuiper\web\http\ServerRequestHolder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Interfaces\RequestHandlerInvocationStrategyInterface;

class ControllerInvocationStrategy implements RequestHandlerInvocationStrategyInterface
{
    /**
     * {@inheritdoc}
     */
    public function __invoke(callable $callable, ServerRequestInterface $request, ResponseInterface $response, array $routeArguments): ResponseInterface
    {
        ServerRequestHolder::setRequest($request);
        if (is_array($callable) && $callable[0] instanceof ControllerInterface) {
            return $this->invokeAction($callable[0], $callable, $request, $response, $routeArguments);
        }

        return $callable($request, $response, ...array_values($routeArguments));
    }

    /**
     * @param array{0: object, 1: string} $callable
     * @param array<mixed>                $routeArguments
     */
    private function invokeAction(ControllerInterface $controller, array $callable, ServerRequestInterface $request, ResponseInterface $response, array $routeArguments): ResponseInterface
    {
        $controller = $controller->withRequest($request)
            ->withResponse($response);
        $initResult = $controller->initialize();
        if (isset($initResult)) {
            if ($initResult instanceof ResponseInterface) {
                return $initResult;
            }

            throw new \BadMethodCallException(sprintf('%s::initialize() should return %s, got %s', get_class($controller), ResponseInterface::class, get_debug_type($initResult)));
        }

        // invokeAction() 只在 __invoke() 判定 is_array($callable) 后才被调用，
        // 参数类型已声明为 array{0: object, 1: string}
        $methodName = $callable[1];
        $handler = [$controller, $methodName];
        if (!is_callable($handler)) {
            throw new \BadMethodCallException(sprintf('%s::%s() is not callable', get_class($controller), $methodName));
        }

        // 使用现代的函数调用方式,性能比 call_user_func_array 更好
        $result = $handler(...array_values($routeArguments));

        if (!isset($result)) {
            return $controller->getResponse();
        }
        if ($result instanceof ResponseInterface) {
            return $result;
        }

        throw new \BadMethodCallException(sprintf('%s::%s() should return null or %s, got %s', get_class($controller), $methodName, ResponseInterface::class, get_debug_type($result)));
    }
}
