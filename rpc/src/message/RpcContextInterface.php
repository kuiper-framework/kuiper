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

namespace kuiper\rpc\message;

/**
 * @deprecated 全仓库零引用零实现（RpcContext 并未实现本接口，withTrace 签名
 *             也不兼容），保留仅为向后兼容，将于下个大版本删除；
 *             链路上下文请使用 RpcContext 或 OTel 的 Context API
 */
interface RpcContextInterface
{
    public function getTraceId(): ?string;

    public function getSpanId(): ?string;

    public function getParentSpanId(): ?string;

    public function withTrace(string $traceId, string $spanId, ?string $parentSpanId = null): static;

    /**
     * @param array<mixed> $attributes
     */
    public static function fromAttributes(array $attributes): static;
}
