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

namespace kuiper\db\event;

/**
 * @deprecated 该事件从未被派发（AbstractCrudRepository 没有任何 dispatch 点），
 *             监听器永远不会收到它。将在下个大版本删除；如需持久化前后钩子，
 *             请提 issue 说明使用场景。
 */
class BeforePersistEvent extends AbstractPersistEvent
{
}
