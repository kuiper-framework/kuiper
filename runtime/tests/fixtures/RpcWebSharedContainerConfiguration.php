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
use kuiper\runtime\MappedRequestHandler;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 模拟「web + rpc 共存」应用的容器布局（下游 ip-server 升级实测的形态）：
 *
 * - WebConfiguration 的 requestHandler #[Bean] 返回类型是 RequestHandlerInterface，
 *   按 bean 命名规则占用 RequestHandlerInterface::class 这个 bean 名；
 * - RpcServerConfiguration 注册的入口分发器占用 MappedRequestHandler::class。
 *
 * 入口 index.php 返回的是 $container->get(MappedRequestHandler::class)。
 */
final class RpcWebSharedContainerConfiguration implements DefinitionConfiguration
{
    public function getDefinitions(): array
    {
        $psr17 = new Psr17Factory();

        return [
            RequestHandlerInterface::class => factory(
                static fn (): RequestHandlerInterface => new StubWebHandler()
            ),
            MappedRequestHandler::class => factory(
                static fn (): MappedRequestHandler => new MappedRequestHandler(
                    new StubWebHandler(),
                    [[MappedRequestHandler::byPathPrefix('/rpc'), new StubRpcHandler()]],
                )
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
