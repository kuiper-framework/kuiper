<?php

declare(strict_types=1);

return [
    // kuiper\task\command 的 component_scan 让 TaskWorkerCommand 进入
    // 命令表（与包 composer.json extra.kuiper.component-scan 同效；
    // fixture 显式声明最可靠）
    'component_scan' => [
        'E2eProcess\\',
        'kuiper\\task\\command\\',
    ],
    'configuration' => [
        kuiper\console\ConsoleApplicationConfiguration::class,
        kuiper\event\EventConfiguration::class,
        kuiper\logger\LoggerConfiguration::class,
        kuiper\web\HttpMessageFactoryConfiguration::class,
        kuiper\web\WebConfiguration::class,
        kuiper\task\FileTaskConfiguration::class,
    ],
];
