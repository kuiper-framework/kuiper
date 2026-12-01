<?php

declare(strict_types=1);

namespace kuiper\web\logging;

use kuiper\helper\Arrays;
use kuiper\helper\Text;
use kuiper\swoole\coroutine\Coroutine;
use kuiper\web\middleware\RemoteAddress;
use Psr\Http\Message\ServerRequestInterface;

trait LogFormatterTrait
{
    /**
     * @var DateFormatterInterface
     */
    private DateFormatterInterface $dateFormatter;

    /**
     * @var array<string, callable>
     */
    private array $extra = [];

    /**
     * @var array<string, callable>
     */
    private array $fields = [];

    protected int $bodyMaxSize = 4096;

    public static function createDateFormatter(string|DateFormatterInterface $dateFormatter): DateFormatterInterface
    {
        if ($dateFormatter instanceof DateFormatterInterface) {
            return $dateFormatter;
        }

        return new DateFormatter($dateFormatter);
    }

    /**
     * 默认日志字段与其取值器的映射.
     *
     * @return array<string, callable>
     */
    private function defaultFieldMap(): array
    {
        return [
            'remote_addr' => [$this, 'getRemoteAddress'],
            'remote_user' => [$this, 'getRemoteUser'],
            'time_local' => [$this, 'getTimeLocal'],
            'request_method' => [$this, 'getRequestMethod'],
            'request_uri' => [$this, 'getRequestUri'],
            'request' => [$this, 'getRequestString'],
            'status' => [$this, 'getStatusCode'],
            'body_bytes_sent' => [$this, 'getResponseSize'],
            'body_bytes_recv' => [$this, 'getRequestSize'],
            'http_referer' => $this->getRequestHeaderLine('Referer'),
            'http_user_agent' => $this->getRequestHeaderLine('User-Agent'),
            'http_x_forwarded_for' => [$this, 'getHttpXForwardedFor'],
            'request_time' => [$this, 'getRequestTime'],
            'extra' => [$this, 'getExtra'],
        ];
    }

    /**
     * 初始化字段处理器.
     *
     * @param string[]|null $fieldNames 要初始化的字段名列表，null 表示使用所有默认字段
     */
    protected function initializeDefaultFields(?array $fieldNames = null): void
    {
        $defaults = $this->defaultFieldMap();
        if (null === $fieldNames) {
            foreach ($defaults as $k => $v) {
                $this->fields[$k] = $v;
            }
        } else {
            foreach ($fieldNames as $name) {
                if (isset($defaults[$name])) {
                    $this->fields[$name] = $defaults[$name];
                }
            }
        }
    }

