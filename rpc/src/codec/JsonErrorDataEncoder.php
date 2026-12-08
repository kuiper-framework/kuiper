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
 * v0.9 默认的错误数据编码：`base64(json{class,message,code})`.
 *
 * v0.9 客户端不依赖 `error.data` 重建异常（错误码与消息在 `error.code` /
 * `error.message`），该字段主要保留给需要原始异常类型的调用方。
 */
final class JsonErrorDataEncoder implements ErrorDataEncoderInterface
{
    public function encode(\Throwable $error): string
    {
        return base64_encode(json_encode([
            'class' => get_class($error),
            'message' => $error->getMessage(),
            'code' => $error->getCode(),
        ], JSON_THROW_ON_ERROR));
    }
}
