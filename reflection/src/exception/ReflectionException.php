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

namespace kuiper\reflection\exception;

/**
 * 反射相关异常的基类.
 *
 * 继承 \RuntimeException：解析类型抛出的 SyntaxErrorException 等是「调用方
 * 可恢复的输入错误」（如 docblock 交集类型不被支持），rpc/db 等调用方按
 * \RuntimeException 或全局 \ReflectionException 捕获的位置都能接住，
 * 不会从参数解析路径逃逸成 5xx 内部错误。
 */
class ReflectionException extends \RuntimeException
{
}
