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
use function DI\get;

use kuiper\cache\CacheConfiguration;
use kuiper\di\attribute\Configuration;
use kuiper\di\DefinitionConfiguration;
use kuiper\helper\ConfigAwareInterface;
use kuiper\helper\ConfigAwareTrait;

use function kuiper\helper\env;

use kuiper\reflection\resolution\UseStatementCache;

/**
 * 配置反射相关服务.
 */
#[Configuration(dependsOn: [CacheConfiguration::class])]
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
            UseStatementCache::class => autowire()->constructor(get('metadataCache')),
        ];
    }
}
