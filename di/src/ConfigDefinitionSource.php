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

namespace kuiper\di;

use DI\Definition\Definition;
use DI\Definition\Source\DefinitionSource;
use DI\Definition\ValueDefinition;
use kuiper\helper\ConfigInterface;

class ConfigDefinitionSource implements DefinitionSource
{
    public function __construct(
        private readonly ConfigInterface $config,
        private readonly string $prefix = 'application.',
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getDefinition(string $name): ?Definition
    {
        $value = $this->config->get($name);
        if (null !== $value || str_starts_with($name, $this->prefix)) {
            // 必须设置 name：ValueDefinition 的 name 用于循环依赖检测，
            // 匿名定义的 name 是空字符串，嵌套解析配置项时会误报循环依赖
            $definition = new ValueDefinition($value);
            $definition->setName($name);

            return $definition;
        }

        return null;
    }

    /**
     * {@inheritdoc}
     */
    public function getDefinitions(): array
    {
        return [];
    }
}
