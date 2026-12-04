<?php

declare(strict_types=1);

use Psr\Container\ContainerInterface;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

// e2e fixture：web + task 共存的最小应用，入口形态与下游真实应用一致
return function (ContainerInterface $container) {
    return $container->get(\Psr\Http\Server\RequestHandlerInterface::class);
};
