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
 * @deprecated 已迁移到 kuiper\runtime\event\TelemetryFlushable，
 *             本接口仅为兼容保留（extends 新接口，instanceof 行为不变）
 */
interface TelemetryFlushable extends \kuiper\runtime\event\TelemetryFlushable
{
}
