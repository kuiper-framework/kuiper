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

namespace kuiper\otel\test;

use kuiper\otel\Telemetry;
use kuiper\otel\TelemetryMetrics;
use kuiper\otel\redis\RedisTracer;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;

class RedisTracerTest extends TestCase
{
    private InMemoryExporter $storage;

    protected function setUp(): void
    {
        $this->storage = new InMemoryExporter();
        $provider = TracerProvider::builder()
            ->addSpanProcessor(new SimpleSpanProcessor($this->storage))
            ->build();
        $telemetry = new Telemetry(true, $provider, null, null, TraceContextPropagator::getInstance());
        Telemetry::setInstance($telemetry);
    }

    protected function tearDown(): void
    {
        Telemetry::setInstance(null);
    }

    private function createTracer(): RedisTracer
    {
        $telemetry = Telemetry::getInstance();
        if (null === $telemetry) {
            self::fail('telemetry is not initialized');
        }

        return new RedisTracer($telemetry, new TelemetryMetrics($telemetry), '127.0.0.1', 6379);
    }

    public function testWrapsCommandWithClientSpan(): void
    {
        $tracer = $this->createTracer();
        $result = $tracer->trace('SETEX', static fn (): bool => true);

        $this->assertTrue($result);
        $spans = $this->storage->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame('SETEX', $spans[0]->getName());

        $attributes = $spans[0]->getAttributes()->toArray();
        $this->assertSame('redis', $attributes['db.system']);
        $this->assertSame('redis', $attributes['db.system.name']);
        $this->assertSame('SETEX', $attributes['db.operation.name']);
        $this->assertSame('127.0.0.1', $attributes['server.address']);
        $this->assertSame(6379, $attributes['server.port']);
    }

    public function testMarksSpanAsErrorOnFailure(): void
    {
        $tracer = $this->createTracer();

        try {
            $tracer->trace('DEL', static function (): bool {
                throw new \RuntimeException('connection refused');
            });
            self::fail('exception should be rethrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('connection refused', $e->getMessage());
        }

        $spans = $this->storage->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
    }

    public function testDisabledTelemetryExecutesDirectly(): void
    {
        Telemetry::setInstance(new Telemetry(false, null, null, null, TraceContextPropagator::getInstance()));
        $telemetry = Telemetry::getInstance();
        if (null === $telemetry) {
            self::fail('telemetry is not initialized');
        }
        $tracer = new RedisTracer($telemetry, new TelemetryMetrics($telemetry), '127.0.0.1', 6379);

        $called = false;
        $result = $tracer->trace('GET', static function () use (&$called): string {
            $called = true;

            return 'value';
        });

        $this->assertTrue($called);
        $this->assertSame('value', $result);
        $this->assertEmpty($this->storage->getSpans());
    }
}
