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
 * JSON-RPC 错误响应 `error.data` 成员的编码策略.
 *
 * v0.8 客户端把 `error.data` 按 `base64(php-serialize)` 解码成异常对象后抛出，
 * v0.9 默认用 `base64(json{class,message,code})`。双栈过渡期（v0.8 客户端调用
 * v0.9 服务端）可通过 {@see PhpSerializeErrorDataEncoder} 恢复 v0.8 的编码格式，
 * 让老客户端仍能重建原始异常类型。
 *
 * 实现类经 {@see TarsHttpJsonRpcCodec} 构造函数注入；默认使用
 * {@see JsonErrorDataEncoder}（v0.9 行为，不改变默认输出）。
 */
interface ErrorDataEncoderInterface
{
    /**
     * 把异常编码成 JSON-RPC `error.data` 字段的值.
     */
    public function encode(\Throwable $error): string;
}
