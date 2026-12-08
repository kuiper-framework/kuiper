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

namespace kuiper\web\test\handler;

use kuiper\web\exception\UnauthorizedException;
use kuiper\web\handler\DefaultLoginUrlBuilder;
use kuiper\web\handler\ErrorHandler;
use kuiper\web\handler\UnauthorizedErrorHandler;
use kuiper\web\http\MediaType;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Error\Renderers\HtmlErrorRenderer;
use Slim\Error\Renderers\JsonErrorRenderer;
use Slim\Error\Renderers\PlainTextErrorRenderer;
use Slim\Error\Renderers\XmlErrorRenderer;
use Slim\Exception\HttpUnauthorizedException;
use Slim\Interfaces\ErrorHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * 未认证请求的回归测试（TODO #51）.
 *
 * v0.9 早期版本对 HTML 形态请求无条件 302 跳 /login，而 API 形态服务通常
 * 没有 /login 路由，跳转即死链。修复后默认返回 401，显式配置
 * application.web.login.redirect=true 才恢复 302 跳转（浏览器表单场景）。
 */
class UnauthorizedErrorHandlerTest extends TestCase
{
    private function createHandler(bool $redirectToLogin): ErrorHandlerInterface
    {
        $errorRenderers = [
            MediaType::APPLICATION_JSON => new JsonErrorRenderer(),
            MediaType::APPLICATION_XML => new XmlErrorRenderer(),
            MediaType::TEXT_XML => new XmlErrorRenderer(),
            MediaType::TEXT_HTML => new HtmlErrorRenderer(),
            MediaType::TEXT_PLAIN => new PlainTextErrorRenderer(),
        ];
        $defaultErrorHandler = new ErrorHandler(new ResponseFactory(), $errorRenderers, null, null);

        return new UnauthorizedErrorHandler(
            $defaultErrorHandler,
            new ResponseFactory(),
            new DefaultLoginUrlBuilder('/login'),
            $redirectToLogin
        );
    }

    private function createRequest(string $accept = ''): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/orders');
        if ('' !== $accept) {
            $request = $request->withHeader('Accept', $accept);
        }

        return $request;
    }

    /**
     * API 客户端通常不带 Accept 头：按 AbstractErrorHandler 约定落到 HTML 分支，
     * 该分支过去无条件 302 跳 /login（死链），现在默认返回 401.
     */
    public function testUnauthenticatedRequestDefaultsTo401(): void
    {
        $request = $this->createRequest();
        $handler = $this->createHandler(false);

        $response = $handler($request, new HttpUnauthorizedException($request), false, true, true);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertFalse($response->hasHeader('Location'), '默认不应跳转登录页');
    }

    /**
     * Auth::getIdentity() 抛的是 kuiper\web\exception\UnauthorizedException
     * （非 Slim HttpException），默认处理器的状态码推导会落到 500；
     * 未认证语义应统一为 401.
     */
    public function testBusinessUnauthorizedExceptionMapsTo401InsteadOf500(): void
    {
        $request = $this->createRequest();
        $handler = $this->createHandler(false);

        $response = $handler($request, new UnauthorizedException('Current user was not authorized'), false, true, true);

        $this->assertSame(401, $response->getStatusCode());
    }

    public function testAcceptJsonRequestReturns401JsonError(): void
    {
        $request = $this->createRequest(MediaType::APPLICATION_JSON);
        $handler = $this->createHandler(false);

        $response = $handler($request, new HttpUnauthorizedException($request), false, true, true);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(MediaType::APPLICATION_JSON, $response->getHeaderLine('Content-type'));
    }

    /**
     * 显式配置跳转后恢复旧行为：302 到登录页，附 redirect 参数记录来源页面.
     */
    public function testRedirectToLoginWhenExplicitlyEnabled(): void
    {
        $request = $this->createRequest();
        $handler = $this->createHandler(true);

        $response = $handler($request, new HttpUnauthorizedException($request), false, true, true);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringStartsWith('/login?redirect=', $response->getHeaderLine('Location'));
        $this->assertStringContainsString(urlencode('/api/orders'), $response->getHeaderLine('Location'));
    }

    public function testRedirectModeDoesNotAffectJsonErrorResponses(): void
    {
        $request = $this->createRequest(MediaType::APPLICATION_JSON);
        $handler = $this->createHandler(true);

        $response = $handler($request, new HttpUnauthorizedException($request), false, true, true);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(MediaType::APPLICATION_JSON, $response->getHeaderLine('Content-type'));
    }
}
