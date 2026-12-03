<?php

declare(strict_types=1);

return [
    'component_scan' => [
        'KuiperE2e\\',
    ],
    'configuration' => [
        kuiper\logger\LoggerConfiguration::class,
        kuiper\web\HttpMessageFactoryConfiguration::class,
        kuiper\web\WebConfiguration::class,
        kuiper\rpc\RpcServerConfiguration::class,
        KuiperE2e\E2eConfiguration::class,
    ],
];
