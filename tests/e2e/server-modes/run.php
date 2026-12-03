<?php

/*
 * 服务器形态端到端矩阵 runner（kuiper #24）.
 *
 * 同一份 fixture 应用（web + rpc 共存）分别以三种真实服务器形态启动：
 *
 *   php        php -S（SwooleHttpServer 的 php 模式，PSR-15 runner）
 *   swoole     SERVER_MODE=swoole（SwooleHttpRunner，真实 swoole 服务器）
 *   frankenphp FrankenPHP worker 模式（FrankenPhpWorkerRunner）
 *
 * 对每个形态执行同一组断言并要求结果一致：
 *   - 状态码 / 响应体 / Content-Type（普通 JSON、404、异常、健康检查）
 *   - 中间件生效（/api/admin 的 X-E2E-Tag 头，且非中间件路由不带）
 *   - access log 记录（WebConfiguration 默认挂载的 AccessLog）
 *   - POST /rpc JSON-RPC 可用（回归核心：swoole worker 重建绕过
 *     MappedRequestHandler 时曾全 404，见 runtime/src/Runtime.php 注释）
 *
 * 用法：
 *   php tests/e2e/server-modes/run.php [--modes=php,swoole,frankenphp]
 *       [--base-port=18091] [--keep] [--verbose]
 *
 * 前提：仓库 vendor 已 composer install；swoole 形态需 ext-swoole；
 * frankenphp 形态需 PATH 中有 frankenphp（缺失时该形态标记 SKIP）。
 * 临时项目生成到 sys_get_temp_dir()，结束后自动清理（--keep 保留排障）。
 */

declare(strict_types=1);

use KuiperE2e\Runner\MatrixRunner;

require __DIR__.'/src-runner/HttpProbe.php';
require __DIR__.'/src-runner/MatrixRunner.php';

exit(MatrixRunner::main($argv));
