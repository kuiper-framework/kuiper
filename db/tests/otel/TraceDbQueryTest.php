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

namespace kuiper\db\otel\test;

use kuiper\db\event\StatementQueriedEvent;
use kuiper\db\otel\TraceDbQuery;
use kuiper\db\Statement;
use kuiper\otel\Telemetry;
use kuiper\otel\TelemetryMetrics;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PDO;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class TraceDbQueryTest extends TestCase
{
    private InMemoryExporter $storage;
    private Telemetry $telemetry;
    private TraceDbQuery $listener;

    protected function setUp(): void
    {
        $this->storage = new InMemoryExporter();
        $provider = TracerProvider::builder()
            ->addSpanProcessor(new SimpleSpanProcessor($this->storage))
            ->build();
        $this->telemetry = new Telemetry(true, $provider, null, null, TraceContextPropagator::getInstance());
        Telemetry::setInstance($this->telemetry);
        $this->listener = new TraceDbQuery($this->telemetry, new TelemetryMetrics($this->telemetry), new NullLogger());
    }

    protected function tearDown(): void
    {
        Telemetry::setInstance(null);
    }

    private function createStatement(): Statement&MockObject
    {
        /** @var Statement&MockObject $statement */
        $statement = $this->createMock(Statement::class);
        $statement->method('getStatement')->willReturn('SELECT * FROM users WHERE id = :id');
        $statement->method('getStartTime')->willReturn(microtime(true) - 0.05);
        $statement->method('getBindValues')->willReturn(['id' => 1]);
        $statement->method('withConnection')->willReturnCallback(static function (callable $call): void {
            // ConnectionInterface 只需要 getAttribute 返回 PDO 驱动名
            $call(new class {
                public function getAttribute(int $attribute): mixed
                {
                    return \PDO::ATTR_DRIVER_NAME === $attribute ? 'mysql' : null;
                }
            });
        });

        return $statement;
    }

    public function testCreatesClientSpanWithDbAttributes(): void
    {
        $this->listener->__invoke(new StatementQueriedEvent($this->createStatement()));

        $spans = $this->storage->getSpans();
        $this->assertCount(1, $spans);
        $span = $spans[0];
        $this->assertSame('SELECT on mysql', $span->getName());

        $attributes = $span->getAttributes()->toArray();
        $this->assertSame('mysql', $attributes['db.system']);
        $this->assertSame('mysql', $attributes['db.system.name']);
        $this->assertSame('SELECT', $attributes['db.operation.name']);
        $this->assertSame('SELECT * FROM users WHERE id = :id', $attributes['db.statement']);
        $this->assertSame('SELECT * FROM users WHERE id = :id', $attributes['db.query.text']);
    }

    public function testMarksSpanAsErrorOnFailure(): void
    {
        $exception = new \PDOException('Table not found');
        $this->listener->__invoke(new StatementQueriedEvent($this->createStatement(), $exception));

        $spans = $this->storage->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
        $attributes = $spans[0]->getAttributes()->toArray();
        $this->assertSame(\PDOException::class, $attributes['error.type']);
    }

    public function testDoesNothingWhenTelemetryDisabled(): void
    {
        Telemetry::setInstance(new Telemetry(false, null, null, null, TraceContextPropagator::getInstance()));
        $this->listener->__invoke(new StatementQueriedEvent($this->createStatement()));

        $this->assertEmpty($this->storage->getSpans());
    }

    public function testSwallowsForeignEventsWithoutThrowing(): void
    {
        // 埋点失败不能影响业务查询：外来事件只记录日志
        $this->listener->__invoke(new class {
        });

        $this->assertEmpty($this->storage->getSpans());
    }

    public function testSubscribedEvent(): void
    {
        $this->assertSame(StatementQueriedEvent::class, $this->listener->getSubscribedEvent());
    }
}
