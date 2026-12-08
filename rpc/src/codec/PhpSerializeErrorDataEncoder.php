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

namespace kuiper\rpc\codec;

/**
 * v0.8 兼容的错误数据编码：`base64(php-serialize{class,message,code})`.
 *
 * 与 v0.8 的 `serializer\normalizer\ExceptionNormalizer::normalize()` 输出一致：
 * v0.8 客户端先 `unserialize`，再按 `class` / `message` / `code` 用反射重建
 * 原始异常类型后抛出。PHP 8.1 起 `Exception` 不再实现 `Serializable`，
 * 因此 v0.8 只可能产出数组形态，这里也固定用数组形态。
 *
 * 仅当对端仍是 v0.8 客户端（或明确依赖 `error.data` 重建异常）时启用；
 * v0.9 客户端不解析该字段，两种编码对它等价。
 */
final class PhpSerializeErrorDataEncoder implements ErrorDataEncoderInterface
{
    public function encode(\Throwable $error): string
    {
        return base64_encode(serialize([
            'class' => get_class($error),
            'message' => $error->getMessage(),
            'code' => $error->getCode(),
        ]));
    }
}
