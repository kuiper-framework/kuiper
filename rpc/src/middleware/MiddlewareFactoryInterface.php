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

namespace kuiper\rpc\middleware;

/**
 * @deprecated rpc 包内无实现无调用方（web 包有独立的一套中间件工厂），
 *             保留仅为向后兼容，将于下个大版本删除
 */
interface MiddlewareFactoryInterface
{
    public function getPriority(): int;
}
