<?php

declare(strict_types=1);

namespace kuiper\rpc\tests\message;

use kuiper\rpc\message\RpcContext;
use PHPUnit\Framework\TestCase;

class RpcContextTest extends TestCase
{
    public function testFromAttributesExtractsTraceInfo(): void
    {
        $attrs = [
            RpcContext::TRACE_ID => 'trace-123',
            RpcContext::SPAN_ID => 'span-456',
            'other' => 'value',
        ];
        $context = RpcContext::fromAttributes($attrs);

        $this->assertEquals('trace-123', $context->getTraceId());
        $this->assertEquals('span-456', $context->getSpanId());
    }

    public function testFromAttributesReturnsNullWhenMissing(): void
    {
        $context = RpcContext::fromAttributes([]);

        $this->assertNull($context->getTraceId());
        $this->assertNull($context->getSpanId());
    }

    public function testWithTraceWritesTraceInfo(): void
    {
        $attrs = ['key' => 'value'];
        $result = RpcContext::withTrace($attrs, 'trace-123', 'span-456');

        $this->assertEquals('value', $result['key']);
        $this->assertEquals('trace-123', $result[RpcContext::TRACE_ID]);
        $this->assertEquals('span-456', $result[RpcContext::SPAN_ID]);
    }

    public function testWithTraceWithNullSpanId(): void
    {
        $attrs = ['key' => 'value'];
        $result = RpcContext::withTrace($attrs, 'trace-123', null);

        $this->assertEquals('trace-123', $result[RpcContext::TRACE_ID]);
        $this->assertArrayNotHasKey(RpcContext::SPAN_ID, $result);
    }
}
