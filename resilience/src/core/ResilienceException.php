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

namespace kuiper\resilience\core;

/**
 * 弹性组件异常标记接口.
 *
 * 实现该接口的异常会被熔断器 / 重试视为"可识别"的组件异常。
 */
interface ResilienceException
{
}
