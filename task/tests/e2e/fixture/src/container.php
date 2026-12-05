<?php

declare(strict_types=1);

return [
    'component_scan' => [
        'E2eTask\\',
    ],
    // fixture 显式列出配置类（与自动装配同效；path repo 休眠时
    // installed.json 聚合不覆盖 task 组件，显式声明最可靠）
    'configuration' => [
        kuiper\event\EventConfiguration::class,
        kuiper\logger\LoggerConfiguration::class,
        kuiper\web\HttpMessageFactoryConfiguration::class,
        kuiper\web\WebConfiguration::class,
        kuiper\task\file\FileTaskConfiguration::class,
        kuiper\task\TaskConfiguration::class,
    ],
];
