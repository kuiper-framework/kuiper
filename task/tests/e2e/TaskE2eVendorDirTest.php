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
use PHPUnit\Framework\TestCase;

/**
 * e2e fixture 的 vendor 目录定位：取进程已注册的 composer 自动加载器给出的
 * vendor 目录，而不是按目录层级（dirname(__DIR__, N)）推断——后者在拆包仓
 * （tests/ 直接在仓根）会指到仓库上一级.
 */
class TaskE2eVendorDirTest extends TestCase
{
    public function testResolveReturnsRegisteredComposerVendorDir(): void
    {
        $vendorDir = TaskE2eVendorDir::resolve();

        self::assertFileExists($vendorDir.'/autoload.php');
        self::assertFileExists($vendorDir.'/autoload_runtime.php');
        // 解析结果必须来自已注册的自动加载器（键即其 vendor 目录），
        // 与 monorepo / 拆包仓的目录层级无关
        self::assertArrayHasKey($vendorDir, ClassLoader::getRegisteredLoaders());
    }
}
