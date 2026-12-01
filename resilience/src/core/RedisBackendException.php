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
 * Redis 后端异常.
 *
 * 替代此前散落在 {@see RedisCounter}、{@see \kuiper\resilience\circuitbreaker\RedisStateStore}
 * 中的裸 \RuntimeException：继承 \RuntimeException 保持既有 catch 兼容，
 * 同时实现 {@see ResilienceException}，使重试器的默认规则不再把 Redis 后端
 * 故障当作普通业务异常反复重试（可通过 retry_exceptions 显式放行）。
 */
class RedisBackendException extends \RuntimeException implements ResilienceException
{
}
