<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\controller\AbstractController;
use Psr\Http\Message\ResponseInterface;

/**
 * 覆盖 AbstractController 生命周期语义的控制器.
 */
#[Controller]
class ControllerBehaviorController extends AbstractController
{
    /**
     * 请求带 X-Blocked 头时，initialize() 提前返回响应，动作方法不会执行.
     */
    public function initialize(): ?ResponseInterface
    {
        if ('1' === $this->getRequest()->getHeaderLine('X-Blocked')) {
            $response = $this->getResponse()->withStatus(403);
            $response->getBody()->write('blocked');

            return $response;
        }

        return null;
    }

    #[GetMapping('/behavior/short-circuit')]
    public function shortCircuit(): ResponseInterface
    {
        $this->getResponse()->getBody()->write('should-not-run');

        return $this->getResponse();
    }

    /**
     * 返回 null 时使用控制器持有的响应对象.
     */
    #[GetMapping('/behavior/null-return')]
    public function nullReturn(): ?ResponseInterface
    {
        $this->getResponse()->getBody()->write('from-response');

        return null;
    }

    #[GetMapping('/behavior/request-visible')]
    public function requestVisible(): ResponseInterface
    {
        $this->getResponse()->getBody()->write('uri:'.$this->getRequest()->getUri()->getPath());

        return $this->getResponse();
    }
}
