<?php

declare(strict_types=1);

namespace kuiper\di;

use Psr\Container\ContainerInterface;

interface ContainerBuilderInterface
{
    public function addBeanAwareInjection(BeanAwareInjection $injection): self;

    /**
     * 是否已经注册了指定名称的 Bean 定义.
     */
    public function hasDefinition(string $name): bool;

    public function build(): ContainerInterface;
}
