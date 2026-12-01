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

use DI\Attribute\Inject;
use kuiper\web\exception\RedirectException;
use kuiper\web\security\SecurityContext;
use kuiper\web\session\FlashInterface;
use kuiper\web\session\SessionInterface;
use kuiper\web\view\ViewAwareTrait;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;

/**
 * @method ResponseInterface      getResponse()
 * @method ServerRequestInterface getRequest()
 */
// @phpstan-ignore trait.unused
trait ControllerTrait
{
    use ViewAwareTrait;

    #[Inject]
    protected ?App $app = null;

    public function setApp(App $app): void
    {
        $this->app = $app;
    }

    protected function getSession(): SessionInterface
    {
        return SecurityContext::fromRequest($this->getRequest())->getSession();
    }

    protected function getFlash(): FlashInterface
    {
        return SecurityContext::fromRequest($this->getRequest())->getFlash();
    }

    protected function json(mixed $data): ResponseInterface
    {
        $response = $this->getResponse();
        // JSON_THROW_ON_ERROR：编码失败时抛异常（由错误处理器转 500），
        // 而不是静默返回 200 + 空 body
        $response->getBody()->write(
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
        );

        return $response->withHeader('content-type', 'application/json');
    }

    protected function redirect(string $url, int $code = 302): void
    {
        throw new RedirectException($url, $code);
    }

    protected function urlFor(string $routeName, array $data = [], array $queryParams = []): string
    {
        return $this->app->getRouteCollector()->getRouteParser()->urlFor($routeName, $data, $queryParams);
    }

    protected function fullUrlFor(string $routeName, array $data = [], array $queryParams = []): string
    {
        return $this->app->getRouteCollector()->getRouteParser()->fullUrlFor(
            $this->getRequest()->getUri(),
            $routeName,
            $data,
            $queryParams
        );
    }

    protected function render(string $page, array $context = []): ResponseInterface
    {
        $response = $this->getResponse();
        $response->getBody()->write(
            $this->view->render($page, $context + $this->getDefaultContext())
        );

        return $response;
    }

    protected function renderAsString(string $page, array $context = []): string
    {
        return $this->view->render($page, $context + $this->getDefaultContext());
    }

    protected function getDefaultContext(): array
    {
        return [];
    }
}
