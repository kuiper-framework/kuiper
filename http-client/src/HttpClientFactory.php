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

namespace kuiper\http\client;

use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\MessageFormatter;
use GuzzleHttp\Middleware;
use kuiper\swoole\pool\ConnectionProxyGenerator;
use kuiper\swoole\pool\PoolFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

class HttpClientFactory implements HttpClientFactoryInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    public function __construct(private readonly PoolFactoryInterface $poolFactory)
    {
    }

    public function create(array $options = []): ClientInterface
    {
        if (!isset($options['timeout'])) {
            // set default timeout
            $options['timeout'] = 60.0;
        }

        // the original push order: logging, retry, then the input middleware
        $middlewares = [];
        if (!empty($options['logging'])) {
            $format = strtoupper($options['log_format'] ?? 'clf');
            if (defined(MessageFormatter::class.'::'.$format)) {
                $format = constant(MessageFormatter::class.'::'.$format);
            }
            $formatter = new MessageFormatter($format);
            $middlewares[] = Middleware::log($this->logger, $formatter, strtolower($options['log_level'] ?? 'info'));
        }
        if (!empty($options['retry'])) {
            if (is_callable($options['retry'])) {
                $middlewares[] = $options['retry'];
            } else {
                $middlewares[] = Middleware::retry($this->createRetryCallback((int)$options['retry']));
            }
        }

        if (!empty($options['middleware'])) {
            $middlewares = array_merge($middlewares, $options['middleware']);
            unset($options['middleware']);
        }

        if (isset($options['handler'])) {
            // a caller-provided handler is shared by every pooled client:
            // apply the middleware once here, not once per connection.
            // the handler is used as-is — the factory does not add the
            // default middleware that HandlerStack::create() would.
            foreach ($middlewares as $middleware) {
                $options['handler']->push($middleware);
            }
            $factoryMiddlewares = [];
        } else {
            $factoryMiddlewares = $middlewares;
        }

        /** @var ClientInterface $client */
        $client = ConnectionProxyGenerator::create($this->poolFactory, ClientInterface::class, static function () use ($options, $factoryMiddlewares) {
            // The handler must live inside the connection factory: each pooled client
            // gets its own handler, so that resetting the pool also discards the curl
            // handles cached in the handler.
            if (!isset($options['handler'])) {
                $options['handler'] = HandlerStack::create();
                foreach ($factoryMiddlewares as $middleware) {
                    $options['handler']->push($middleware);
                }
            }

            return new Client($options);
        });

        return $client;
    }

    public function createRetryCallback(int $maxRetries): callable
    {
        return static function ($retries, RequestInterface $req, ResponseInterface $resp = null, Exception $e = null) use ($maxRetries): bool {
            if ($retries >= $maxRetries) {
                return false;
            }
            if ($e instanceof ConnectException) {
                return true;
            }
            if (null !== $resp && $resp->getStatusCode() >= 500) {
                return true;
            }

            return false;
        };
    }
}
