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

namespace kuiper\cache\stash;

/**
 * 缓存键非法的异常.
 *
 * 同时实现 PSR-6 与 PSR-16 的标记接口：同一个异常既能由池层（PSR-6）
 * 抛出，也能由 SimpleCache 适配层（PSR-16）抛出，
 * 调用方按各自规范捕获即可，不需要区分来源.
 */
class InvalidArgumentException extends \InvalidArgumentException implements \Psr\Cache\InvalidArgumentException, \Psr\SimpleCache\InvalidArgumentException
{
}
