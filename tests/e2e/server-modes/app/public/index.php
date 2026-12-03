<?php

declare(strict_types=1);

use kuiper\runtime\MappedRequestHandler;
use Psr\Container\ContainerInterface;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

// 与下游真实应用一致的入口形态：web + rpc 共存，入口取 MappedRequestHandler。
// 回归背景：SERVER_MODE=swoole 时 worker 重建若绕过 MappedRequestHandler
// 直接取 web handler，POST /rpc 会全部 404（见 run.php 的回归断言）。
return function (ContainerInterface $container): MappedRequestHandler {
    return $container->get(MappedRequestHandler::class);
};
