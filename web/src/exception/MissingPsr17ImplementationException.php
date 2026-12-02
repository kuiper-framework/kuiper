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

namespace kuiper\web\exception;

/**
 * 未检测到任何 PSR-17 实现（psr/http-factory 的工厂接口没有可实例化的实现包）。
 *
 * 容器构建期抛出，消息带安装指引——取代旧的静默跳过行为
 * （三个 #[ConditionalOnClass] 全不命中 → 配置整体跳过 → 用户只看到
 * PHP-DI 的 "not instantiable"，友好报错不可达）。
 */
class MissingPsr17ImplementationException extends \RuntimeException
{
    private const INSTALL_GUIDANCE = 'No PSR-17 implementation detected. Please install one of: '
        .'nyholm/psr7 (default), slim/psr7, or laminas/laminas-diactoros, '
        .'e.g. composer require nyholm/psr7. '
        .'To pick a specific implementation, set WEB_HTTP_FACTORY (or application.web.http_factory).';

    public function __construct(string $message = self::INSTALL_GUIDANCE, int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
