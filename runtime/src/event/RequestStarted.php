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

namespace kuiper\runtime\event;

use Psr\Http\Message\ServerRequestInterface;

/**
 * 请求开始事件：runtime 收到请求、进入应用之前分发.
 *
 * 三种 runtime（php 内置 web server / Swoole / FrankenPHP）都会分发，
 * 监听器可在这里做请求级的初始化工作。
 */
final class RequestStarted
{
    public function __construct(
        private readonly ServerRequestInterface $request,
        /**
         * 运行模式：php / swoole / frankenphp.
         */
        private readonly string $runtime,
    ) {
    }

    public function getRequest(): ServerRequestInterface
    {
        return $this->request;
    }

    public function getRuntime(): string
    {
        return $this->runtime;
    }
}
