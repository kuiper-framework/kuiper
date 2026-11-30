<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\RequestMapping;
use kuiper\web\controller\AbstractController;
use Psr\Http\Message\ResponseInterface;

/**
 * 命名路由与多路径映射.
 */
#[Controller]
class NamedRouteController extends AbstractController
{
    #[GetMapping('/users', name: 'users.index')]
    public function index(): ResponseInterface
    {
        $this->getResponse()->getBody()->write('users.index');

        return $this->getResponse();
    }

    #[RequestMapping(['/legacy/users', '/v1/users'], method: ['GET'])]
    public function legacy(): ResponseInterface
    {
        $this->getResponse()->getBody()->write('legacy');

        return $this->getResponse();
    }
}
