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
use kuiper\web\exception\ViewException;
use kuiper\web\security\SecurityContext;
use kuiper\web\session\FlashInterface;
use kuiper\web\session\SessionInterface;
use kuiper\web\view\ViewAwareInterface;
use kuiper\web\view\ViewAwareTrait;
use kuiper\web\view\ViewInterface;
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
            $this->getView()->render($page, $context + $this->getDefaultContext())
        );

        return $response;
    }

    protected function renderAsString(string $page, array $context = []): string
    {
        return $this->getView()->render($page, $context + $this->getDefaultContext());
    }

    /**
     * 取注入的视图，缺失时给出可读错误而不是运行期 "call on null".
     *
     * 视图只注入给实现了 {@see ViewAwareInterface} 的组件
     * （见 `WebConfiguration::getDefinitions()`）；框架基类
     * {@see AbstractController} 已默认实现该接口，自定义控制器基类需自行
     * `implements ViewAwareInterface`（TODO #56）。
     */
    protected function getView(): ViewInterface
    {
        if (null === $this->view) {
            throw new ViewException(sprintf('视图未注入：控制器 %s 没有可用的 view。v0.9 起框架基类 %s 已实现 %s 并自动注入视图；自定义控制器基类必须 implements %s（或 use ViewAwareTrait）才会注入，同时确认容器装配了 WebConfiguration 与 ViewInterface', static::class, AbstractController::class, ViewAwareInterface::class, ViewAwareInterface::class));
        }

        return $this->view;
    }

    protected function getDefaultContext(): array
    {
        return [];
    }
}
