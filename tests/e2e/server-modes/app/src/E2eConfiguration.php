<?php

declare(strict_types=1);

namespace KuiperE2e;

use kuiper\di\attribute\Bean;
use kuiper\web\middleware\HealthyStatus;
use KuiperE2e\Middleware\TagMiddleware;
use Psr\Http\Message\ResponseFactoryInterface;

/**
 * 端到端 fixture 应用自有的 bean 定义.
 */
class E2eConfiguration
{
    /**
     * 健康检查中间件：/healthz 返回 200 ok.
     */
    #[Bean]
    public function healthyStatus(ResponseFactoryInterface $responseFactory): HealthyStatus
    {
        return new HealthyStatus($responseFactory, '/healthz');
    }

    /**
     * /api/admin 的标记中间件（见 TagMiddleware）.
     */
    #[Bean]
    public function tagMiddleware(): TagMiddleware
    {
        return new TagMiddleware();
    }
}
