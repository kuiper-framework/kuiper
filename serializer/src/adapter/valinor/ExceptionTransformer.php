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

namespace kuiper\serializer\adapter\valinor;

use kuiper\serializer\normalizer\ExceptionNormalizer;

/**
 * Exception Transformer for Valinor Normalizer.
 *
 * Transforms Exception objects to base64 encoded JSON strings.
 */
class ExceptionTransformer
{
    public function __invoke(object $object, callable $next): mixed
    {
        if ($object instanceof \Exception) {
            // 与 ExceptionNormalizer 共用 payload（不含 file/line：
            // 异常随 RPC 响应下发，不能泄露服务器绝对路径）。
            // 原实现的 instanceof \Serializable 分支会输出 file/line，
            // 对实现了 \Serializable 的旧式异常构成泄露，且与
            // ExceptionNormalizer 的格式漂移。
            $json = json_encode(ExceptionNormalizer::payload($object));

            return base64_encode(false === $json ? '' : $json);
        }

        return $next();
    }
}
