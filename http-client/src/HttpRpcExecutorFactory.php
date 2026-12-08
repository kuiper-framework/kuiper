<?php

declare(strict_types=1);

namespace kuiper\http\client;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7;
use kuiper\http\client\attribute\HttpClient;
use kuiper\http\client\attribute\HttpHeader;
use kuiper\http\client\attribute\QueryParam;
use kuiper\http\client\attribute\RequestMapping;
use kuiper\http\client\request\File;
use kuiper\http\client\request\Request;
use kuiper\reflection\ReflectionDocBlockFactoryInterface;
use kuiper\reflection\ReflectionType;
use kuiper\reflection\ReflectionTypeInterface;
use kuiper\rpc\client\RpcExecutorFactoryInterface;
use kuiper\rpc\client\RpcExecutorInterface;
use kuiper\rpc\client\RpcResponseFactoryInterface;
use kuiper\rpc\message\RpcMethod;
use kuiper\rpc\message\RpcRequest;
use kuiper\rpc\message\ServiceLocatorImpl;
use kuiper\rpc\transporter\message\HttpTransportResponse;
use kuiper\serializer\NormalizerInterface;
use Psr\Http\Message\RequestInterface;

/**
 * 基于 Guzzle 的 HTTP 客户端代理执行器.
 *
 * 根据接口/方法上的 #[HttpClient]、#[RequestMapping]、#[HttpHeader]、#[QueryParam]
 * 注解把代理方法调用转换成 HTTP 请求，并把 JSON 响应反序列化为方法返回类型。
 */
final class HttpRpcExecutorFactory implements RpcExecutorFactoryInterface
{
    // 类型标注（{id:int}）作为占位符语法的一部分被吞掉：没有类型转换实现，
    // 用非捕获组保留兼容写法
    private const PLACEHOLDER_RE = '/\{(\w+)(?::[^}]*)?\}/';

    public function __construct(
        private readonly ClientInterface $httpClient,
        private readonly string $interfaceClass,
        private readonly NormalizerInterface $normalizer,
        private readonly ?ReflectionDocBlockFactoryInterface $docBlockFactory = null,
        private readonly ?RpcResponseFactoryInterface $responseFactory = null,
    ) {
    }

    /**
     * @param array<mixed> $args
     */
    public function createExecutor(object $proxy, string $method, array $args): RpcExecutorInterface
    {
        return new class($this, $method, $args) implements RpcExecutorInterface {
            /**
             * @param array<int|string, mixed> $args
             */
            public function __construct(
                private readonly HttpRpcExecutorFactory $factory,
                private readonly string $method,
                private readonly array $args,
            ) {
            }

            public function execute(): mixed
            {
                return $this->factory->invoke($this->method, $this->args);
            }

            public function executeAll(): array
            {
                // HTTP 客户端不走 TARS 多输出参数协议，只返回方法返回值
                return [$this->factory->invoke($this->method, $this->args)];
            }
        };
    }

    /**
     * @param array<int|string, mixed> $args
     */
    public function invoke(string $method, array $args): mixed
    {
        $reflectionMethod = new \ReflectionMethod($this->interfaceClass, $method);
        [$request, $options] = $this->buildRequest($reflectionMethod, $args);
        try {
            $response = $this->httpClient->send($request, $options);
        } catch (\GuzzleHttp\Exception\ConnectException $e) {
            throw new HttpClientException('Failed to connect: '.$e->getMessage(), $e);
        } catch (\GuzzleHttp\Exception\RequestException $e) {
            throw new HttpClientException('HTTP request failed: '.$e->getMessage(), $e);
        } catch (\GuzzleHttp\Exception\TransferException $e) {
            // ConnectException/RequestException 之外的传输错误（如 body 回读失败）
            // 不能以原始类型逃逸，统一包装成 HttpClientException
            throw new HttpClientException('HTTP transfer failed: '.$e->getMessage(), $e);
        }

        if (null !== $this->responseFactory) {
            /** @var class-string $interfaceClass */
            $interfaceClass = $this->interfaceClass;
            $httpClient = $this->getAttribute(new \ReflectionClass($interfaceClass), HttpClient::class);
            $locator = new ServiceLocatorImpl(
                null !== $httpClient && '' !== $httpClient->getService() ? $httpClient->getService() : $this->interfaceClass,
                null !== $httpClient ? $httpClient->getNamespace() : '',
                null !== $httpClient && '' !== $httpClient->getVersion() ? $httpClient->getVersion() : '1.0'
            );
            $rpcRequest = new RpcRequest(new RpcMethod($this->interfaceClass, $locator, $method, $args));
            // 保持旧的响应工厂契约：传入传输层响应而不是 PSR-7 响应
            $transportResponse = new HttpTransportResponse(
                $response->getStatusCode(),
                (string) $response->getBody(),
                $response->getHeaders(),
            );
            $rpcResponse = $this->responseFactory->createResponse($rpcRequest, $transportResponse);
            $error = $rpcResponse->getError();
            if (null !== $error) {
                // 响应工厂已把业务错误转成异常时直接抛出，不能静默转成 null
                throw $error;
            }
            $result = $rpcResponse->getResult();

            // TARS 协议按参数名返回（"": 返回值），此时 result[0] 不存在
            return $result[''] ?? ($result[0] ?? null);
        }

        return $this->parseResponse($reflectionMethod, (string) $response->getBody(), $response->getHeaderLine('Content-Type'));
    }

