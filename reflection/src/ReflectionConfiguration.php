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

namespace kuiper\reflection;

use function DI\autowire;
use function DI\factory;

use kuiper\di\attribute\Configuration;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;

use function kuiper\helper\env;

use kuiper\reflection\resolution\UseStatementCache;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * 配置反射相关服务.
 */
#[Configuration]
class ReflectionConfiguration implements DefinitionConfiguration, ConfigAwareInterface
{
    use ConfigAwareTrait;

    public function getDefinitions(): array
    {
        // 设置默认配置
        $this->config->mergeWhenAbsent([
            'application' => [
                'reflection' => [
                    // 反射文档块工厂缓存大小，默认为 1000
                    'doc_block_cache_size' => (int) (env('REFLECTION_DOC_BLOCK_CACHE_SIZE') ?? 1000),
                ],
            ],
        ]);

        return [
            ReflectionDocBlockFactoryInterface::class => autowire(ReflectionDocBlockFactory::class)
                ->constructor(
                    $this->config->getInt('application.reflection.doc_block_cache_size')
                ),
            // metadataCache 由 kuiper/cache 提供；未安装时退回无缓存实现（可选依赖）
            UseStatementCache::class => factory(static function (ContainerInterface $container): UseStatementCache {
                $cache = $container->has('metadataCache') ? $container->get('metadataCache') : null;
                $useStatementCache = new UseStatementCache($cache instanceof CacheItemPoolInterface ? $cache : null);
                // logger 可选：未注册 LoggerConfiguration 的容器没有该绑定。
                // 不注入则 UseStatementParser 解析失败的告警被 NullLogger 吞掉
                if ($container->has(LoggerInterface::class)) {
                    $logger = $container->get(LoggerInterface::class);
                    if ($logger instanceof LoggerInterface) {
                        $useStatementCache->setLogger($logger);
                    }
                }

                return $useStatementCache;
            }),
        ];
    }
}
