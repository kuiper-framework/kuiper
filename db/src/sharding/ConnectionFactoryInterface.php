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

namespace kuiper\db\sharding;

use kuiper\db\ConnectionInterface;

/**
 * @deprecated 全仓库没有任何实现与消费点，也不在 DbConfiguration 装配链路
 *             上，是暴露给使用者却无契约无接线点的公共 API。将在下个
 *             大版本删除；若需要连接工厂扩展点，请提 issue 说明场景。
 */
interface ConnectionFactoryInterface
{
    /**
     * Creates the connection.
     */
    public function create(int $connectionId): ConnectionInterface;
}
