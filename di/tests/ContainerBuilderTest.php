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

use Composer\Autoload\ClassLoader;
use kuiper\helper\Config;
use PHPUnit\Framework\TestCase;

class ContainerBuilderTest extends TestCase
{
    private function createBuilder(): ContainerBuilder
    {
        return new ContainerBuilder($this->createMock(ClassLoader::class), Config::create([]));
    }

    public function testWriteProxiesToFileWithoutDirectoryThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The proxy directory must be specified');
        $this->createBuilder()->writeProxiesToFile(true);
    }

    public function testWriteProxiesToFileIsRejectedOnPhp84AndLater(): void
    {
        // PHP 8.4+ 下 PHP-DI 走 NativeProxyFactory（原生 lazy proxy，永不落盘），
        // 此前 proxyDirectory 会被静默丢弃；现在应显式报错
        if (\PHP_VERSION_ID < 80400) {
            $this->markTestSkipped('Requires PHP >= 8.4 (NativeProxyFactory)');
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('never written to disk');
        $this->createBuilder()->writeProxiesToFile(true, 'tmp/proxies');
    }
}
