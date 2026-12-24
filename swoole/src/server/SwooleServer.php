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

namespace kuiper\swoole\server;

use kuiper\swoole\Application;
use kuiper\swoole\ConnectionInfo;
use kuiper\swoole\constants\Event;
use kuiper\swoole\coroutine\Coroutine;
use kuiper\swoole\event\MessageInterface;
use kuiper\swoole\event\RequestEvent;
use kuiper\swoole\http\HttpMessageFactoryHolder;
use kuiper\swoole\http\SwooleRequestBridgeInterface;
use kuiper\swoole\http\SwooleResponseBridgeInterface;
use kuiper\swoole\pool\PoolFactoryInterface;
use kuiper\swoole\ServerPort;
use Psr\Http\Message\ResponseFactoryInterface;
use RuntimeException;
use Swoole\Runtime;
use Swoole\Server;
use Swoole\Timer;
use Throwable;
use function Co\run;

class SwooleServer extends AbstractServer
{
    protected const TAG = '['.__CLASS__.'] ';

    private ?HttpMessageFactoryHolder $httpMessageFactoryHolder = null;

    private ?SwooleRequestBridgeInterface $swooleRequestBridge = null;

    private ?SwooleResponseBridgeInterface $swooleResponseBridge = null;

    private ?Server $resource = null;

    public function getHttpMessageFactoryHolder(): HttpMessageFactoryHolder
    {
        return $this->httpMessageFactoryHolder;
    }

    public function setHttpMessageFactoryHolder(?HttpMessageFactoryHolder $httpMessageFactoryHolder): void
    {
        $this->httpMessageFactoryHolder = $httpMessageFactoryHolder;
    }

    public function getResponseFactory(): ResponseFactoryInterface
    {
        return $this->getHttpMessageFactoryHolder()->getResponseFactory();
    }

    public function getSwooleRequestBridge(): SwooleRequestBridgeInterface
    {
        return $this->swooleRequestBridge;
    }

    public function setSwooleRequestBridge(SwooleRequestBridgeInterface $swooleRequestBridge): void
    {
        $this->swooleRequestBridge = $swooleRequestBridge;
    }

    public function getSwooleResponseBridge(): SwooleResponseBridgeInterface
    {
        return $this->swooleResponseBridge;
    }

    public function setSwooleResponseBridge(SwooleResponseBridgeInterface $swooleResponseBridge): void
    {
        $this->swooleResponseBridge = $swooleResponseBridge;
    }

    public static function check(): void
    {
        if (!extension_loaded('swoole')) {
            throw new RuntimeException('extension swoole should be enabled');
        }
        if (!class_exists(Server::class)) {
            throw new RuntimeException('swoole.use_namespace should be enabled');
        }
    }

    /**
     * {@inheritdoc}
     */
    public function start(): void
    {
        self::check();
        $this->dispatch(Event::BOOTSTRAP, []);
        Coroutine::enable();
        // Build the application container inside the coroutine context before
        // the workers are forked: the workers then inherit the built container
        // and do not rebuild it on WORKER_START, so no request can slip into a
        // rebuild window. The master's boot-phase connections (PDO, curl,
        // redis) cannot be shared across fork, so they are dropped here; each
        // worker creates its own connections lazily on the first take().
        run(function (): void {
            if (Application::getInstance()->isBootstrapContainerEnabled()) {
                Application::getInstance()->getContainer();
                $this->setEventDispatcher(Application::getInstance()->getEventDispatcher());
            }
            $this->resetPools();
        });
        $ports = $this->getServerConfig()->getPorts();
        $this->createSwooleServer(array_shift($ports));
        foreach ($ports as $adapter) {
            $this->addPort($adapter);
        }
        $this->resource->start();
    }

    /**
     * {@inheritdoc}
     */
    public function reload(): void
    {
        $this->dispatch(Event::BEFORE_RELOAD, []);
        $this->resource->reload();
        $this->dispatch(Event::AFTER_RELOAD, []);
    }

    /**
     * {@inheritdoc}
     */
    public function stop(): void
    {
        $this->resource->stop();
    }

    /**
     * {@inheritdoc}
     */
    public function task($data, $taskWorkerId = -1, $onFinish = null)
    {
        return $this->resource->task($data, $taskWorkerId, $onFinish);
    }

    /**
     * {@inheritdoc}
     */
    public function finish($data): void
    {
        $this->resource->finish($data);
    }

    /**
     * {@inheritdoc}
     */
    public function getMasterPid(): int
    {
        return $this->resource->master_pid;
    }

    /**
     * {@inheritdoc}
     */
    public function isTaskWorker(): bool
    {
        return !isset($this->resource) || $this->resource->taskworker;
    }

