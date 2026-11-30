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

namespace kuiper\serializer;

/**
 * 统一序列化器接口.
 *
 * 结合了 JSON 序列化和对象标准化功能
 */
interface SerializerInterface extends JsonSerializerInterface, NormalizerInterface
{
}
