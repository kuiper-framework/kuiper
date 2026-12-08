<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\web\controller;

use kuiper\web\view\ViewAwareInterface;
use kuiper\web\view\ViewAwareTrait;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * 控制器基类.
 *
 * v0.9 起默认实现 {@see ViewAwareInterface}（对齐 v0.8 行为，TODO #56）：
 * `WebConfiguration` 会为所有实现该接口的组件注入 `ViewInterface`，
 * `ControllerTrait::render()` / `$this->view` 因此开箱可用。
 * 自定义控制器基类若不继承本类，必须自行 `implements ViewAwareInterface`
 * （或 use ViewAwareTrait），否则视图不会注入、render() 会抛可读的 ViewException。
 */
abstract class AbstractController implements ControllerInterface, ViewAwareInterface
{
    use ViewAwareTrait;

    protected ?ServerRequestInterface $request = null;

    /**
     * A response object to send to the HTTP client.
     */
    protected ?ResponseInterface $response = null;

    /**
     * {@inheritdoc}
     */
    public function initialize()
    {
    }

    /**
     * {@inheritdoc}
     */
    public function withRequest(ServerRequestInterface $request): static
    {
        $new = clone $this;
        $new->request = $request;

        return $new;
    }

    /**
     * Gets request.
     */
    public function getRequest(): ServerRequestInterface
    {
        if (null === $this->request) {
            throw new \LogicException('request is not set');
        }

        return $this->request;
    }

    /**
     * {@inheritdoc}
     */
    public function withResponse(ResponseInterface $response): static
    {
        $new = clone $this;
        $new->response = $response;

        return $new;
    }

    /**
     * Gets response.
     */
    public function getResponse(): ResponseInterface
    {
        if (null === $this->response) {
            throw new \LogicException('response is not set');
        }

        return $this->response;
    }
}
