# 异常类型参考

> 本文档由脚本自动生成，请勿手动编辑

本文档按包列出 Kuiper 框架中的全部 54 个异常类型、继承层次及用途说明。

## 异常层次结构

### Web

```text
\Exception
├── SessionNotStartException
└── ViewException
\RuntimeException
├── MissingPsr17ImplementationException
└── WebRequestException
    ├── RedirectException
    └── UnauthorizedException
\Slim\Exception\HttpBadRequestException
└── HttpCsrfTokenException
\Slim\Exception\HttpException
└── HttpRateLimitExceededException
```

### 数据库

```text
\RuntimeException
├── ConfigurationException
├── DataAccessException
│   ├── NonTransientDataAccessException
│   │   ├── DataIntegrityViolationException
│   │   └── ExecutionFailException
│   └── TransientDataAccessException
│       └── DeadlockException
└── MetaModelException
```

### RPC

```text
\RuntimeException
├── AuthenticationException
├── CodecNotFoundException
├── ConnectionException
│   └── TimedOutException
├── JsonRpcServerException
├── RateLimitExceededException
├── RequestException
├── ResolveAddressFailedException
├── RpcResponseException
└── UnsupportedTransportException
```

### 缓存

```text
\InvalidArgumentException
└── InvalidArgumentException
```

### 序列化

```text
\Exception
└── SerializeException
    ├── ClassNotFoundException
    ├── MalformedJsonException
    ├── NotSerializableException
    ├── TypeException
    └── UnexpectedValueException
```

### 可观测性

```text
\RuntimeException
└── OtelException
```

### 容错

```text
\Exception
├── CallNotPermittedException
├── IllegalStateTransitionException
├── MaxRetriesExceededException
└── ResultWasFailureException
\RuntimeException
└── RedisBackendException
```

### 反射

```text
\RuntimeException
└── ReflectionException
    ├── ClassNotFoundException
    ├── FileNotFoundException
    ├── InvalidTokenException
    ├── SyntaxErrorException
    └── TokenStoppedException
```

### Swoole

```text
\RuntimeException
├── PoolException
│   ├── ConnectionException
│   ├── PoolClosedException
│   └── PoolTimeoutException
└── PoolInitializationException
```

### 后台任务

```text
\InvalidArgumentException
└── UnsupportedCapabilityException
\RuntimeException
├── RetryException
└── TaskProcessorNotFoundException
```

### HTTP 客户端

```text
\RuntimeException
└── HttpClientException
```

## Web异常

| 异常类 | 父类 | 说明 |
|--------|------|------|
| `kuiper\web\exception\HttpCsrfTokenException` | `\Slim\Exception\HttpBadRequestException` |  |
| `kuiper\web\exception\HttpRateLimitExceededException` | `\Slim\Exception\HttpException` | HTTP 速率限制超出异常. |
| `kuiper\web\exception\MissingPsr17ImplementationException` | `\RuntimeException` | 未检测到任何 PSR-17 实现（psr/http-factory 的工厂接口没有可实例化的实现包）。 |
| `kuiper\web\exception\RedirectException` | `WebRequestException` |  |
| `kuiper\web\exception\SessionNotStartException` | `\Exception` |  |
| `kuiper\web\exception\UnauthorizedException` | `WebRequestException` |  |
| `kuiper\web\exception\ViewException` | `\Exception` |  |
| `kuiper\web\exception\WebRequestException` | `\RuntimeException` |  |

## 数据库异常

| 异常类 | 父类 | 说明 |
|--------|------|------|
| `kuiper\db\exception\ConfigurationException` | `\RuntimeException` |  |
| `kuiper\db\exception\DataAccessException (abstract)` | `\RuntimeException` |  |
| `kuiper\db\exception\DataIntegrityViolationException` | `NonTransientDataAccessException` |  |
| `kuiper\db\exception\DeadlockException` | `TransientDataAccessException` |  |
| `kuiper\db\exception\ExecutionFailException` | `NonTransientDataAccessException` |  |
| `kuiper\db\exception\MetaModelException` | `\RuntimeException` |  |
| `kuiper\db\exception\NonTransientDataAccessException (abstract)` | `DataAccessException` |  |
| `kuiper\db\exception\TransientDataAccessException (abstract)` | `DataAccessException` |  |

## RPC异常

