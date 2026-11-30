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

final class RpcContext
{
    public const TRACE_ID = 'rpc.trace_id';
    public const SPAN_ID = 'rpc.span_id';

    /**
     * @param array<mixed> $attributes
     */
    public function __construct(
        private readonly array $attributes,
    ) {
    }

    /**
     * @param array<mixed> $attrs
     */
    public static function fromAttributes(array $attrs): self
    {
        return new self($attrs);
    }

    /**
     * @param array<mixed> $attrs
     *
     * @return array<mixed>
     */
    public static function withTrace(array $attrs, string $traceId, ?string $spanId): array
    {
        $attrs[self::TRACE_ID] = $traceId;
        if (null !== $spanId) {
            $attrs[self::SPAN_ID] = $spanId;
        }

        return $attrs;
    }

    public function getTraceId(): ?string
    {
        $traceId = $this->attributes[self::TRACE_ID] ?? null;

        return is_string($traceId) ? $traceId : null;
    }

    public function getSpanId(): ?string
    {
        $spanId = $this->attributes[self::SPAN_ID] ?? null;

        return is_string($spanId) ? $spanId : null;
    }
}
