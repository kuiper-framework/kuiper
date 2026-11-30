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

namespace kuiper\resilience\circuitbreaker\exception;

use kuiper\resilience\core\ResilienceException;

/**
 * 熔断器状态非法转换时抛出的异常.
 */
class IllegalStateTransitionException extends \Exception implements ResilienceException
{
}
