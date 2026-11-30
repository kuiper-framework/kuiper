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

namespace kuiper\rpc\message;

interface ServiceLocatorInterface
{
    public function getName(): string;

    public function getNamespace(): string;

    public function getVersion(): string;

    public function equals(ServiceLocatorInterface $other): bool;

    /**
     * 返回可用于注册表精确匹配的稳定字符串 key.
     */
    public function __toString(): string;
}
