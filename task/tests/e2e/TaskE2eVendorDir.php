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

namespace kuiper\task\e2e;

use Composer\Autoload\ClassLoader;

/**
 * e2e fixture 复用的 composer vendor 目录定位.
 *
 * fixture 的 vendor/autoload.php 与 vendor/autoload_runtime.php 都要转发到
 * 「跑测试的那个仓库」的 vendor。目录层级在两种布局下不同——monorepo 里
 * tests 在 <根>/task/tests，拆包仓里 tests 直接在仓根——写死 dirname(__DIR__, N)
 * 在拆包仓会指到仓库上一级。这里改由进程已注册的 composer 自动加载器给出
 * vendor 目录（monorepo 根 bootstrap 与拆包仓 vendor/bin/phpunit 都会注册），
 * 两种布局同一份代码.
 */
final class TaskE2eVendorDir
{
    /**
     * 当前进程的 composer vendor 目录（其下须同时有 autoload.php 与
     * autoload_runtime.php——后者由 symfony/runtime 插件生成）.
     *
     * @throws \RuntimeException 进程内没有可用的 composer 自动加载器
     */
    public static function resolve(): string
    {
        // getRegisteredLoaders() 以 vendor 目录为键；先注册的在前
        foreach (array_keys(ClassLoader::getRegisteredLoaders()) as $vendorDir) {
            if (is_file($vendorDir.'/autoload.php') && is_file($vendorDir.'/autoload_runtime.php')) {
                return $vendorDir;
            }
        }

        throw new \RuntimeException(
            '未找到含 autoload.php 与 autoload_runtime.php 的 composer vendor 目录'
            .'（已注册自动加载器：'.implode(', ', array_keys(ClassLoader::getRegisteredLoaders())).'）'
        );
    }
}
