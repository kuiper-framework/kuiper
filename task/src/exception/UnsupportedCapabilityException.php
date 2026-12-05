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

namespace kuiper\task\exception;

/**
 * 能力错配异常：投递选项与驱动能力声明不符.
 *
 * put() 期 fail-fast（显式失败优于静默忽略）：驱动不支持的选项取
 * 默认值时静默通过，非默认值时抛出本异常——避免应用隐式依赖某个
 * 驱动的能力，部署换端后在运行期才发现（与文件驱动 onFinish
 * 传入即抛的既有语义同风格）.
 */
class UnsupportedCapabilityException extends \InvalidArgumentException
{
    /**
     * @param string $capability 能力名（delay / priority / tube / ttr / onFinish）
     * @param string $driver     驱动名（file / beanstalkd / swoole）
     */
    public function __construct(string $capability, string $driver)
    {
        parent::__construct(sprintf('Task queue driver "%s" does not support "%s": check capabilities() or switch driver', $driver, $capability));
    }
}
