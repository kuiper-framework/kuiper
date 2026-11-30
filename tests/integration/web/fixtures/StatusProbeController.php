<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use Psr\Http\Message\ResponseInterface;

/**
 * 简单健康探针（错误处理与请求响应测试共用）.
 */
#[Controller]
class StatusProbeController extends AbstractController
{
    #[GetMapping('/probe/status')]
    public function status(): ResponseInterface
    {
        $response = $this->getResponse()->withHeader('Content-Type', 'application/json');
        $response->getBody()->write((string) json_encode([
            'ok' => true,
            'query' => $this->getRequest()->getQueryParams(),
            'header' => $this->getRequest()->getHeaderLine('X-Trace-Id'),
        ]));

        return $response;
    }

    #[GetMapping('/probe/echo')]
    public function echo(): ResponseInterface
    {
        $response = $this->getResponse()
            ->withStatus(202)
            ->withHeader('X-Echo', 'yes');
        $response->getBody()->write('echo');

        return $response;
    }
}
