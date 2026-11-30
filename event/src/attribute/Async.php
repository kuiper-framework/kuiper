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

namespace kuiper\event\attribute;

/**
 * @deprecated v0.9 起异步事件体系已移除，该标记属性不再被任何代码读取，加了也不生效。
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class Async
{
}
