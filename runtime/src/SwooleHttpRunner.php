<?php

declare(strict_types=1);

namespace kuiper\runtime;

use function kuiper\helper\describe_error;
use function kuiper\helper\env;

use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Http\Server as SwooleHttpServer;
use Symfony\Component\Runtime\RunnerInterface;

/**
 * Swoole HTTP 服务器 runner.
 *
 * 通过环境变量 SERVER_MODE=swoole 启用：
 *
 * ```bash
 * SERVER_MODE=swoole php public/index.php
 * ```
 *
 * 每个 worker 进程在 onWorkerStart 时构建独立的应用容器，避免 fork 后
 * 共享数据库/Redis 连接导致的协议错乱。
 */
final class SwooleHttpRunner implements RunnerInterface
{
    use RequestLifecycleTrait;

    /**
     * 运行模式标识（事件里的 runtime 字段）.
     */
    public const RUNTIME_SWOOLE = 'swoole';

    /**
     * @param \Closure(): array{0: RequestHandlerInterface, 1: ServerRequestCreator, 2: ?EventDispatcherInterface} $applicationFactory
     *                                                                                                                                 在 worker 进程内构建 handler、请求工厂与事件分发器
     */
    public function __construct(
        private readonly \Closure $applicationFactory,
    ) {
    }

    public function run(): int
    {
        if (!extension_loaded('swoole')) {
            throw new \RuntimeException('SERVER_MODE=swoole 需要安装 ext-swoole 扩展');
        }

        $server = new SwooleHttpServer(
            (string) env('SWOOLE_HOST', '0.0.0.0'),
            (int) env('SWOOLE_PORT', '8080'),
            SWOOLE_PROCESS,
            SWOOLE_SOCK_TCP
        );

        $coroutineEnabled = 'true' === env('SWOOLE_ENABLE_COROUTINE', 'false');
        $server->set([
            'worker_num' => (int) env('SWOOLE_WORKER_NUM', '4'),
            'enable_coroutine' => $coroutineEnabled,
            'max_request' => (int) env('SWOOLE_MAX_REQUEST', '0'),
            'log_level' => (int) env('SWOOLE_LOG_LEVEL', '4'),
        ]);

        $handler = null;
        $requestCreator = null;
        $dispatcher = null;

        $server->on('workerStart', function () use (&$handler, &$requestCreator, &$dispatcher): void {
            // 事件分发器与 handler 必须来自同一个容器（容器里的 Telemetry 是单例）
            [$handler, $requestCreator, $dispatcher] = ($this->applicationFactory)();
        });

        $server->on('request', function (SwooleRequest $request, SwooleResponse $response) use (&$handler, &$requestCreator, &$dispatcher, $coroutineEnabled): void {
            if (null === $handler || null === $requestCreator) {
                [$handler, $requestCreator, $dispatcher] = ($this->applicationFactory)();
            }

            // 协程模式下多个请求会交错执行，不能改写超全局变量
            $globals = $coroutineEnabled ? null : $this->backupGlobals();
            if (null !== $globals) {
                $this->populateGlobals($request);
            }

            $psrRequest = $this->toPsrRequest($requestCreator, $request);
            $this->dispatchRequestStarted($dispatcher, $psrRequest, self::RUNTIME_SWOOLE);
            $startNanos = hrtime(true);

            try {
                $psrResponse = $handler->handle($psrRequest);

                $response->status($psrResponse->getStatusCode(), $psrResponse->getReasonPhrase());
                foreach ($psrResponse->getHeaders() as $name => $values) {
                    $response->header((string) $name, 1 === count($values) ? $values[0] : array_values($values));
                }
                $response->end((string) $psrResponse->getBody());
                $this->dispatchRequestFinished(
                    $dispatcher,
                    $psrRequest,
                    $psrResponse,
                    null,
                    $this->elapsedSeconds($startNanos),
                    self::RUNTIME_SWOOLE
                );
            } catch (\Throwable $e) {
                $this->dispatchRequestFinished(
                    $dispatcher,
                    $psrRequest,
                    null,
                    $e,
                    $this->elapsedSeconds($startNanos),
                    self::RUNTIME_SWOOLE
                );
                error_log('swoole request failed: '.describe_error($e));
                $response->status(500);
                $response->header('Content-Type', 'text/plain; charset=utf-8');
                $response->end('Internal Server Error');
            } finally {
                if (null !== $globals) {
                    $this->restoreGlobals($globals);
                }
            }
        });

        $server->start();

        return 0;
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: array<string, mixed>, 5: array<string, mixed>}
     */
    private function backupGlobals(): array
    {
        return [$_SERVER, $_GET, $_POST, $_COOKIE, $_REQUEST, $_FILES];
    }

    /**
     * @param array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>, 3: array<string, mixed>, 4: array<string, mixed>, 5: array<string, mixed>} $globals
     */
    private function restoreGlobals(array $globals): void
    {
        [$_SERVER, $_GET, $_POST, $_COOKIE, $_REQUEST, $_FILES] = $globals;
    }

    /**
     * 同步请求级超全局变量，兼容仍读取 $_GET/$_POST/$_SERVER 的旧代码.
     */
    private function populateGlobals(SwooleRequest $request): void
    {
        $env = $this->serverEnv($request);
        $_SERVER = array_merge($_SERVER, $env);
        $_GET = $request->get ?? [];
        $_POST = $request->post ?? [];
        $_COOKIE = $request->cookie ?? [];
        $_FILES = $request->files ?? [];
        // 与 PHP 原生 request_order=GP 一致：POST 覆盖 GET
        $_REQUEST = $_POST + $_GET;
    }

    private function toPsrRequest(ServerRequestCreator $creator, SwooleRequest $request): ServerRequestInterface
    {
        $env = $this->serverEnv($request);

        return $creator->fromArrays(
            $env,
            $request->header ?? [],
            $request->cookie ?? [],
            $request->get ?? [],
            empty($request->post) ? null : $request->post,
            $request->files ?? [],
            false === ($raw = $request->rawContent()) || '' === $raw ? null : $raw
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function serverEnv(SwooleRequest $request): array
    {
        $server = $request->server ?? [];
        $headers = $request->header ?? [];
        $https = !empty($server['https']) && 'off' !== $server['https'];

        $env = [
            'REQUEST_METHOD' => strtoupper((string) ($server['request_method'] ?? 'GET')),
            'REQUEST_URI' => (string) ($server['request_uri'] ?? '/'),
            'QUERY_STRING' => (string) ($server['query_string'] ?? ''),
            'SERVER_PROTOCOL' => 'HTTP/'.($server['server_protocol'] ?? '1.1'),
            'SERVER_NAME' => (string) ($server['server_name'] ?? 'localhost'),
            'SERVER_PORT' => (string) ($server['server_port'] ?? ($https ? 443 : 80)),
            'REMOTE_ADDR' => (string) ($server['remote_addr'] ?? ''),
            'REMOTE_PORT' => (string) ($server['remote_port'] ?? ''),
            'REQUEST_SCHEME' => $https ? 'https' : 'http',
            'HTTPS' => $https ? 'on' : '',
        ];

        foreach ($headers as $name => $value) {
            $env['HTTP_'.strtoupper(str_replace('-', '_', (string) $name))] = $value;
        }

        if (isset($headers['host'])) {
            $env['HTTP_HOST'] = $headers['host'];
        }
        if (isset($headers['content-type'])) {
            $env['CONTENT_TYPE'] = $headers['content-type'];
        }
        if (isset($headers['content-length'])) {
            $env['CONTENT_LENGTH'] = $headers['content-length'];
        }

        return $env;
    }
}
