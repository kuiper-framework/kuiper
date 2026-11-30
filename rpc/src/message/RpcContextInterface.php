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
