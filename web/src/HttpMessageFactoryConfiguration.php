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

use kuiper\di\attribute\ConditionalOnClass;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;

use function kuiper\helper\env;

use Laminas\Diactoros\ResponseFactory;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;

#[ConditionalOnClass([
    \Slim\Psr7\Factory\ResponseFactory::class,
    \Nyholm\Psr7\Factory\Psr17Factory::class,
    ResponseFactory::class,
])]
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
     * @throws \InvalidArgumentException 如果没有找到任何可用的实现
     */
    private function autoDetectPsr7Factory(array $factories): array
    {
        foreach ($factories as $config) {
            $className = $config['class'] ?? '';
            if (is_string($className) && class_exists($className)) {
                return $this->createFactoryDefinitions($config);
            }
        }

        throw new \InvalidArgumentException('Could not detect any PSR-7 factory implementations. Please install one of: slim/psr7, nyholm/psr7, or laminas/laminas-diactoros');
    }

    /**
     * 使用指定的 PSR-7 工厂实现.
     *
     * @param array<string, array<string, mixed>> $factories 工厂配置数组
     * @param string                              $preferred 首选工厂名称
     *
     * @return array<mixed> PSR-7 工厂定义
     *
     * @throws \InvalidArgumentException 如果指定的工厂不存在或类未安装
     */
    private function useSpecificPsr7Factory(array $factories, string $preferred): array
    {
        if (!isset($factories[$preferred])) {
            throw new \InvalidArgumentException("Unknown PSR-7 factory '{$preferred}'. Available options: ".implode(', ', array_keys($factories)));
        }

        $config = $factories[$preferred];
        $className = $config['class'] ?? '';
        if (!is_string($className) || !class_exists($className)) {
            throw new \InvalidArgumentException("PSR-7 factory class '".(is_string($className) ? $className : get_debug_type($className))."' not found. Please install the required package for '{$preferred}'");
        }

        return $this->createFactoryDefinitions($config);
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
