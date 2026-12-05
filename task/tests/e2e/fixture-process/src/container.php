<?php

declare(strict_types=1);

return [
    // kuiper\task\command 的 component_scan 让 TaskWorkerCommand /
    // TaskPoolWorkerCommand 进入命令表（与包 composer.json
    // extra.kuiper.component-scan 同效；fixture 显式声明最可靠）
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
        kuiper\task\file\FileTaskConfiguration::class,
        // beanstalkd 驱动与消费编排池装配：非 beanstalkd 驱动时零定义
        // （TaskDrivers 解析互补，不影响 file/swoole 用例）
        kuiper\task\beanstalk\BeanstalkTaskConfiguration::class,
        kuiper\task\consumer\TaskPoolConfiguration::class,
    ],
];
