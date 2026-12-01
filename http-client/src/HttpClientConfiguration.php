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

use DI\Attribute\Inject;

use function DI\autowire;
use function DI\factory;

use GuzzleHttp\ClientInterface;
use kuiper\di\attribute\Bean;
use kuiper\di\attribute\ConditionalOnClass;
use kuiper\di\ComponentCollection;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;

use function kuiper\helper\env;

use kuiper\http\client\attribute\HttpClient;
use Psr\Container\ContainerInterface;

#[ConditionalOnClass(ClientInterface::class)]
class HttpClientConfiguration implements DefinitionConfiguration, ConfigAwareInterface
{
    use ConfigAwareTrait;

    public function getDefinitions(): array
    {
        $this->config->mergeWhenAbsent([
            'application' => [
                'http_client' => [
                    'default' => $this->defaultOptions(),
                ],
            ],
        ]);

        return $this->createHttpClientProxy() + [
            HttpClientFactoryInterface::class => autowire(HttpClientFactory::class),
        ];
    }

    /**
     * 默认 HTTP 客户端选项.
     *
     * `timeout`（总超时）与 `connect_timeout`（建连超时）单位都是秒，与 Guzzle
     * 语义一致，分别由 `HTTP_CLIENT_TIMEOUT` / `HTTP_CLIENT_CONNECT_TIMEOUT` 提供。
     *
     * `connect_timeout` 未配置时**不写入配置节**，由 {@see HttpClientFactory} 按
     * `timeout` 推导（建连超时不会超过总超时）；这样只调整总超时的应用不必
     * 再单独维护一个建连超时。
     *
     * @return array<string, mixed>
     */
    private function defaultOptions(): array
    {
        $options = [
            'timeout' => $this->floatEnv('HTTP_CLIENT_TIMEOUT', HttpClientFactory::DEFAULT_TIMEOUT),
            'logging' => 'true' === env('HTTP_CLIENT_LOGGING'),
            'log_format' => env('HTTP_CLIENT_LOG_FORMAT'),
            'retry' => (int) env('HTTP_CLIENT_RETRY', '0'),
        ];
        $connectTimeout = $this->floatEnv('HTTP_CLIENT_CONNECT_TIMEOUT', null);
        if (null !== $connectTimeout) {
            $options['connect_timeout'] = $connectTimeout;
        }

        return $options;
    }

    /**
     * 读取浮点型环境变量；未设置或不是数值时返回 $default（null 表示不配置）.
     */
    private function floatEnv(string $name, ?float $default): ?float
    {
        $value = env($name);
        if (!is_numeric($value)) {
            return $default;
        }

        return (float) $value;
    }

    /**
     * @param array<mixed> $options
     */
    #[Bean]
    public function httpClient(
        ContainerInterface $container,
        HttpClientFactoryInterface $httpClientFactory,
        #[Inject('application.http_client.default')]
        ?array $options,
    ): ClientInterface {
        if (isset($options['middleware']) && is_array($options['middleware'])) {
            foreach ($options['middleware'] as $i => $middleware) {
                if (is_string($middleware)) {
                    $options['middleware'][$i] = $container->get($middleware);
                }
            }
        }

        return $httpClientFactory->create($options ?? []);
    }

    /**
     * 读取组件级环境变量（HTTP_CLIENT_{组件ID}__*）.
     *
     * 与 {@see \kuiper\helper\env()} 使用相同的取值链（$_ENV → $_SERVER → getenv），
     * php-fpm（variables_order 不含 E）下 $_ENV 为空，只扫 $_ENV 会漏掉
     * getenv 注入的配置。`logging` 是布尔开关，按字面量归一化，
     * 避免 'false' 被 !empty() 判成真而反向开启日志。
     *
     * @return array<string, mixed>
     */
    private function envOptions(string $componentId): array
    {
        $prefix = 'HTTP_CLIENT_'.str_replace(['.', '\\'], '_', strtoupper($componentId)).'__';
        $options = [];
        foreach (array_merge($_ENV, $_SERVER, getenv()) as $key => $value) {
            if (!is_string($key) || !is_string($value) || !str_starts_with($key, $prefix)) {
                continue;
            }
            $name = strtolower(substr($key, strlen($prefix)));
            if ('logging' === $name) {
                $options[$name] = 'true' === strtolower($value);
            } else {
                $options[$name] = $value;
            }
        }

        return $options;
    }

