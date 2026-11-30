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

use kuiper\rpc\JsonRpcErrorCode;
use kuiper\rpc\transporter\message\HttpTransportRequest;
use kuiper\rpc\transporter\message\HttpTransportResponse;
use kuiper\rpc\transporter\message\TransportResponseInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * 将 PSR-7 请求桥接为 RpcServer 的 TransportRequest.
 *
 * 任意 PSR-15 兼容的 HTTP 服务器（Slim、FrankenPHP、Swoole 等）
 * 都可以把请求交给这个 handler 处理 JSON-RPC 调用。
 */
final class JsonRpcHttpRequestHandler implements RequestHandlerInterface
{
    private const CONTENT_TYPE_JSON = 'application/json';

    private const JSONRPC_VERSION = '2.0';

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly RpcServer $rpcServer,
        private readonly ResponseFactoryInterface $responseFactory,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $transportRequest = new HttpTransportRequest(
            (string) $request->getUri(),
            $request->getMethod(),
            $this->readBody($request),
            $this->flattenHeaders($request)
        );

        try {
            $transportResponse = $this->rpcServer->handle($transportRequest);
        } catch (\JsonException $e) {
            $this->logger->warning('Invalid JSON-RPC request: malformed json', ['exception' => $e]);

            return $this->createErrorResponse(JsonRpcErrorCode::PARSE_ERROR, 'Parse error');
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning('Invalid JSON-RPC request', ['exception' => $e]);

            return $this->createErrorResponse(JsonRpcErrorCode::INVALID_REQUEST, 'Invalid request');
        } catch (\Throwable $e) {
            $this->logger->error('JSON-RPC internal error', ['exception' => $e]);

            return $this->createErrorResponse(JsonRpcErrorCode::INTERNAL_ERROR, 'Internal error');
        }

        return $this->toPsrResponse($transportResponse);
    }

    private function toPsrResponse(TransportResponseInterface $transportResponse): ResponseInterface
    {
        $statusCode = $transportResponse instanceof HttpTransportResponse
            ? $transportResponse->getStatusCode()
            : 200;
        $headers = $transportResponse instanceof HttpTransportResponse
            ? $transportResponse->getHeaders()
            : ['Content-Type' => self::CONTENT_TYPE_JSON];

        $response = $this->responseFactory->createResponse($statusCode);
        foreach ($headers as $name => $value) {
            if (!is_string($name)) {
                continue;
            }
            if (is_array($value)) {
                $value = array_values(array_filter($value, 'is_string'));
            } elseif (!is_string($value)) {
                $value = '';
            }
            $response = $response->withHeader($name, $value);
        }
        $response->getBody()->write($transportResponse->getContent());

        return $response;
    }

    private function readBody(ServerRequestInterface $request): string
    {
        $body = $request->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }

        return (string) $body;
    }

    /**
     * @return array<string, string>
     */
    private function flattenHeaders(ServerRequestInterface $request): array
    {
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[$name] = implode(', ', $values);
        }

        return $headers;
    }

    private function createErrorResponse(JsonRpcErrorCode $errorCode, string $message): ResponseInterface
    {
        $content = json_encode([
            'jsonrpc' => self::JSONRPC_VERSION,
            'error' => [
                'code' => $errorCode->value,
                'message' => $message,
            ],
            'id' => null,
        ], JSON_THROW_ON_ERROR);

        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', self::CONTENT_TYPE_JSON);
        $response->getBody()->write($content);

        return $response;
    }
}
