<?php

declare(strict_types=1);

use Psr\Container\ContainerInterface;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

// 进程驱动 e2e fixture：web + task 文件驱动共存的最小应用
return function (ContainerInterface $container) {
    return $container->get(\Psr\Http\Server\RequestHandlerInterface::class);
};
