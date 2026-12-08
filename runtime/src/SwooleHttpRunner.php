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

namespace kuiper\runtime;

use function kuiper\helper\describe_error;
use function kuiper\helper\env;
use function kuiper\helper\env_bool;

use kuiper\runtime\event\WorkerStartEvent;
use kuiper\runtime\event\WorkerStopEvent;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Container\ContainerInterface;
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
 *
 * 服务器扩展点（{@see SwooleServerExtension}，由 Runtime 从容器探测注入）
 * 用于给 server 增加可选能力（如 task worker）；未注入时行为与改造前完全一致。
 */
final class SwooleHttpRunner implements RunnerInterface
{
    use RequestLifecycleTrait;

    /**
     * 运行模式标识（事件里的 runtime 字段）.
     */
    public const RUNTIME_SWOOLE = 'swoole';

    /**
     * @param \Closure(): array{0: RequestHandlerInterface, 1: ServerRequestCreator, 2: ?EventDispatcherInterface, 3: ContainerInterface} $applicationFactory
     *                                                                                                                                                        在 worker 进程内构建 handler、请求工厂、事件分发器与容器
     * @param SwooleServerExtension|null                                                                                                  $serverExtension    服务器扩展点（如 task worker）；null 表示无扩展
     */
    public function __construct(
        private readonly \Closure $applicationFactory,
        private readonly ?SwooleServerExtension $serverExtension = null,
    ) {
    }

    /**
     * 当前 worker 进程的应用容器（onWorkerStart 构建后赋值）；
     * 扩展点的 onTask 回调经容器访问器取用.
     */
    private ?ContainerInterface $workerContainer = null;

    /**
     * 从环境变量构建 swoole HTTP server 设置.
     *
     * `SWOOLE_ENABLE_COROUTINE` 默认 **true**：与 v0.8（`application.swoole.
     * enable_coroutine` 默认 true）及 Swoole HTTP server 自身默认一致。协程
     * 客户端（`Swoole\Coroutine\*`）在非协程 worker 中执行 IO 会永久挂起，
     * 默认开启避免下游沿用连接池 + 协程客户端时静默挂死 worker。
     *
     * `SWOOLE_PACKAGE_MAX_LENGTH` 未设置时不写入 settings，保持 Swoole 自身
     * 默认（2MB）——避免静默放大请求体上限带来的内存压力。下游有大请求体
     * （图片上传等）时需显式设置该变量，否则超限连接会被 Swoole 直接断开
     * （v0.8 默认 10MB，迁移时需按业务上限显式配置）。
     *
     * @return array<string, mixed>
     */
    public static function serverSettings(): array
    {
        $settings = [
            'worker_num' => (int) env('SWOOLE_WORKER_NUM', '4'),
            'enable_coroutine' => env_bool('SWOOLE_ENABLE_COROUTINE', true),
            'max_request' => (int) env('SWOOLE_MAX_REQUEST', '0'),
            'log_level' => (int) env('SWOOLE_LOG_LEVEL', '4'),
        ];
        $packageMaxLength = env('SWOOLE_PACKAGE_MAX_LENGTH');
        if (null !== $packageMaxLength) {
            $settings['package_max_length'] = (int) $packageMaxLength;
        }

        return $settings;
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

        $settings = self::serverSettings();
        $coroutineEnabled = (bool) $settings['enable_coroutine'];
        if (!$coroutineEnabled) {
            // 非协程 worker 里调用 Swoole 协程客户端会在 IO 上永久挂起且
            // 不产生任何异常日志（挂起链如 SingleConnectionPool →
            // CoroutineAwareLock → PG::connect）——启动时显式提示，避免
            // 下游把「请求超时、无日志」误判为其它故障
            error_log(
                '[kuiper\runtime] SWOOLE_ENABLE_COROUTINE=false：worker 以非协程模式同步执行请求。'
                .'Swoole 协程客户端（Swoole\Coroutine\*，如 PostgreSQL/MySQL/Redis 协程客户端）'
                .'在非协程上下文执行 IO 会永久挂起（请求超时且无错误日志）；使用此类客户端或'
                .'依赖协程的连接池时必须设置 SWOOLE_ENABLE_COROUTINE=true（或删除该变量使用默认开启）'
            );
        }
        // 扩展点的附加设置（如 task_worker_num）后并入：扩展点只在
        // 显式启用（SWOOLE_TASK_WORKER_NUM>0）时存在，默认 0 时与现状一致
        if (null !== $this->serverExtension) {
            $settings += $this->serverExtension->getServerSettings();
        }
        $server->set($settings);

        $handler = null;
        $requestCreator = null;
        $dispatcher = null;
        // 闭包形式的容器访问器：扩展点 configure() 在 start 前调用，
        // 此时容器尚未构建，靠实例属性延迟绑定（各 worker 进程独立赋值）
        $containerAccessor = fn (): ContainerInterface => $this->workerContainer
            ?? throw new \LogicException('Worker container is not initialized yet');

        $server->on('workerStart', function (SwooleHttpServer $server, int $workerId) use (&$handler, &$requestCreator, &$dispatcher): void {
            // 事件分发器与 handler 必须来自同一个容器（容器里的 Telemetry 是单例）
            [$handler, $requestCreator, $dispatcher, $container] = ($this->applicationFactory)();
            $this->workerContainer = $container;

            // task worker 的 workerId 从 worker_num 起连续编号（含于 setting）
            $workerNum = (int) ($server->setting['worker_num'] ?? env('SWOOLE_WORKER_NUM', '4'));
            $isTaskWorker = $workerId >= $workerNum;

            if (null !== $this->serverExtension) {
                // 先于 WorkerStartEvent：事件监听器依赖的登记（如 server 实例）先就绪
                $this->serverExtension->onWorkerStart($server, $workerId, $isTaskWorker);
            }

            $this->dispatchWorkerStart($dispatcher, $workerId, $isTaskWorker);
        });

        // workerStop 必须在 start() 前注册（server running 后 Swoole 拒绝
        // 注册回调）；workerId 与 task worker 判定从回调参数取
        $server->on('workerStop', function (SwooleHttpServer $server, int $workerId) use (&$dispatcher): void {
            if (null === $dispatcher) {
                return;
            }
            $workerNum = (int) ($server->setting['worker_num'] ?? env('SWOOLE_WORKER_NUM', '4'));
            try {
                $dispatcher->dispatch(new WorkerStopEvent($workerId, $workerId >= $workerNum));
            } catch (\Throwable $e) {
                error_log('[kuiper\runtime] dispatch WorkerStopEvent failed: '.describe_error($e));
            }
        });
        if (null !== $this->serverExtension) {
            $this->serverExtension->configure($server, $containerAccessor);
        }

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
     * 分发 worker 启动事件（task worker 也分发，listener 按 isTaskWorker 区分）.
     */
    private function dispatchWorkerStart(?EventDispatcherInterface $dispatcher, int $workerId, bool $isTaskWorker): void
    {
        if (null === $dispatcher) {
            return;
        }

        try {
            $dispatcher->dispatch(new WorkerStartEvent($workerId, $isTaskWorker));
        } catch (\Throwable $e) {
            error_log('[kuiper\runtime] dispatch WorkerStartEvent failed: '.describe_error($e));
        }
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
