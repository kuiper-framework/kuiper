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

namespace kuiper\web\handler;

use kuiper\logger\Logger;
use kuiper\web\http\MediaType;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;
use Slim\Exception\HttpException;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Interfaces\ErrorHandlerInterface;
use Slim\Interfaces\ErrorRendererInterface;

class ErrorHandler implements ErrorHandlerInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;
    /**
     * @var ErrorRendererInterface|null
     */
    private readonly ?ErrorRendererInterface $logErrorRenderer;

    /**
     * @param array<string, ErrorRendererInterface> $errorRenderers
     */
    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly array $errorRenderers,
        ?ErrorRendererInterface $logErrorRenderer,
        ?LoggerInterface $logger,
        private readonly string $defaultContentType = MediaType::TEXT_HTML,
        private readonly string $includeStacktraceStrategy = IncludeStacktrace::NEVER,
    ) {
        $fallbackRenderer = $errorRenderers[MediaType::TEXT_PLAIN] ?? null;
        $this->logErrorRenderer = $logErrorRenderer ?? ($fallbackRenderer instanceof ErrorRendererInterface ? $fallbackRenderer : null);
        if (!isset($errorRenderers[$this->defaultContentType])) {
            throw new \InvalidArgumentException("error renderer for $this->defaultContentType not found");
        }
        $this->setLogger($logger ?? Logger::nullLogger());
    }

    /**
     * {@inheritdoc}
     */
    public function __invoke(
        ServerRequestInterface $request,
        \Throwable $exception,
        bool $displayErrorDetails,
        bool $logErrors,
        bool $logErrorDetails,
    ): ResponseInterface {
        if ($logErrors && null !== $this->logErrorRenderer) {
            $this->writeToErrorLog($request, $exception);
        }

        return $this->respond($request, $exception, $displayErrorDetails);
    }

    protected function respond(ServerRequestInterface $request, \Throwable $exception, bool $displayErrorDetails): ResponseInterface
    {
        $statusCode = $this->determineStatusCode($request, $exception);
        $contentType = self::determineContentType($request, array_keys($this->errorRenderers))
            ?? $this->defaultContentType;
        $response = $this->responseFactory->createResponse($statusCode)
            ->withHeader('Content-type', $contentType);

        if ($exception instanceof HttpMethodNotAllowedException) {
            $allowedMethods = implode(', ', $exception->getAllowedMethods());
            $response = $response->withHeader('Allow', $allowedMethods);
        }

        $renderer = $this->errorRenderers[$contentType] ?? $this->errorRenderers[$this->defaultContentType];
        $body = $renderer($exception, $displayErrorDetails);
        $response->getBody()->write($body);

        return $response;
    }

    /**
     * Write to the error log if $logErrors has been set to true.
     */
    protected function writeToErrorLog(ServerRequestInterface $request, \Throwable $exception): void
    {
        if ($exception instanceof HttpException) {
            $this->logger?->info($this->renderError($request, $exception));
        } else {
            $this->logger?->error($this->renderError($request, $exception));
        }
    }

    protected function renderError(ServerRequestInterface $request, \Throwable $exception): string
    {
        $renderer = $this->logErrorRenderer;
        if (null === $renderer) {
            return $exception->getMessage();
        }
        $content = call_user_func($renderer, $exception, $this->getIncludeStacktrace($request, $exception));

        return is_string($content) ? $content : '';
    }

    /**
     * 确定是否在错误响应中包含堆栈跟踪.
     *
     * 策略说明:
     * - ALWAYS: 始终包含堆栈跟踪（仅用于开发环境）
     * - NEVER: 从不包含堆栈跟踪（生产环境推荐）
     * - ON_TRACE_PARAM: 仅当查询参数包含 ?trace 时显示（开发环境）
     *
     * @param ServerRequestInterface $request   HTTP 请求
     * @param \Throwable             $exception 异常对象
     *
     * @return bool 是否包含堆栈跟踪
     */
    protected function getIncludeStacktrace(ServerRequestInterface $request, \Throwable $exception): bool
    {
        if ($exception instanceof HttpException) {
            return false;
        }

        return match ($this->includeStacktraceStrategy) {
            IncludeStacktrace::ALWAYS => true,
            IncludeStacktrace::NEVER => false,
            IncludeStacktrace::ON_TRACE_PARAM => isset($request->getQueryParams()['trace']),
            default => false,
        };
    }

    protected function determineStatusCode(ServerRequestInterface $request, \Throwable $exception): int
    {
        if ('OPTIONS' === $request->getMethod()) {
            return 200;
        }

        if ($exception instanceof HttpException) {
            return $exception->getCode();
        }

        return 500;
    }

    /**
     * Determine which content type we know about is wanted using Accept header.
     *
     * Note: This method is a bare-bones implementation designed specifically for
     * Slim's error handling requirements. Consider a fully-feature solution such
     * as willdurand/negotiation for any other situation.
     *
     * @param array<array-key, string> $contentTypes
     */
    public static function determineContentType(ServerRequestInterface $request, array $contentTypes): ?string
    {
        $acceptHeader = $request->getHeaderLine('Accept');
        if (str_contains($acceptHeader, ';')) {
            [$acceptHeader] = explode(';', $acceptHeader, 2);
        }
        // 对每段做 trim：标准 Accept 头第二段常带前导空格，如 "text/plain, application/json"
        $selectedContentTypes = array_intersect(
            array_map('trim', explode(',', $acceptHeader)),
            $contentTypes
        );
        $count = count($selectedContentTypes);

        if ($count > 0) {
            $current = current($selectedContentTypes);

            /*
             * Ensure other supported content types take precedence over text/plain
             * when multiple content types are provided via Accept header.
             */
            if ('text/plain' === $current && $count > 1) {
                $next = next($selectedContentTypes);

                return false === $next ? $current : $next;
            }

            return $current;
        }

        if (preg_match('/\+(json|xml)/', $acceptHeader, $matches)) {
            $mediaType = 'application/'.$matches[1];
            if (in_array($mediaType, $contentTypes, true)) {
                return $mediaType;
            }
        }

        return null;
    }
}