| 异常类 | 父类 | 说明 |
|--------|------|------|
| `kuiper\rpc\exception\AuthenticationException` | `\RuntimeException` | RPC 认证失败异常. |
| `kuiper\rpc\exception\CodecNotFoundException` | `\RuntimeException` |  |
| `kuiper\rpc\exception\ConnectionException` | `\RuntimeException` |  |
| `kuiper\rpc\exception\JsonRpcServerException` | `\RuntimeException` | 带有 JSON-RPC 错误码的服务端异常. |
| `kuiper\rpc\exception\RateLimitExceededException` | `\RuntimeException` | RPC 速率限制异常. |
| `kuiper\rpc\exception\RequestException` | `\RuntimeException` |  |
| `kuiper\rpc\exception\ResolveAddressFailedException` | `\RuntimeException` |  |
| `kuiper\rpc\exception\RpcResponseException` | `\RuntimeException` | Exception representing a JSON-RPC error response. |
| `kuiper\rpc\exception\TimedOutException` | `ConnectionException` |  |
| `kuiper\rpc\exception\UnsupportedTransportException` | `\RuntimeException` |  |

## 缓存异常

| 异常类 | 父类 | 说明 |
|--------|------|------|
| `kuiper\cache\stash\InvalidArgumentException` | `\InvalidArgumentException` | 缓存键非法的异常. |

## 序列化异常

| 异常类 | 父类 | 说明 |
|--------|------|------|
| `kuiper\serializer\exception\ClassNotFoundException` | `SerializeException` |  |
| `kuiper\serializer\exception\MalformedJsonException` | `SerializeException` |  |
| `kuiper\serializer\exception\NotSerializableException` | `SerializeException` |  |
| `kuiper\serializer\exception\SerializeException` | `\Exception` |  |
| `kuiper\serializer\exception\TypeException` | `SerializeException` |  |
| `kuiper\serializer\exception\UnexpectedValueException` | `SerializeException` |  |

## 可观测性异常

| 异常类 | 父类 | 说明 |
|--------|------|------|
| `kuiper\otel\OtelException` | `\RuntimeException` | OTel 模块异常. |

## 容错异常

| 异常类 | 父类 | 说明 |
|--------|------|------|
| `kuiper\resilience\circuitbreaker\exception\CallNotPermittedException` | `\Exception` | 熔断器拒绝调用时抛出的异常. |
| `kuiper\resilience\circuitbreaker\exception\IllegalStateTransitionException` | `\Exception` | 熔断器状态非法转换时抛出的异常. |
| `kuiper\resilience\circuitbreaker\exception\ResultWasFailureException` | `\Exception` | 调用正常返回，但返回结果被配置的谓词判定为失败. |
| `kuiper\resilience\core\RedisBackendException` | `\RuntimeException` | Redis 后端异常. |
| `kuiper\resilience\retry\exception\MaxRetriesExceededException` | `\Exception` | 重试次数达到上限仍未成功时抛出. |

## 反射异常

| 异常类 | 父类 | 说明 |
|--------|------|------|
| `kuiper\reflection\exception\ClassNotFoundException` | `ReflectionException` |  |
| `kuiper\reflection\exception\FileNotFoundException` | `ReflectionException` |  |
| `kuiper\reflection\exception\InvalidTokenException` | `ReflectionException` |  |
| `kuiper\reflection\exception\ReflectionException` | `\RuntimeException` | 反射相关异常的基类. |
| `kuiper\reflection\exception\SyntaxErrorException` | `ReflectionException` |  |
| `kuiper\reflection\exception\TokenStoppedException` | `ReflectionException` |  |

## Swoole异常

| 异常类 | 父类 | 说明 |
|--------|------|------|
| `kuiper\swoole\exception\ConnectionException` | `PoolException` | Exception for connection-related errors. |
| `kuiper\swoole\exception\PoolClosedException` | `PoolException` | Exception thrown when attempting to use a closed pool. |
| `kuiper\swoole\exception\PoolException` | `\RuntimeException` | Base exception for pool-related errors. |
| `kuiper\swoole\exception\PoolInitializationException` | `\RuntimeException` | Exception thrown when pool initialization fails. |
| `kuiper\swoole\exception\PoolTimeoutException` | `PoolException` | Exception thrown when connection pool timeout occurs. |

## 后台任务异常

| 异常类 | 父类 | 说明 |
|--------|------|------|
| `kuiper\task\exception\RetryException` | `\RuntimeException` | 重试异常：任务处理器显式声明"本次处理失败，稍后重试". |
| `kuiper\task\exception\TaskProcessorNotFoundException` | `\RuntimeException` | 找不到任务对应的处理器（put() 投递时立即抛出，避免任务进队列后无人消费）. |
| `kuiper\task\exception\UnsupportedCapabilityException` | `\InvalidArgumentException` | 能力错配异常：投递选项与驱动能力声明不符. |

## HTTP 客户端异常

| 异常类 | 父类 | 说明 |
|--------|------|------|
| `kuiper\http\client\HttpClientException` | `\RuntimeException` | HTTP 客户端调用失败. |
