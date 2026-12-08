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

namespace kuiper\rpc\exception;

/**
 * kuiper\rpc 包所有异常的公共标记接口.
 *
 * 业务代码用它把 RPC 框架异常（传输层连接失败、超时、服务端返回的错误响应等）
 * 与业务自己抛的异常区分开，避免 `catch (\RuntimeException)` 把传输失败一并吞掉：
 *
 * ```php
 * try {
 *     $result = $this->orderClient->query($id);
 * } catch (RpcExceptionInterface $e) {
 *     // RPC 层失败：重抛或按基础设施故障处理，不能当业务错误
 *     throw $e;
 * } catch (\RuntimeException $e) {
 *     // 业务异常
 * }
 * ```
 *
 * 只做标记，不改动既有异常的继承链：各异常仍直接继承 \RuntimeException
 * （TimedOutException 仍继承 ConnectionException），已有的 `catch` 行为不变。
 */
interface RpcExceptionInterface extends \Throwable
{
}
