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

interface JsonSerializerInterface
{
    /**
     * Serializes data into json.
     *
     * @param mixed $data    the data to serialize
     * @param int   $options option for json_encode
     *
     * @throws exception\SerializeException
     */
    public function toJson(mixed $data, int $options = 0): string;

    /**
     * Converts json to object.
     *
     * @param string        $jsonString
     * @param string|object $type
     *
     * @return mixed
     *
     * @throws exception\MalformedJsonException 格式非法/输入超限
     * @throws exception\SerializeException
     */
    public function fromJson(string $jsonString, string|object $type): mixed;
}