    /**
     * @param array<int|string, mixed> $args
     *
     * @return array{0: RequestInterface, 1: array<string, mixed>}
     */
    private function buildRequest(\ReflectionMethod $method, array $args): array
    {
        $headers = [];
        $parameters = [];
        $positional = array_is_list($args);
        foreach ($method->getParameters() as $i => $parameter) {
            $value = $positional ? ($args[$i] ?? null) : ($args[$parameter->getName()] ?? null);
            $parameters[$parameter->getName()] = ['value' => $value, 'parameter' => $parameter];
            $header = $this->getAttribute($parameter, HttpHeader::class);
            if (null !== $header && null !== $value) {
                // header 名统一小写（与方法/类级 HttpHeader 一致）：仅大小写不同的
                // 同名 header 会被 Guzzle 合并成一条多值 header 发出。
                // 值统一转字符串，避免 int/null 触发 psr7 的 header 值类型问题。
                $headers[strtolower($header->getName())] = self::stringifyParameterValue($parameter->getName(), $value);
            }
        }

        // 占位符消费的参数记录在这里，替换完成后才从 $parameters 中移除：
        // 同一个参数可能同时出现在 header 与 path 的占位符里，
        // 若在 header 替换时就 unset，path 替换会误报「没有这个参数」。
        $consumed = [];
        $replacePlaceholder = function (array $matches) use (&$parameters, &$consumed, $method): string {
            $name = $matches[1];
            if (!array_key_exists($name, $parameters)) {
                throw new \InvalidArgumentException(sprintf('Method %s::%s has no parameter $%s', $this->interfaceClass, $method->getName(), $name));
            }
            $consumed[$name] = true;
            $value = $parameters[$name]['value'];

            return urlencode(self::stringifyParameterValue($name, $value));
        };

        foreach (array_merge(
            $method->getDeclaringClass()->getAttributes(HttpHeader::class),
            $method->getAttributes(HttpHeader::class)
        ) as $attribute) {
            /** @var HttpHeader $header */
            $header = $attribute->newInstance();
            $headers[strtolower($header->getName())] = (string) preg_replace_callback(self::PLACEHOLDER_RE, $replacePlaceholder, $header->getValue());
        }

        $mapping = $this->getAttribute($method, RequestMapping::class, \ReflectionAttribute::IS_INSTANCEOF);
        if (null === $mapping) {
            throw new \InvalidArgumentException(sprintf('Method %s::%s is missing a request mapping attribute', $this->interfaceClass, $method->getName()));
        }
        $uri = preg_replace_callback(self::PLACEHOLDER_RE, $replacePlaceholder, $mapping->getPath());

        // 被占位符消费的参数不再作为查询参数/请求体发送
        foreach (array_keys($consumed) as $consumedName) {
            unset($parameters[$consumedName]);
        }

        $httpClient = $this->getAttribute($method->getDeclaringClass(), HttpClient::class);
        if (null !== $httpClient) {
            $uri = $httpClient->getUrl().$httpClient->getPath().$uri;
        }

        $request = new Psr7\Request($mapping->getMethod(), is_string($uri) ? $uri : '', $headers);
        $options = $this->buildOptions($request, $parameters);
        if (isset($options['multipart'])) {
            // Guzzle 只在请求没有 Content-Type 时才补上 boundary，
            // 否则会发出缺少 boundary 的 multipart 请求，服务端无法解析
            $request = $request->withoutHeader('Content-Type');
        }

        return [$request, $options];
    }

    /**
     * 把 header / path 占位符用到的参数值转成字符串.
     *
     * 参数值来自代理调用（mixed）。标量、null 与 Stringable 之外的类型无法安全
     * 转成字符串：数组依赖 PHP 隐式转换会触发 "Array to string conversion" 告警
     * 并发出 "Array"，未实现 __toString 的对象直接抛 Error。这里显式收窄类型，
     * 对无法转换的值抛 InvalidArgumentException，让错误在调用处暴露，而不是变成
     * 一条无意义的 header 或路径。
     */
    private static function stringifyParameterValue(string $name, mixed $value): string
    {
        if (is_scalar($value) || $value instanceof \Stringable) {
            return (string) $value;
        }
        if (null === $value) {
            return '';
        }

        throw new \InvalidArgumentException(sprintf('Parameter $%s cannot be converted to string, %s given', $name, get_debug_type($value)));
    }

