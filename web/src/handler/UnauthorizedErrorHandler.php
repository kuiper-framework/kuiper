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

namespace kuiper\web\handler;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpException;
use Slim\Exception\HttpUnauthorizedException;
use Slim\Interfaces\ErrorHandlerInterface;

/**
 * 未认证请求的处理器.
 *
 * 默认（API 形态）返回 401；显式配置 `application.web.login.redirect = true`
 * （env `WEB_LOGIN_REDIRECT`）后，浏览器表单场景才 302 跳转登录页。
 * v0.9 早期版本无条件 302 跳到通常不存在的 /login，与 v0.8 的 401 行为不一致（TODO #51）。
 */
class UnauthorizedErrorHandler extends AbstractErrorHandler
{
    public function __construct(
        ErrorHandlerInterface $defaultErrorHandler,
        ResponseFactoryInterface $responseFactory,
        private readonly LoginUrlBuilderInterface $loginUriBuilder,
        private readonly bool $redirectToLogin = false,
    ) {
        parent::__construct($defaultErrorHandler, $responseFactory);
    }

    protected function respondHtml(ServerRequestInterface $request, \Throwable $exception, bool $displayErrorDetails): ResponseInterface
    {
        if ($this->redirectToLogin) {
            return $this->getResponseFactory()->createResponse(302)
                ->withHeader('Location', $this->loginUriBuilder->build($request));
        }

        // 默认返回 401。kuiper\web\exception\UnauthorizedException 不是 Slim
        // HttpException，默认处理器的状态码推导会落到 500，这里统一包装成
        // HttpUnauthorizedException，保证「未认证」语义在 HTML/JSON 下都是 401。
        if (!$exception instanceof HttpException) {
            $exception = new HttpUnauthorizedException($request, $exception->getMessage(), previous: $exception);
        }

        return $this->getDefaultErrorHandler()->__invoke($request, $exception, $displayErrorDetails, true, true);
    }
}
