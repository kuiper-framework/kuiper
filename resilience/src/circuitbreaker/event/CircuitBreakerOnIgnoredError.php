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

namespace kuiper\resilience\circuitbreaker\event;

/**
 * 熔断器记录一次被忽略的异常，该异常不计入成功也不计入失败.
 */
class CircuitBreakerOnIgnoredError extends CircuitBreakerOnError
{
}
