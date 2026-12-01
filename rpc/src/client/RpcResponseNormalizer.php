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

namespace kuiper\rpc\client;

/**
 * @deprecated 全仓库无调用方，保留仅为向后兼容；响应结果的规整由
 *             RpcExecutor::denormalizeResult 负责，将于下个大版本删除
 */
class RpcResponseNormalizer
{
    /**
     * Normalize data for response.
     *
     * @param mixed $data
     *
     * @return array<mixed>
     */
    public function normalize(mixed $data): array
    {
        if (null === $data) {
            return [];
        }

        if (is_array($data)) {
            return $data;
        }

        return [$data];
    }
}
