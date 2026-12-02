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

namespace kuiper\web;

use function DI\get;

use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;

use function kuiper\helper\env;

use kuiper\web\exception\MissingPsr17ImplementationException;
use Laminas\Diactoros\ResponseFactory;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;

/**
 * PSR-17 工厂装配：从 slim/psr7、nyholm/psr7、laminas-diactoros 三种实现中
 * 自动检测一种，或按 WEB_HTTP_FACTORY（application.web.http_factory）指定。
 *
 * 注意：本配置不做类级 #[ConditionalOnClass] 跳过——三种实现全都没有时，
 * 静默跳过会让 PSR-17 接口无绑定，用户只看到 PHP-DI 的 "not instantiable"，
 * 安装指引报错不可达。改为在 getDefinitions() 检测，无实现时抛出
 * MissingPsr17ImplementationException（带安装指引）。
 * nyholm/psr7 已是 kuiper/web 的硬依赖，正常安装不会走到报错分支。
 */
class HttpMessageFactoryConfiguration implements DefinitionConfiguration, ConfigAwareInterface
{
    use ConfigAwareTrait;

    public function getDefinitions(): array
    {
        $factories = [
            'slim' => [
                // 用于检测该实现是否已安装
                'class' => \Slim\Psr7\Factory\ResponseFactory::class,
                // 显式列出各 PSR-17 接口对应的工厂类，不靠命名约定推导
                'factories' => [
                    RequestFactoryInterface::class => \Slim\Psr7\Factory\RequestFactory::class,
                    ResponseFactoryInterface::class => \Slim\Psr7\Factory\ResponseFactory::class,
                    StreamFactoryInterface::class => \Slim\Psr7\Factory\StreamFactory::class,
                    UriFactoryInterface::class => \Slim\Psr7\Factory\UriFactory::class,
                    UploadedFileFactoryInterface::class => \Slim\Psr7\Factory\UploadedFileFactory::class,
                    ServerRequestFactoryInterface::class => \Slim\Psr7\Factory\ServerRequestFactory::class,
                ],
            ],
            'nyholm' => [
                'class' => \Nyholm\Psr7\Factory\Psr17Factory::class,
                // 单一工厂类实现所有接口
                'factories' => [
                    RequestFactoryInterface::class => \Nyholm\Psr7\Factory\Psr17Factory::class,
                    ResponseFactoryInterface::class => \Nyholm\Psr7\Factory\Psr17Factory::class,
                    StreamFactoryInterface::class => \Nyholm\Psr7\Factory\Psr17Factory::class,
                    UriFactoryInterface::class => \Nyholm\Psr7\Factory\Psr17Factory::class,
                    UploadedFileFactoryInterface::class => \Nyholm\Psr7\Factory\Psr17Factory::class,
                    ServerRequestFactoryInterface::class => \Nyholm\Psr7\Factory\Psr17Factory::class,
                ],
            ],
            'laminas-diactoros' => [
                'class' => ResponseFactory::class,
                'factories' => [
                    RequestFactoryInterface::class => \Laminas\Diactoros\RequestFactory::class,
                    ResponseFactoryInterface::class => ResponseFactory::class,
                    StreamFactoryInterface::class => \Laminas\Diactoros\StreamFactory::class,
                    UriFactoryInterface::class => \Laminas\Diactoros\UriFactory::class,
                    UploadedFileFactoryInterface::class => \Laminas\Diactoros\UploadedFileFactory::class,
                    ServerRequestFactoryInterface::class => \Laminas\Diactoros\ServerRequestFactory::class,
                ],
            ],
        ];

        $preferred = $this->config->getString('application.web.http_factory', env('WEB_HTTP_FACTORY', '') ?? '');

        // 如果没有指定偏好,尝试自动检测
        if ('' === $preferred) {
            return $this->autoDetectPsr7Factory($factories);
        }

        return $this->useSpecificPsr7Factory($factories, $preferred);
    }

    /**
     * 自动检测可用的 PSR-7 工厂实现.
     *
     * @param array<string, array<string, mixed>> $factories 工厂配置数组
     *
     * @return array<mixed> PSR-7 工厂定义
     *
     * @throws MissingPsr17ImplementationException 没有任何实现可用时（带安装指引）
     */
    private function autoDetectPsr7Factory(array $factories): array
    {
        foreach ($factories as $config) {
            $className = $config['class'] ?? '';
            if (is_string($className) && $this->classExists($className)) {
                return $this->createFactoryDefinitions($config);
            }
        }

        throw new MissingPsr17ImplementationException();
    }

    /**
     * 使用指定的 PSR-7 工厂实现.
     *
     * @param array<string, array<string, mixed>> $factories 工厂配置数组
     * @param string                              $preferred 首选工厂名称
     *
     * @return array<mixed> PSR-7 工厂定义
     *
     * @throws \InvalidArgumentException           指定的工厂名不在候选清单
     * @throws MissingPsr17ImplementationException 指定的实现未安装（带安装指引）
     */
    private function useSpecificPsr7Factory(array $factories, string $preferred): array
    {
        if (!isset($factories[$preferred])) {
            throw new \InvalidArgumentException("Unknown PSR-7 factory '{$preferred}'. Available options: ".implode(', ', array_keys($factories)));
        }

        $config = $factories[$preferred];
        $className = $config['class'] ?? '';
        if (!is_string($className) || !$this->classExists($className)) {
            throw new MissingPsr17ImplementationException(sprintf("PSR-7 factory class '%s' for '%s' not found. Please install the required package ".'(e.g. composer require %s), or unset WEB_HTTP_FACTORY to auto-detect an installed implementation', is_string($className) ? $className : get_debug_type($className), $preferred, str_contains($preferred, 'slim') ? 'slim/psr7' : (str_contains($preferred, 'laminas') ? 'laminas/laminas-diactoros' : 'nyholm/psr7')));
        }

        return $this->createFactoryDefinitions($config);
    }

    /**
     * 类是否已安装（供测试覆盖，模拟「无任何 PSR-17 实现」的环境）.
     */
    protected function classExists(string $className): bool
    {
        return class_exists($className);
    }

    /**
     * 创建 PSR-7 工厂定义.
     *
     * @param array<string, mixed> $config 工厂配置
     *
     * @return array<mixed> 工厂定义数组
     */
    private function createFactoryDefinitions(array $config): array
    {
        $factories = $config['factories'] ?? [];
        if (!is_array($factories)) {
            throw new \InvalidArgumentException('PSR-7 factory config must contain a factories map');
        }

        $definitions = [];
        foreach ($factories as $interface => $class) {
            if (is_string($interface) && is_string($class)) {
                $definitions[$interface] = get($class);
            }
        }

        return $definitions;
    }
}
