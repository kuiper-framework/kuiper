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

namespace kuiper\reflection;

/**
 * 标记接口：类型过滤器不持有实例状态.
 *
 * 实现该接口的过滤器只需构造时传入的类型实例做无状态判断，
 * DefaultTypeFilterRegistry 可以按过滤器类缓存单例。新增无状态过滤器
 * 只需实现本接口，无需再同步注册表内的硬编码列表。
 */
interface StatelessTypeFilterInterface extends TypeFilterInterface
{
}
