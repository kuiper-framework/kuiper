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
 * 标记 resilience 自身抛出的组件异常（{@see \kuiper\resilience\circuitbreaker\exception\CallNotPermittedException}、
 * {@see \kuiper\resilience\retry\exception\MaxRetriesExceededException} 等）。
 *
 * 消费方：重试器的默认规则不重试实现该接口的异常——内层熔断器已拒绝
 * 或重试已耗尽时，再次重试只会立刻失败。显式加入 retry_exceptions
 * 白名单或设置 retry_on_exception 回调可覆盖默认行为。
 * 熔断器侧不读取该接口。
 */
interface ResilienceException
{
}