    /**
     * @param array<string, array{value: mixed, parameter: \ReflectionParameter}> $parameters
     *
     * @return array<string, mixed>
     */
    private function buildOptions(RequestInterface $request, array $parameters): array
    {
        $params = [];
        $query = [];
        $hasResource = false;
        foreach ($parameters as $name => $parameter) {
            $value = $parameter['value'];
            if ($value instanceof Request) {
                // request\Request 参数表示「原始 Guzzle 选项」模式：该参数独占本次
                // 请求的全部选项，其余参数与已收集的 query 一律忽略
                return $value->getOptions();
            }
            if (is_resource($value) || $value instanceof File) {
                $hasResource = true;
                $params[$name] = $value;

                continue;
            }
            $queryParam = $this->getAttribute($parameter['parameter'], QueryParam::class);
            if (null !== $queryParam) {
                $query[$queryParam->getName()] = is_object($value) ? $this->normalizer->normalize($value) : $value;

                continue;
            }
            if (is_object($value)) {
                $normalized = $this->normalizer->normalize($value);
                if (is_array($normalized)) {
                    $params += $normalized;
                }
            } else {
                $params[$name] = $value;
            }
        }

        if ('GET' === strtoupper($request->getMethod())) {
            return ['query' => array_merge($params, $query)];
        }

        if ($hasResource || str_contains($request->getHeaderLine('content-type'), 'multipart/form-data')) {
            $multipart = [];
            foreach ($params as $name => $value) {
                $content = ['name' => $name];
                if ($value instanceof File) {
                    $content['contents'] = fopen($value->getPath(), 'rb');
                    $content['filename'] = $value->getName();
                } else {
                    $content['contents'] = $value;
                }
                $multipart[] = $content;
            }

            return ['multipart' => $multipart, 'query' => $query];
        }

        if (str_contains($request->getHeaderLine('content-type'), 'application/json')) {
            return ['json' => $params, 'query' => $query];
        }

        return ['form_params' => $params, 'query' => $query];
    }

    private function parseResponse(\ReflectionMethod $method, string $body, string $contentType): mixed
    {
        if ('' === $body) {
            // 声明了非空返回类型时空 body 返回 null 会在调用方触发 TypeError；
            // 提前给出更明确的错误（含方法名与返回类型）
            $returnType = $method->getReturnType();
            if (null !== $returnType && !$returnType->allowsNull() && !$this->isVoidReturnType($returnType)) {
                throw new \UnexpectedValueException(sprintf('Method %s::%s declares return type %s but got an empty response body', $method->getDeclaringClass()->getName(), $method->getName(), (string) $returnType));
            }

            return null;
        }

        $type = $this->resolveReturnType($method);
        $expectsStructured = null !== $type && ($type->isClass() || $type->isArray());

        $data = $body;
        // 目标类型是数组/对象时，即使响应头没写 json 也尝试解析
        if (str_contains(strtolower($contentType), 'json') || $expectsStructured) {
            $decoded = json_decode($body, true);
            if (JSON_ERROR_NONE === json_last_error()) {
                $data = $decoded;
            } elseif ($expectsStructured) {
                throw new \RuntimeException(sprintf('Cannot decode response body as %s: %s', $type->getName(), substr($body, 0, 200)));
            }
        }

        if (null === $type || $type->isUnknown() || $type->isNull()) {
            return $data;
        }
        if ($expectsStructured && is_array($data)) {
            return $this->normalizer->denormalize($data, $type);
        }

        return $data;
    }

    private function resolveReturnType(\ReflectionMethod $method): ?ReflectionTypeInterface
    {
        if (null !== $this->docBlockFactory) {
            try {
                return $this->docBlockFactory->createMethodDocBlock($method)->getReturnType();
            } catch (\Throwable) {
                // docblock 解析失败（语法错误、依赖异常）时回退到 PHP 反射类型。
                // 静默回退是有意的容错：docBlockFactory 是可选依赖，这里没有
                // logger 可用；副作用是反序列化行为随解析成败静默变化。
            }
        }
        $returnType = $method->getReturnType();

        return $returnType instanceof \ReflectionType ? ReflectionType::fromPhpType($returnType) : null;
    }

    /**
     * 返回类型是否为 void/never.
     *
     * 这类方法没有返回值语义：204/空 body 对它们是正常情况，允许空 body
     * 返回 null 而不是抛「声明了非空返回类型」异常（allowsNull() 对
     * void/never 都是 false，无法区分「非空返回」与「无返回」）。
     */
    private function isVoidReturnType(\ReflectionType $returnType): bool
    {
        if ($returnType instanceof \ReflectionNamedType) {
            return 'void' === $returnType->getName() || 'never' === $returnType->getName();
        }

        return false;
    }

    /**
     * @template T of object
     *
     * @param \ReflectionClass<object>|\ReflectionMethod|\ReflectionParameter $reflector
     * @param class-string<T>                                                 $name
     *
     * @return T|null
     */
    private function getAttribute(\ReflectionClass|\ReflectionMethod|\ReflectionParameter $reflector, string $name, int $flags = 0): ?object
    {
        $attributes = $reflector->getAttributes($name, $flags);
        if ([] === $attributes) {
            return null;
        }

        /** @var T */
        return $attributes[0]->newInstance();
    }
}
