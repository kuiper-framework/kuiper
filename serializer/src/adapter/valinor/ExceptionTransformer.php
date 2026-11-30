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
            $exception = $object;

            // 统一使用 JSON 格式序列化
            if ($exception instanceof \Serializable) {
                $data = [
                    'class' => get_class($exception),
                    'message' => $exception->getMessage(),
                    'code' => $exception->getCode(),
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                ];
            } else {
                $data = [
                    'class' => get_class($exception),
                    'message' => $exception->getMessage(),
                    'code' => $exception->getCode(),
                ];
            }

            $json = json_encode($data);

            return base64_encode(false === $json ? '' : $json);
        }

        return $next();
    }
}
