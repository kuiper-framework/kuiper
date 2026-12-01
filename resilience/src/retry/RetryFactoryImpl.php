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

namespace kuiper\resilience\retry;

use kuiper\helper\Arrays;
use kuiper\helper\ConfigInterface;
use kuiper\helper\Text;
use kuiper\resilience\core\Clock;
use kuiper\resilience\core\CounterFactory;
use kuiper\resilience\core\SimpleClock;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * 重试器工厂的默认实现.
 *
 * 与 v0.8 的差异：不再依赖 swoole 连接池与动态代理（v0.9 已移除
 * ConnectionProxyGenerator::generate()），改为按名称缓存 Retry 实例；
 * 配置从 {@see ConfigInterface} 的 `application.resilience.retry` 读取。
 *
 * 配置结构示例：
 *
 *     'application' => [
 *         'resilience' => [
 *             'retry' => [
 *                 'default' => [
 *                     'max_attempts' => 3,
 *                     'wait_duration' => 500,
 *                     'interval_function' => 'exponential_backoff',
 *                     'jitter' => 0.1,
 *                     'max_interval' => 10000,
 *                     'ignore_exceptions' => [\InvalidArgumentException::class],
 *                 ],
 *                 'orderService::createOrder' => [
 *                     'max_attempts' => 5,
 *                 ],
 *             ],
 *         ],
 *     ]
 *
 * 名称中的 `::` 之后的部分（通常是方法名）不参与配置查找。
 */
class RetryFactoryImpl implements RetryFactory
{
    /**
     * 配置路径.
     */
    public const CONFIG_KEY = 'application.resilience.retry';

    private readonly Clock $clock;

    /**
     * 按名称缓存的重试器实例.
     *
     * @var array<string, Retry>
     */
    private array $retryList = [];

    /**
     * 预设的配置片段，优先级低于 `application.resilience.retry` 中的配置.
     *
     * @var array<string, array<string, mixed>>
     */
    private readonly array $options;

    /**
     * @param Clock|null                          $clock   等待时钟，默认使用 SimpleClock
     * @param array<string, array<string, mixed>> $options 预设配置，结构同 application.resilience.retry
     */
    public function __construct(
        private readonly ConfigInterface $config,
        private readonly CounterFactory $counterFactory,
        private readonly EventDispatcherInterface $eventDispatcher,
        ?Clock $clock = null,
        array $options = [],
    ) {
        $this->clock = $clock ?? new SimpleClock();
        $this->options = $options;
    }

    /**
     * {@inheritDoc}
     */
    public function create(string $name): Retry
    {
        if (!isset($this->retryList[$name])) {
            $retry = new RetryImpl(
                $name,
                $this->createConfig($name),
                $this->clock,
                $this->counterFactory
            );
            $retry->setEventDispatcher($this->eventDispatcher);
            $this->retryList[$name] = $retry;
        }

        return $this->retryList[$name];
    }

    /**
     * 返回所有已创建的重试器.
     *
     * @return array<string, Retry>
     */
    public function getRetryList(): array
    {
        return $this->retryList;
    }

    /**
     * 根据名称读取配置并构建 {@see RetryConfig}.
     */
    public function createConfig(string $name): RetryConfig
    {
        $configName = explode('::', $name)[0];
        // 后合并的优先级高：配置文件（default < 服务名 < 完整名）覆盖预设 options
        $options = Arrays::filter(array_merge(
            $this->options['default'] ?? [],
            $this->options[$configName] ?? [],
            $this->options[$name] ?? [],
            $this->getDefaultOptions(),
            $this->getOptions($configName),
            $this->getOptions($name),
        ));
        if (empty($options)) {
            return RetryConfig::ofDefaults();
        }
        /** @var string|null $intervalFunction */
        $intervalFunction = $options['interval_function'] ?? null;
        if (is_string($intervalFunction)) {
            $options['interval_function'] = RetryConfig::createIntervalFunction($intervalFunction);
        }
        $configBuilder = RetryConfig::builder();
        $this->assertKnownOptions($options, $configBuilder);
        Arrays::assign($configBuilder, $options);

        return $configBuilder->build();
    }

    /**
     * 校验外部配置的键名都能被 {@see Arrays::assign} 消费.
     *
     * Arrays::assign 对无匹配 setter 的键是静默丢弃的，`failure_rate_treshold`
     * 这类拼写错误会让重试器静默使用默认配置，必须在边界上拦住。
     *
     * @param array<string, mixed> $options
     */
    private function assertKnownOptions(array $options, RetryConfigBuilder $builder): void
    {
        $unknown = [];
        foreach (array_keys($options) as $key) {
            if (!is_string($key) || !method_exists($builder, 'set'.Text::camelCase($key))) {
                $unknown[] = is_string($key) ? $key : '(non-string key)';
            }
        }
        if (!empty($unknown)) {
            throw new \InvalidArgumentException(sprintf('Unknown retry option(s) "%s" in %s, supported options: max_attempts, wait_duration, interval_function, retry_on_result, retry_on_exception, retry_exceptions, ignore_exceptions, fail_after_max_attempts, jitter, max_interval', implode('", "', $unknown), self::CONFIG_KEY));
        }
    }

    /**
     * 读取 `application.resilience.retry.default` 配置片段.
     *
     * @return array<string, mixed>
     */
    private function getDefaultOptions(): array
    {
        $options = $this->getNamedOptions('default');
        if (!is_array($options)) {
            return [];
        }

        /** @var array<string, mixed> $options */
        return $options;
    }

    /**
     * 读取 `application.resilience.retry.{name}` 配置片段.
     *
     * 注意：名称（如服务名 demo.DemoService）本身可能包含点号，
     * 因此先取整个 retry 段再按键查找，而不是拼接点分路径。
     *
     * @return array<string, mixed>
     */
    private function getOptions(string $name): array
    {
        $options = $this->getNamedOptions($name);
        if (!is_array($options)) {
            return [];
        }

        /** @var array<string, mixed> $options */
        return $options;
    }

    /**
     * @return mixed
     */
    private function getNamedOptions(string $name): mixed
    {
        $all = $this->config->get(self::CONFIG_KEY);
        if (!is_array($all)) {
            return [];
        }

        return $all[$name] ?? [];
    }
}
