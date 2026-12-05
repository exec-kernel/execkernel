<?php

declare(strict_types=1);

use ExecKernel\Observability\OpenTelemetryTraceAdapter;
use ExecKernel\Observability\PrometheusMetricsAdapter;
use ExecKernel\Observability\Psr3LoggerAdapter;
use ExecKernel\Observability\TraceLevel;
use OpenTelemetry\API\Trace\SpanBuilderInterface;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use Prometheus\CollectorRegistry;
use Prometheus\Counter;
use Prometheus\Histogram;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../src/Observability/Psr3LoggerAdapter.php';
require_once __DIR__ . '/../../src/Observability/PrometheusMetricsAdapter.php';
require_once __DIR__ . '/../../src/Observability/OpenTelemetryTraceAdapter.php';

final class ObservabilityAdaptersTest extends TestCase
{
    public function testPsr3AdapterDelegatesToLogger(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('log')
            ->with('info', 'message', ['foo' => 'bar']);

        $adapter = new Psr3LoggerAdapter($logger);
        $adapter->log('info', 'message', ['foo' => 'bar']);
    }

    public function testPrometheusAdapterDelegatesCountersAndHistograms(): void
    {
        $counter = $this->createMock(Counter::class);
        $counter->expects(self::once())
            ->method('incBy')
            ->with(3, [42]);

        $histogram = $this->createMock(Histogram::class);
        $histogram->expects(self::once())
            ->method('observe')
            ->with(1.5, [42]);

        $registry = $this->createMock(CollectorRegistry::class);
        $registry->expects(self::once())
            ->method('getOrRegisterCounter')
            ->with('', 'ek_navigation_total', 'ek_navigation_total', ['flow_id'])
            ->willReturn($counter);

        $registry->expects(self::once())
            ->method('getOrRegisterHistogram')
            ->with('', 'ek_navigation_latency_ms', 'ek_navigation_latency_ms', ['flow_id'])
            ->willReturn($histogram);

        $adapter = new PrometheusMetricsAdapter($registry);
        $adapter->incrementCounter('ek_navigation_total', ['flow_id' => 42], 3);
        $adapter->observeHistogram('ek_navigation_latency_ms', 1.5, ['flow_id' => 42]);
    }

    public function testOpenTelemetryAdapterBuildsSpan(): void
    {
        $scope = Span::wrap(
            SpanContext::create(
                '1234567890abcdef1234567890abcdef',
                '1234567890abcdef',
                TraceFlags::SAMPLED,
            ),
        )->activate();

        $span = $this->createMock(SpanInterface::class);
        $span->expects(self::once())
            ->method('addEvent')
            ->with('EdgeEvaluation', ['flow_id' => 42, 'edge_id' => 10, 'from' => 1, 'to' => 2, 'result' => 'passed', 'latency_ms' => 12.3]);
        $span->expects(self::once())
            ->method('end');

        $builder = $this->createMock(SpanBuilderInterface::class);
        $builder->expects(self::once())
            ->method('setParent')
            ->with(self::isInstanceOf(ContextInterface::class))
            ->willReturnSelf();
        $builder->expects(self::once())
            ->method('setAttributes')
            ->with([
                'ek.graph.id' => 42,
                'ek.session.id' => 'sess-1',
                'ek.trace.id' => '1234567890abcdef1234567890abcdef',
                'ek.span.id' => '1234567890abcdef',
                'ek.edge.id' => 10,
                'ek.node.current' => 1,
                'ek.node.next' => 2,
                'ek.transition.result' => 'passed',
                'ek.transition.latency_ms' => 12.3,
                'ek.payload.flow_id' => 42,
                'ek.payload.edge_id' => 10,
                'ek.payload.from' => 1,
                'ek.payload.to' => 2,
                'ek.payload.result' => 'passed',
                'ek.payload.latency_ms' => 12.3,
            ])
            ->willReturnSelf();
        $builder->expects(self::once())
            ->method('startSpan')
            ->willReturn($span);

        $tracer = $this->createMock(TracerInterface::class);
        $tracer->expects(self::once())
            ->method('spanBuilder')
            ->with('navigator.transition')
            ->willReturn($builder);

        $adapter = new OpenTelemetryTraceAdapter($tracer, TraceLevel::DEBUG);
        self::assertTrue($adapter->shouldEmit('EdgeEvaluation'));
        self::assertTrue($adapter->shouldEmit('ConditionCheck'));
        self::assertTrue($adapter->shouldEmit('engine.start'));
        self::assertTrue($adapter->shouldEmit('engine.choose'));
        self::assertTrue($adapter->shouldEmit('navigator.transition'));
        self::assertTrue($adapter->shouldEmit('condition.evaluate'));
        self::assertTrue($adapter->shouldEmit('payload.build'));
        self::assertTrue($adapter->shouldEmit('engine.error'));
        self::assertSame(TraceLevel::DEBUG, $adapter->level());

        $adapter->emit([
            'session_id' => 'sess-1',
            'trace_id'=>'1234567890abcdef1234567890abcdef','span_id'=>'1234567890abcdef','trace_flags'=>1,
            'event' => 'EdgeEvaluation',
            'payload' => ['flow_id' => 42, 'edge_id' => 10, 'from' => 1, 'to' => 2, 'result' => 'passed', 'latency_ms' => 12.3],
        ]);

        $scope->detach();
    }

    public function testAdapterCreatesRootSpanWhenNoCurrentSpanExists(): void
    {
        $span = $this->createMock(SpanInterface::class);
        $span->expects(self::once())
            ->method('addEvent')
            ->with('NodeEnter', ['flow_id' => 99, 'node_id' => 7]);
        $span->expects(self::once())
            ->method('end');

        $builder = $this->createMock(SpanBuilderInterface::class);
        $builder->expects(self::once())
            ->method('setParent')
            ->with(self::callback(static function (ContextInterface $context): bool {
                return $context === Context::getRoot();
            }))
            ->willReturnSelf();
        $builder->expects(self::once())
            ->method('setAttributes')
            ->with([
                'ek.graph.id' => 99,
                'ek.session.id' => 'sess-2',
                'ek.node.id' => 7,
                'ek.payload.flow_id' => 99,
                'ek.payload.node_id' => 7,
            ])
            ->willReturnSelf();
        $builder->expects(self::once())
            ->method('startSpan')
            ->willReturn($span);

        $tracer = $this->createMock(TracerInterface::class);
        $tracer->expects(self::once())
            ->method('spanBuilder')
            ->with('navigator.transition')
            ->willReturn($builder);

        $adapter = new OpenTelemetryTraceAdapter($tracer, TraceLevel::BASIC);

        self::assertNull($adapter->getCurrentTraceId());

        $adapter->emit([
            'session_id' => 'sess-2',
            'trace_id' => 'trace-2',
            'event' => 'NodeEnter',
            'payload' => ['flow_id' => 99, 'node_id' => 7],
        ]);

        self::assertNull($adapter->getCurrentTraceId());
    }
}
