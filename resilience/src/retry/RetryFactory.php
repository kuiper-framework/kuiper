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

namespace kuiper\resilience\retry;

/**
 * 重试器工厂.
 */
interface RetryFactory
{
    /**
     * 根据名称创建（或者复用）一个重试器.
     *
     * @param string $name 重试器名称，同时作为配置的分段名
     */
    public function create(string $name): Retry;
}
