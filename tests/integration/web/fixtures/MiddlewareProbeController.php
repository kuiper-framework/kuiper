<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use Psr\Http\Message\ResponseInterface;

/**
 * 中间件测试用控制器（返回真实响应）.
 */
#[Controller]
class MiddlewareProbeController extends AbstractController
{
    #[GetMapping('/probe')]
    public function probe(): ResponseInterface
    {
        $response = $this->getResponse()->withHeader('Content-Type', 'application/json');
        $response->getBody()->write((string) json_encode([
            'user' => $this->getRequest()->getAttribute('user'),
        ]));

        return $response;
    }
}
