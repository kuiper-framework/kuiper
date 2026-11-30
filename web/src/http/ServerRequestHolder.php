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

namespace kuiper\web\http;

use kuiper\swoole\coroutine\Coroutine;
use Psr\Http\Message\ServerRequestInterface;

class ServerRequestHolder
{
    private const REQUEST_CONTEXT_KEY = '__HttpServerRequest';

    /**
     * 设置当前请求到上下文.
     *
     * 此方法将当前 HTTP 请求存储在协程上下文中,使得在应用的其他部分
     * 可以方便地访问当前请求,而无需显式传递请求对象。
     *
     * @param ServerRequestInterface $request 当前请求实例
     */
    public static function setRequest(ServerRequestInterface $request): void
    {
        Coroutine::getContext()[self::REQUEST_CONTEXT_KEY] = $request;
    }

    /**
     * 获取当前请求.
     *
     * @return ServerRequestInterface|null 当前请求实例,如果未设置则返回 null
     */
    public static function getRequest(): ?ServerRequestInterface
    {
        $request = Coroutine::getContext()[self::REQUEST_CONTEXT_KEY] ?? null;

        return $request instanceof ServerRequestInterface ? $request : null;
    }

    /**
     * 清除当前请求.
     *
     * 此方法主要用于测试场景,确保每个测试用例之间不会有状态污染。
     * 在生产环境中通常不需要调用此方法。
     *
     * 使用示例:
     * ```php
     * protected function tearDown(): void
     * {
     *     ServerRequestHolder::clearRequest();
     *     parent::tearDown();
     * }
     * ```
     */
    public static function clearRequest(): void
    {
        unset(Coroutine::getContext()[self::REQUEST_CONTEXT_KEY]);
    }
}
