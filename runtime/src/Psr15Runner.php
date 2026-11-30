<?php

declare(strict_types=1);

namespace kuiper\runtime;

use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Component\Runtime\RunnerInterface;

/**
 * 普通 PHP SAPI（php -S、php-fpm、FrankenPHP classic 模式）的 PSR-15 runner.
 */
class Psr15Runner implements RunnerInterface
{
    use RequestLifecycleTrait;

    /**
     * 运行模式标识（事件里的 runtime 字段）.
     */
    public const RUNTIME_PHP = 'php';

    /**
     * @param EventDispatcherInterface|null $dispatcher 请求生命周期事件分发器
     */
    public function __construct(
        private readonly RequestHandlerInterface $handler,
        private readonly ServerRequestCreator $requestCreator,
        private readonly ?EventDispatcherInterface $dispatcher = null,
    ) {
    }

    public function run(): int
    {
        $request = $this->requestCreator->fromGlobals();
        $this->dispatchRequestStarted($this->dispatcher, $request, self::RUNTIME_PHP);
        $startNanos = hrtime(true);

        try {
            $response = $this->handler->handle($request);
        } catch (\Throwable $e) {
            $this->dispatchRequestFinished(
                $this->dispatcher,
                $request,
                null,
                $e,
                $this->elapsedSeconds($startNanos),
                self::RUNTIME_PHP
            );

            throw $e;
        }

        $this->dispatchRequestFinished(
            $this->dispatcher,
            $request,
            $response,
            null,
            $this->elapsedSeconds($startNanos),
            self::RUNTIME_PHP
        );
        $this->emit($response);

        return 0;
    }

    private function emit(ResponseInterface $response): void
    {
        $statusCode = $response->getStatusCode();
        http_response_code($statusCode);
        foreach ($response->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                header(sprintf('%s: %s', $name, $value), false, $statusCode);
            }
        }
        echo (string) $response->getBody();
    }
}
