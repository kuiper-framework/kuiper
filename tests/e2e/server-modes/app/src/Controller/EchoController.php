<?php

declare(strict_types=1);

namespace KuiperE2e\Controller;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\PostMapping;
use kuiper\web\controller\AbstractController;
use Psr\Http\Message\ResponseInterface;

/**
 * 端到端矩阵的 web 路由 fixture.
 *
 * 五类路径覆盖矩阵断言维度：
 *  - GET /api/echo        普通 JSON 路由（成功路径）
 *  - GET /api/missing     未注册路径（404，无需显式路由）
 *  - GET /api/boom        抛异常的路由（500，验证错误处理）
 *  - GET /health          显式健康检查路由
 *  - GET/POST /api/admin  全局中间件生效的路由（X-E2E-Tag 响应头）
 *
 * ControllerInvocationStrategy 只接受 null / ResponseInterface，
 * 动作显式写 JSON 响应（与框架 fixture 一致的写法）.
 */
#[Controller]
class EchoController extends AbstractController
{
    #[GetMapping('/api/echo')]
    public function echo(): ResponseInterface
    {
        $name = (string) ($this->getRequest()->getQueryParams()['name'] ?? 'world');

        return $this->jsonResponse(['echo' => $name]);
    }

    #[GetMapping('/api/boom')]
    public function boom(): ResponseInterface
    {
        throw new \RuntimeException('boom: e2e fixture exception');
    }

    #[GetMapping('/health')]
    public function health(): ResponseInterface
    {
        return $this->jsonResponse(['status' => 'up']);
    }

    #[GetMapping('/api/admin')]
    public function adminInfo(): ResponseInterface
    {
        return $this->jsonResponse(['admin' => true]);
    }

    #[PostMapping('/api/admin')]
    public function adminSubmit(): ResponseInterface
    {
        return $this->jsonResponse(['submitted' => true]);
    }

    private function jsonResponse(array $data): ResponseInterface
    {
        $response = $this->getResponse()->withHeader('Content-Type', 'application/json');
        $response->getBody()->write((string) json_encode($data, JSON_UNESCAPED_UNICODE));

        return $response;
    }
}
