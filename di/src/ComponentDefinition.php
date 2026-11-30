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

use DI\Definition\AutowireDefinition;
use DI\Definition\Definition;
use DI\Definition\ExtendsPreviousDefinition;
use DI\Definition\ObjectDefinition;

/**
 * 组件类的定义.
 *
 * ComponentDefinitionSource 会为每个组件类注册一个空定义。为了支持构造器注入、
 * #[Inject] 属性注入以及 LoggerAwareInterface 等 BeanAware 注入，这里让定义
 * 继续向后查找 autowiring source 提供的完整定义并合并进来。
 */
class ComponentDefinition extends AutowireDefinition implements ExtendsPreviousDefinition
{
    public function setExtendedDefinition(Definition $definition): void
    {
        if (!$definition instanceof ObjectDefinition) {
            return;
        }

        $constructorInjection = $definition->getConstructorInjection();
        if (null !== $constructorInjection) {
            $this->setConstructorInjection($constructorInjection);
        }

        foreach ($definition->getPropertyInjections() as $propertyInjection) {
            $this->addPropertyInjection($propertyInjection);
        }

        foreach ($definition->getMethodInjections() as $methodInjection) {
            $this->addMethodInjection($methodInjection);
        }

        if ($definition->isLazy()) {
            $this->setLazy(true);
        }
    }
}
