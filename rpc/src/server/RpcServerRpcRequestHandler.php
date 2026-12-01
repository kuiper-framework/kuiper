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

namespace kuiper\rpc\server;

use kuiper\rpc\exception\AuthenticationException;
use kuiper\rpc\exception\JsonRpcServerException;
use kuiper\rpc\exception\RateLimitExceededException;
use kuiper\rpc\JsonRpcErrorCode;
use kuiper\rpc\message\RpcRequestInterface;
use kuiper\rpc\message\RpcResponseInterface;
use kuiper\rpc\message\ServiceLocatorInterface;
use kuiper\rpc\middleware\DelegateRequestHandler;
use kuiper\rpc\middleware\MiddlewareSupport;
use kuiper\serializer\exception\SerializeException;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

class RpcServerRpcRequestHandler implements ServerRequestHandlerInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;
    use MiddlewareSupport;

    private readonly RpcArgumentValidator $argumentValidator;

    private ?DelegateRequestHandler $finalHandler = null;

    private readonly ?RpcArgumentResolver $argumentResolver;

    /**
     * @var array<string, Service>
     */
    private array $serviceCache = [];

    public function __construct(
        private readonly ServiceRegistryInterface $registry,
        private readonly RpcServerResponseFactoryInterface $responseFactory,
        ?RpcArgumentValidator $argumentValidator = null,
        ?RpcArgumentResolver $argumentResolver = null,
    ) {
        $this->argumentValidator = $argumentValidator ?? new RpcArgumentValidator();
        $this->argumentResolver = $argumentResolver;
    }

    public function handle(RpcRequestInterface $request): RpcResponseInterface
    {
        try {
            return $this->getMiddlewareStack($this->getFinalHandler())->handle($request);
        } catch (JsonRpcServerException $e) {
            return $this->responseFactory->createErrorResponse($request, $e);
        } catch (RateLimitExceededException $e) {
            // 限流不能混入 INTERNAL_ERROR：客户端需要错误码和 retry_after 做退避
            if (isset($this->logger)) {
                $this->logger->warning('RPC request rate limited', ['exception' => $e]);
            }
            $retryAfter = $e->getRetryAfter();

            return $this->responseFactory->createErrorResponse($request, new JsonRpcServerException(
                JsonRpcErrorCode::RATE_LIMITED,
                $e->getMessage(),
                $e,
                null !== $retryAfter ? ['retry_after' => $retryAfter] : null
            ));
        } catch (AuthenticationException $e) {
            if (isset($this->logger)) {
                $this->logger->warning('RPC request authentication failed', ['exception' => $e]);
            }

            return $this->responseFactory->createErrorResponse($request, new JsonRpcServerException(
                JsonRpcErrorCode::UNAUTHORIZED,
                $e->getMessage(),
                $e
            ));
        } catch (\Throwable $e) {
            if (isset($this->logger)) {
                $this->logger->error('RPC request failed', ['exception' => $e]);
            }

            return $this->responseFactory->createErrorResponse($request, $e);
        }
    }

    private function getFinalHandler(): DelegateRequestHandler
    {
        return $this->finalHandler ??= new DelegateRequestHandler(
            fn (RpcRequestInterface $request): RpcResponseInterface => $this->serve($request)
        );
    }

    /**
     * 处理一次 RPC 请求.
     *
     * 保持 public 以兼容 v0.8：v0.8 的该方法是 public，继承它覆写请求处理的代码
     * 在 v0.9 仍可生效。
     */
    public function serve(RpcRequestInterface $request): RpcResponseInterface
    {
        $rpcMethod = $request->getRpcMethod();
        $methodName = $rpcMethod->getMethodName();
        $arguments = $rpcMethod->getArguments();
        $serviceLocator = $rpcMethod->getServiceLocator();

        $service = $this->registry->getService($serviceLocator);
        if (null === $service) {
            return $this->errorResponse($request, JsonRpcErrorCode::METHOD_NOT_FOUND, 'Service not found: '.$serviceLocator->getName());
        }

        $serviceEntity = $this->resolveService($service, $serviceLocator);
        if (!$serviceEntity->hasMethod($methodName)) {
            return $this->errorResponse(
                $request,
                JsonRpcErrorCode::METHOD_NOT_FOUND,
                sprintf('Method %s::%s() does not exist', $serviceLocator->getName(), $methodName)
            );
        }

        $serviceObj = $serviceEntity->getService();
        try {
            $reflectionMethod = new \ReflectionMethod($serviceObj, $methodName);
            if (null !== $this->argumentResolver) {
                $arguments = $this->argumentResolver->resolve($reflectionMethod, $arguments);
            }
            $this->argumentValidator->validate($reflectionMethod, $arguments);
        } catch (\TypeError|\ArgumentCountError|\InvalidArgumentException|SerializeException $e) {
            return $this->errorResponse($request, JsonRpcErrorCode::INVALID_PARAMS, $e->getMessage(), $e);
        } catch (\ReflectionException $e) {
            return $this->errorResponse($request, JsonRpcErrorCode::METHOD_NOT_FOUND, $e->getMessage(), $e);
        }

        try {
            // 业务方法自身抛出的异常属于服务端错误，不能算作参数非法
            $invoke = $this->buildInvokeArguments($reflectionMethod, $arguments);
            $result = $reflectionMethod->invokeArgs($serviceObj, $invoke['arguments']);
        } catch (\Throwable $e) {
            return $this->errorResponse($request, JsonRpcErrorCode::INTERNAL_ERROR, $e->getMessage(), $e);
        }

        if ($invoke['hasOutParams']) {
            // TARS 多输出参数：结果按声明顺序排列 [返回值, ...out 参数]（v0.8 服务协议）
            $results = [$result, ...array_values($invoke['outParams'])];

            return $this->responseFactory->createResultResponse($request, $results);
        }

        return $this->responseFactory->createResponse($request, $result);
    }

    /**
     * 构造 invokeArgs 的实参，并为 TARS 的 out 参数（PHP 引用参数）准备占位变量.
     *
     * ReflectionMethod::invokeArgs() 要求引用参数传入可引用的值，
     * 这里用 $outParams 中的元素按引用传递，方法返回后即可取到回填结果。
     *
     * @param array<mixed> $arguments
     *
     * @return array{arguments: array<mixed>, hasOutParams: bool, outParams: array<string, mixed>}
     */
    private function buildInvokeArguments(\ReflectionMethod $method, array $arguments): array
    {
        $isPositional = array_is_list($arguments);
        $positionalIndex = 0;
        $params = [];
        $outParams = [];

        foreach ($method->getParameters() as $parameter) {
            $name = $parameter->getName();

            if ($parameter->isVariadic()) {
                foreach ($isPositional ? array_slice($arguments, $positionalIndex) : (array) ($arguments[$name] ?? []) as $value) {
                    $params[] = $value;
                }
                if ($isPositional) {
                    $positionalIndex = count($arguments);
                }

                continue;
            }

            if ($parameter->isPassedByReference()) {
                // out 参数由服务端回填，客户端无需提供值
                $outParams[$name] = null;
                $params[] = &$outParams[$name];
                ++$positionalIndex;

                continue;
            }

            if ($isPositional) {
                $params[] = $arguments[$positionalIndex] ?? null;
                ++$positionalIndex;
            } else {
                $params[] = $arguments[$name] ?? null;
            }
        }

        return [
            'arguments' => $params,
            'hasOutParams' => [] !== $outParams,
            'outParams' => $outParams,
        ];
    }

    private function resolveService(object $service, ServiceLocatorInterface $locator): Service
    {
        if ($service instanceof Service) {
            return $service;
        }

        $cacheKey = spl_object_id($service).'|'.$locator->getName();

        return $this->serviceCache[$cacheKey] ??= Service::fromObject($service, $locator);
    }

    private function errorResponse(
        RpcRequestInterface $request,
        JsonRpcErrorCode $errorCode,
        string $message,
        ?\Throwable $previous = null,
    ): RpcResponseInterface {
        return $this->responseFactory->createErrorResponse(
            $request,
            new JsonRpcServerException($errorCode, $message, $previous)
        );
    }
}