    /**
     * {@inheritdoc}
     */
    public function send(int $clientId, string $data): void
    {
        $this->resource->send($clientId, $data);
    }

    /**
     * {@inheritdoc}
     */
    public function tick(int $millisecond, callable $callback): int
    {
        return Timer::tick($millisecond, $callback);
    }

    /**
     * {@inheritDoc}
     */
    public function after(int $millisecond, callable $callback): int
    {
        return $this->resource->after($millisecond, $callback);
    }

    public function getConnectionInfo(int $clientId): ?ConnectionInfo
    {
        $clientInfo = $this->resource->getClientInfo($clientId);
        if (empty($clientInfo)) {
            return null;
        }

        return new ConnectionInfo(
            remoteIp: (string) ($clientInfo['remote_ip'] ?? ''),
            remotePort: (int) ($clientInfo['remote_port'] ?? 0),
            serverPort: (int) ($clientInfo['server_port'] ?? 0),
            serverFd: (int) ($clientInfo['server_fd'] ?? 0),
            connectTime: (int) ($clientInfo['connect_time'] ?? 0),
            lastTime: (int) ($clientInfo['last_time'] ?? 0)
        );
    }

    public function sendMessage(MessageInterface $message, int $workerId): void
    {
        $data = serialize($message);
        if ($workerId === $this->resource->worker_id) {
            $this->dispatch(Event::PIPE_MESSAGE, [$workerId, $data]);
        } else {
            $this->resource->sendMessage($data, $workerId);
        }
    }

    public function sendMessageToAll(MessageInterface $message): void
    {
        $workers = $this->resource->setting['worker_num'] + $this->resource->setting['task_worker_num'];
        foreach (range(0, $workers - 1) as $workerId) {
            $this->sendMessage($message, $workerId);
        }
    }

    public function getResource(): ?Server
    {
        return $this->resource;
    }

    private function createSwooleServer(ServerPort $port): void
    {
        $swooleServerClass = $port->getServerType()->serverClass();
        $this->logger->info(static::TAG."Listening to {$port}");
        $this->resource = new $swooleServerClass($port->getHost(), $port->getPort(), SWOOLE_PROCESS, $port->getSockType());
        $this->resource->set($port->getSettings());

        foreach (Event::cases() as $event) {
            if (!$event->isSwooleEvent() || in_array($event, Event::requestEvents(), true)) {
                continue;
            }
            $this->attach($event);
        }

        foreach ($port->getServerType()->handledEvents() as $event) {
            $this->attach($event);
        }
    }

    private function addPort(ServerPort $port): void
    {
        /** @var Server\Port $swoolePort */
        $this->logger->info(static::TAG."Listening to {$port}");
        $swoolePort = $this->resource->listen($port->getHost(), $port->getPort(), $port->getSockType());
        $swoolePort->set($port->getSettings());

        foreach ($port->getServerType()->handledEvents() as $event) {
            // $this->logger->debug(static::TAG."attach $event->value to port ".$port->getPort());
            $swoolePort->on($event->value, $this->createEventHandler($event));
        }
    }

    private function createEventHandler(Event $eventName): callable
    {
        return function () use ($eventName) {
            // $this->logger->debug(static::TAG.'receive event '.$eventName->value);
            $args = func_get_args();
            if (Event::REQUEST === $eventName) {
                $this->onRequest(...$args);

                return;
            }
            if ($args[0] instanceof Server) {
                array_shift($args);
            }
            $this->dispatch($eventName, $args);
        };
    }

    private function attach(Event $event): void
    {
        $this->logger->debug(static::TAG."attach $event->value to server");
        $this->resource->on($event->value, $this->createEventHandler($event));
    }

    private function resetPools(): void
    {
        $container = Application::getInstance()->getContainer();
        if (!$container->has(PoolFactoryInterface::class)) {
            return;
        }
        $container->get(PoolFactoryInterface::class)->resetAll();
    }

    private function onRequest($request, $response): void
    {
        try {
            /** @var RequestEvent $event */
            $event = $this->dispatch(Event::REQUEST, [$this->getSwooleRequestBridge()->create($request)]);
            // No listener handled the request (e.g. the worker is still initializing),
            // respond 503 so that callers may retry, instead of an empty 500.
            $psrResponse = $event?->getResponse()
                ?? $this->getResponseFactory()->createResponse(503)->withHeader('Retry-After', '1');
        } catch (Throwable $e) {
            $this->logger->error(static::TAG.'handle http request failed: '.$e->getMessage()."\n"
                .$e->getTraceAsString());
            $psrResponse = $this->getResponseFactory()->createResponse(500);
        } finally {
            $this->getSwooleResponseBridge()->update($psrResponse, $response, 'HEAD' !== $request->server['request_method']);
        }
    }

    public function stats(): array
    {
        return $this->resource->stats();
    }
}
