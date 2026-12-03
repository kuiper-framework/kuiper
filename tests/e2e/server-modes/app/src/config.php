<?php

declare(strict_types=1);

use function kuiper\helper\env;

return [
    'application' => [
        'env' => env('APP_ENV', 'dev'),
        'logging' => [
            'path' => env('LOGGING_PATH', __DIR__.'/../logs'),
            'loggers' => [
                'root' => [
                    'level' => env('LOGGING_LEVEL', 'info'),
                ],
            ],
        ],
        'web' => [
            // 全局中间件（按数字键排序，前面的先运行）：
            // - TagMiddleware 验证中间件链（/api/admin 打 X-E2E-Tag 标）
            // - HealthyStatus 提供框架健康检查路径 /healthz
            // AccessLog / ErrorMiddleware 由 WebConfiguration 自动追加
            'middleware' => [
                KuiperE2e\Middleware\TagMiddleware::class,
                kuiper\web\middleware\HealthyStatus::class,
            ],
        ],
    ],
];
