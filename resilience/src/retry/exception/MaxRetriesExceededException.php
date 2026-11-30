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

namespace kuiper\resilience\retry\exception;

use kuiper\resilience\core\ResilienceException;

/**
 * 重试次数达到上限仍未成功时抛出.
 */
class MaxRetriesExceededException extends \Exception implements ResilienceException
{
}
