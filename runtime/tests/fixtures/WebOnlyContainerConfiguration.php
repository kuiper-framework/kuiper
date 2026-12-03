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

namespace kuiper\runtime\fixtures;

use function DI\factory;

use kuiper\di\DefinitionConfiguration;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 模拟「只有 web、没有 rpc」的容器布局：只有 RequestHandlerInterface 一个 handler bean.
 */
final class WebOnlyContainerConfiguration implements DefinitionConfiguration
{
    public function getDefinitions(): array
    {
        $psr17 = new Psr17Factory();

        return [
            RequestHandlerInterface::class => factory(
                static fn (): RequestHandlerInterface => new StubWebHandler()
            ),
            ServerRequestFactoryInterface::class => factory(
                static fn (): ServerRequestFactoryInterface => $psr17
            ),
            UriFactoryInterface::class => factory(
                static fn (): UriFactoryInterface => $psr17
            ),
            UploadedFileFactoryInterface::class => factory(
                static fn (): UploadedFileFactoryInterface => $psr17
            ),
            StreamFactoryInterface::class => factory(
                static fn (): StreamFactoryInterface => $psr17
            ),
        ];
    }
}