    /**
     * Extract message context.
     *
     * @param LogContextInterface $context
     *
     * @return array<string, mixed>
     */
    private function createLogRecord(LogContextInterface $context): array
    {
        return array_map(static function ($field) use ($context) {
            return $field($context);
        }, $this->fields);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function setFields(array $fields): void
    {
        $selectedFields = Arrays::select($this->defaultFieldMap(), $fields);
        /** @var array<string, callable> $filteredFields */
        $filteredFields = array_filter($selectedFields, static fn ($field): bool => is_callable($field));
        $this->fields = $filteredFields;
    }

    private function getRequestSize(LogContextInterface $context): int
    {
        return $context->getRequest()->getBody()->getSize() ?? 0;
    }

    private function getRequestUri(LogContextInterface $context): string
    {
        return (string) $context->getRequest()->getUri();
    }

    private function getRequestMethod(LogContextInterface $context): string
    {
        return $context->getRequest()->getMethod();
    }

    private function getRemoteAddress(LogContextInterface $context): string
    {
        $request = $context->getRequest();
        if ($request instanceof ServerRequestInterface) {
            $address = RemoteAddress::getAll($request)[0] ?? '-';

            return is_string($address) ? $address : '-';
        }

        return '-';
    }

    private function getRemoteUser(LogContextInterface $context): string
    {
        $userInfo = $context->getRequest()->getUri()->getUserInfo();
        if ('' === $userInfo) {
            return '-';
        }
        // 只保留用户名，绝不把 URI 中 user:password 的密码部分写入访问日志
        $separator = strpos($userInfo, ':');

        return false === $separator ? $userInfo : substr($userInfo, 0, $separator);
    }

    private function getTimeLocal(LogContextInterface $context): string
    {
        return $this->dateFormatter->format($context->getStartTime());
    }

    private function getRequestString(LogContextInterface $context): string
    {
        $request = $context->getRequest();
        $method = strtoupper($request->getMethod());
        $host = $request->getUri()->getHost().($request->getUri()->getPort() > 0 ? ':'.$request->getUri()->getPort() : '');
        $path = $request->getUri()->getPath();
        $scheme = strtoupper('' !== $request->getUri()->getScheme() ? $request->getUri()->getScheme() : 'tcp');
        $protocolVersion = $request->getProtocolVersion();

        return "$method $host$path $scheme/$protocolVersion";
    }

    private function getHttpXForwardedFor(LogContextInterface $context): string
    {
        $request = $context->getRequest();
        if ($request instanceof ServerRequestInterface) {
            // 输出 X-Forwarded-For 原始值；解析后的客户端 IP 由 remote_addr 字段输出
            $value = $request->getHeaderLine('X-Forwarded-For');

            return '' !== $value ? $value : '-';
        }

        return '-';
    }

    private function getStatusCode(LogContextInterface $context): int
    {
        if ($context->hasError()) {
            return 500;
        } elseif (null !== $response = $context->getResponse()) {
            return $response->getStatusCode();
        }

        return 503;
    }

    private function getResponseSize(LogContextInterface $context): int
    {
        $response = $context->getResponse();

        return null !== $response ? ($response->getBody()->getSize() ?? 0) : 0;
    }

    private function getRequestTime(LogContextInterface $context): float
    {
        return round($context->getRequestTime() * 1000, 2);
    }

    /**
     * @return array<string, mixed>
     */
    private function getExtra(LogContextInterface $context): array
    {
        $extra = [];
        foreach ($this->extra as $name => $valueExtractor) {
            $value = $valueExtractor($context);
            if (isset($value)) {
                $extra[$name] = $value;
            }
        }

        return $extra;
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function setExtra(array $extra): void
    {
        $selectedExtra = Arrays::select([
            'query' => [$this, 'getQueryString'],
            'body' => [$this, 'getRequestBody'],
            'headers' => [$this, 'getRequestHeaders'],
            'cookies' => [$this, 'getRequestCookies'],
            'jwt' => [$this, 'getJwtPayload'],
            'pid' => [$this, 'getPid'],
        ], $extra);
        /** @var array<string, callable> $filteredExtra */
        $filteredExtra = array_filter($selectedExtra, static fn ($field): bool => is_callable($field));
        $this->extra = $filteredExtra;
        foreach ($extra as $name) {
            if (is_string($name) && str_starts_with($name, 'header.')) {
                $this->extra[$name] = $this->getRequestHeaderLine(substr($name, 7));
            }
        }
    }

    private function getQueryString(LogContextInterface $context): ?string
    {
        if ($context->getRequest() instanceof ServerRequestInterface) {
            return http_build_query($context->getRequest()->getQueryParams());
        }

        return null;
    }

    private function getRequestBody(LogContextInterface $context): ?string
    {
        $request = $context->getRequest();
        $bodySize = $request->getBody()->getSize();
        if ($bodySize > $this->bodyMaxSize) {
            return 'body with '.$bodySize.' bytes';
        }
        $body = (string) $request->getBody();
        if (\mb_check_encoding($body, 'utf-8')) {
            return $body;
        }

        return 'binary data with '.$bodySize.'bytes';
    }

    /**
     * @return array<string, list<string>>
     */
    private function getRequestHeaders(LogContextInterface $context): array
    {
        $headers = $context->getRequest()->getHeaders();

        /** @var array<string, list<string>> $headers */
        return $headers;
    }

    /**
     * Cookie 只记录键名，值统一脱敏，避免会话 ID 等敏感凭据进入访问日志.
     *
     * @return array<string, string>
     */
    private function getRequestCookies(LogContextInterface $context): array
    {
        $request = $context->getRequest();
        if (!$request instanceof ServerRequestInterface) {
            return [];
        }
        $masked = [];
        foreach ($request->getCookieParams() as $name => $value) {
            $masked[(string) $name] = '***';
        }

        return $masked;
    }

    private function getRequestHeaderLine(string $name): callable
    {
        return function (LogContextInterface $context) use ($name): string {
            return $context->getRequest()->getHeaderLine($name);
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getJwtPayload(LogContextInterface $context): ?array
    {
        $tokenHeader = $context->getRequest()->getHeaderLine('Authorization');
        if (Text::isNotEmpty($tokenHeader) && str_starts_with($tokenHeader, 'Bearer ')) {
            $parts = explode('.', substr($tokenHeader, 7));
            if (isset($parts[1])) {
                $payload = base64_decode($parts[1], true);
                if (!is_string($payload)) {
                    return null;
                }
                $decoded = json_decode($payload, true);
                if (!is_array($decoded)) {
                    return null;
                }
                $result = [];
                foreach ($decoded as $key => $value) {
                    if (is_string($key)) {
                        $result[$key] = $value;
                    }
                }

                return $result;
            }
        }

        return null;
    }

    private function getPid(LogContextInterface $context): string
    {
        if (Coroutine::isEnabled()) {
            return getmygid().'-'.Coroutine::getCoroutineId();
        }

        return (string) getmygid();
    }
}
