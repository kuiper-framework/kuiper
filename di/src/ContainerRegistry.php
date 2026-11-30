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

use Psr\Container\ContainerInterface;

/**
 * 保存最近一次构建的容器，供无法注入容器实例的静态方法使用。
 *
 * 注意：这是一个全局状态，仅用于兼容遗留的静态 API；新代码应通过依赖注入获取服务。
 */
final class ContainerRegistry
{
    private static ?ContainerInterface $container = null;

    public static function set(?ContainerInterface $container): void
    {
        self::$container = $container;
    }

    public static function get(): ?ContainerInterface
    {
        return self::$container;
    }

    public static function clear(): void
    {
        self::$container = null;
    }
}
