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

namespace kuiper\otel;

/**
 * OTel 模块异常.
 *
 * 配置非法或 Provider 构建失败时抛出，错误信息必须可直接定位问题，
 * 不做静默降级（例如 OTLP endpoint 非法、protocol 不支持等）。
 */
class OtelException extends \RuntimeException
{
}
