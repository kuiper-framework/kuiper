<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures;

use kuiper\web\attribute\Controller;
use kuiper\web\attribute\DeleteMapping;
use kuiper\web\attribute\GetMapping;
use kuiper\web\attribute\PatchMapping;
use kuiper\web\attribute\PostMapping;
use kuiper\web\attribute\PutMapping;
use kuiper\web\attribute\RequestMapping;
use kuiper\web\controller\AbstractController;
use Psr\Http\Message\ResponseInterface;

/**
 * 覆盖各 HTTP 动词与路径/查询参数的控制器.
 */
#[Controller]
#[RequestMapping('/api')]
class HttpVerbsController extends AbstractController
{
    #[GetMapping('/items/{id}')]
    public function show(string $id): ResponseInterface
    {
        return $this->json(['id' => $id]);
    }

    #[GetMapping('/items')]
    public function list(): ResponseInterface
    {
        $query = $this->getRequest()->getQueryParams();

        return $this->json(['query' => $query]);
    }

    #[PostMapping('/items')]
    public function create(): ResponseInterface
    {
        $body = (string) $this->getRequest()->getBody();

        return $this->json(['created' => $body], 201);
    }

    #[PutMapping('/items/{id}')]
    public function update(string $id): ResponseInterface
    {
        return $this->json(['updated' => $id]);
    }

    #[PatchMapping('/items/{id}')]
    public function patch(string $id): ResponseInterface
    {
        return $this->json(['patched' => $id]);
    }

    #[DeleteMapping('/items/{id}')]
    public function delete(string $id): ResponseInterface
    {
        return $this->json(['deleted' => $id]);
    }

    private function json(array $data, int $status = 200): ResponseInterface
    {
        $response = $this->getResponse()->withStatus($status)->withHeader('Content-Type', 'application/json');
        $response->getBody()->write((string) json_encode($data));

        return $response;
    }
}