    /**
     * @return array<mixed>
     */
    private function createHttpClientProxy(): array
    {
        $self = $this;
        $definitions = [];
        foreach (ComponentCollection::getComponents(HttpClient::class) as $component) {
            $componentId = $component->getComponentClass()->getName();
            $definitions[$componentId] = factory(function (ContainerInterface $container) use ($self, $component, $componentId) {
                /** @var HttpClient $attribute */
                $attribute = $component->getComponentAttribute();
                /** @var array<string, mixed> $options */
                $options = $container->get('application.http_client');
                $componentOptions = $options[$componentId] ?? [];
                $defaultOptions = $options['default'] ?? [];
                $clientOptions = array_merge($this->envOptions($componentId), is_array($componentOptions) ? $componentOptions : []);
                if (empty($clientOptions)) {
                    $httpClient = $container->get(ClientInterface::class);
                } else {
                    $httpClientFactory = $container->get(HttpClientFactoryInterface::class);
                    if (!$httpClientFactory instanceof HttpClientFactoryInterface) {
                        throw new \RuntimeException('HttpClientFactoryInterface is not available');
                    }
                    $httpClient = $self->httpClient(
                        $container,
                        $httpClientFactory,
                        array_merge(is_array($defaultOptions) ? $defaultOptions : [], $clientOptions)
                    );
                }
                if (!$httpClient instanceof ClientInterface) {
                    throw new \RuntimeException('Http client is not available');
                }
                $normalizer = $container->get(\kuiper\serializer\NormalizerInterface::class);
                if (!$normalizer instanceof \kuiper\serializer\NormalizerInterface) {
                    throw new \RuntimeException('NormalizerInterface is not available');
                }
                $docBlockFactory = $container->has(\kuiper\reflection\ReflectionDocBlockFactoryInterface::class)
                    ? $container->get(\kuiper\reflection\ReflectionDocBlockFactoryInterface::class)
                    : null;
                if (null !== $docBlockFactory && !$docBlockFactory instanceof \kuiper\reflection\ReflectionDocBlockFactoryInterface) {
                    $docBlockFactory = null;
                }
                $factory = new HttpProxyClientFactory(
                    $httpClient,
                    $normalizer,
                    $docBlockFactory
                );

                if ('' !== $attribute->getResponseParser()) {
                    $responseFactory = $container->get($attribute->getResponseParser());
                    if ($responseFactory instanceof \kuiper\rpc\client\RpcResponseFactoryInterface) {
                        $factory->setRpcResponseFactory($responseFactory);
                    }
                }

                /** @var class-string $className */
                $className = $component->getComponentClass()->getName();

                return $factory->create($className);
            });
        }

        /** @var array<string, mixed> $httpClients */
        $httpClients = $this->config->get('application.http_client', []);
        $defaultOptions = is_array($httpClients['default'] ?? null) ? $httpClients['default'] : [];
        foreach ($httpClients as $name => $options) {
            if ('default' === $name || isset($definitions[$name])) {
                continue;
            }
            $options = (is_array($options) ? $options : []) + $defaultOptions;
            $definitions[$name] = factory(function (ContainerInterface $container) use ($self, $options): ClientInterface {
                $httpClientFactory = $container->get(HttpClientFactoryInterface::class);
                if (!$httpClientFactory instanceof HttpClientFactoryInterface) {
                    throw new \RuntimeException('HttpClientFactoryInterface is not available');
                }

                return $self->httpClient($container, $httpClientFactory, $options);
            });
        }

        return $definitions;
    }
}
