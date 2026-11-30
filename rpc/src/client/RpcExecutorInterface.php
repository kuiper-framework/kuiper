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

interface RpcExecutorInterface
{
    /**
     * 返回方法调用的结果（即方法的返回值，不含 out 参数）.
     *
     * 需要回填 TARS 多输出参数（PHP 引用参数）时使用 {@see executeAll()}。
     */
    public function execute(): mixed;

    /**
     * 协议无关地返回全部结果.
     *
     * 返回数组的第一个元素是方法返回值（位置 0），随后按位置/名称给出 out 参数。
     * 客户端代理用它回填 PHP 引用参数。
     *
     * @return array<int|string, mixed>
     */
    public function executeAll(): array;
}
