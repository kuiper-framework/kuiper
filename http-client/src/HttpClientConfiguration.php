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
use kuiper\reflection\ReflectionDocBlockFactoryInterface;
use kuiper\rpc\client\RpcResponseFactoryInterface;
use kuiper\serializer\NormalizerInterface;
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
     * 只扫 $_ENV 与 getenv()：$_SERVER 在 php-fpm（variables_order 不含 E）
     * 下同样为空，但 CGI/FastCGI 会把请求头以 HTTP_* 形式注入 $_SERVER，
     * 而 HTTP_CLIENT_ 前缀与请求头形式重叠——客户端可以伪造 proxy、verify
     * 等 Guzzle 选项（C1 级安全问题），所以 $_SERVER 不可作为配置来源。
     * getenv() 用于兜底 php-fpm 下 $_ENV 为空的环境；同名变量 $_ENV 优先，
     * 与 {@see \kuiper\helper\env()} 的取值顺序一致。`logging` 是布尔开关，
     * 按字面量归一化，避免 'false' 被 !empty() 判成真而反向开启日志。
     *
     * @return array<string, mixed>
     */
    private function envOptions(string $componentId): array
    {
        $prefix = 'HTTP_CLIENT_'.str_replace(['.', '\\'], '_', strtoupper($componentId)).'__';
        $options = [];
        // 先 getenv() 后 $_ENV：同名变量 $_ENV 覆盖 getenv()（env() 的取值顺序）
        foreach (array_merge(getenv(), $_ENV) as $key => $value) {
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
     * 为标注 #[HttpClient] 的组件创建代理定义，为配置里的命名客户端创建 client 定义.
     *
     * @return array<string, mixed>
     */
    private function createHttpClientProxy(): array
    {
        $definitions = [];
        foreach (ComponentCollection::getComponents(HttpClient::class) as $component) {
            $componentId = $component->getComponentClass()->getName();
            $definitions[$componentId] = factory(function (ContainerInterface $container) use ($component, $componentId) {
                /** @var HttpClient $attribute */
                $attribute = $component->getComponentAttribute();
                $httpClient = $this->createComponentClient($container, $componentId);
                /** @var NormalizerInterface $normalizer */
                $normalizer = $container->get(NormalizerInterface::class);
                /** @var ReflectionDocBlockFactoryInterface|null $docBlockFactory */
                $docBlockFactory = $container->has(ReflectionDocBlockFactoryInterface::class)
                    ? $container->get(ReflectionDocBlockFactoryInterface::class)
                    : null;
                $factory = new HttpProxyClientFactory($httpClient, $normalizer, $docBlockFactory);

                if ('' !== $attribute->getResponseParser()) {
                    $responseFactory = $container->get($attribute->getResponseParser());
                    if ($responseFactory instanceof RpcResponseFactoryInterface) {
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
            $definitions[$name] = factory(function (ContainerInterface $container) use ($options): ClientInterface {
                /** @var HttpClientFactoryInterface $httpClientFactory */
                $httpClientFactory = $container->get(HttpClientFactoryInterface::class);

                return $this->httpClient($container, $httpClientFactory, $options);
            });
        }

        return $definitions;
    }

    /**
     * 按组件创建底层 HTTP 客户端：无组件级配置时复用全局 ClientInterface，
     * 有配置（环境变量或 application.http_client.{id}）时用工厂按 default + 组件选项创建.
     */
    private function createComponentClient(ContainerInterface $container, string $componentId): ClientInterface
    {
        /** @var array<string, mixed> $options */
        $options = $container->get('application.http_client');
        $defaultOptions = $options['default'] ?? [];
        $componentOptions = $options[$componentId] ?? [];
        $clientOptions = array_merge($this->envOptions($componentId), is_array($componentOptions) ? $componentOptions : []);
        if ([] === $clientOptions) {
            /** @var ClientInterface */
            return $container->get(ClientInterface::class);
        }

        /** @var HttpClientFactoryInterface $httpClientFactory */
        $httpClientFactory = $container->get(HttpClientFactoryInterface::class);

        return $this->httpClient(
            $container,
            $httpClientFactory,
            array_merge(is_array($defaultOptions) ? $defaultOptions : [], $clientOptions)
        );
    }
}
