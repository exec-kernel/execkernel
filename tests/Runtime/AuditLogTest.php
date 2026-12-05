<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\EdgeNotFoundException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Observability\ArrayAuditLogger;
use ExecKernel\Observability\AuditEvent;
use ExecKernel\Observability\AuditLoggerInterface;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class AuditLogTest extends TestCase
{
    public function testStartEmitsSessionAndNodeAuditEvents(): void
    {
        $auditLogger = new ArrayAuditLogger();
        $engine = $this->buildEngine($auditLogger);
        $graph = $this->buildGraph();

        $engine->start($graph, 'es', new Context(), false, 'sess-audit-1', 1700000000);

        self::assertTrue($this->hasAuditEventWithCode($auditLogger, 'SESSION_STARTED', 'EK-AUD-100'));
        self::assertTrue($this->hasAuditEventWithCode($auditLogger, 'NODE_VISITED', 'EK-AUD-200'));
    }

    public function testResumeEmitsSessionRestoredAuditEvent(): void
    {
        $auditLogger = new ArrayAuditLogger();
        $engine = $this->buildEngine($auditLogger);
        $graph = $this->buildGraph();

        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $engine->resume($graph, $state, 'es', false, 'sess-audit-2', $timestamp);

        self::assertTrue($this->hasAuditEventWithCode($auditLogger, 'SESSION_RESTORED', 'EK-AUD-101'));
        self::assertFalse($this->hasAuditEventWithCode($auditLogger, 'NODE_VISITED', 'EK-AUD-200'));
    }

    public function testChooseEmitsEdgeAndTerminalAuditEvents(): void
    {
        $auditLogger = new ArrayAuditLogger();
        $engine = $this->buildEngine($auditLogger);
        $graph = $this->buildGraph();

        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $engine->choose($graph, $state, 10, 'es', null, false, 'sess-audit-3', $timestamp);

        self::assertTrue($this->hasAuditEventWithCode($auditLogger, 'EDGE_TAKEN', 'EK-AUD-201'));
        self::assertTrue($this->hasAuditEventWithCode($auditLogger, 'TERMINAL_REACHED', 'EK-AUD-202'));
    }

    public function testErrorResponseEmitsUncaughtExceptionAuditEvent(): void
    {
        $auditLogger = new ArrayAuditLogger();
        $engine = $this->buildEngine($auditLogger);

        $engine->toErrorResponse(new EdgeNotFoundException(999), 1, 'sess-audit-4', 1700000000);

        self::assertTrue($this->hasAuditEventWithCode($auditLogger, 'UNCAUGHT_EXCEPTION', 'EK-AUD-900'));
    }

    public function testAuditLogFailuresEmitFailureEventWithoutBlocking(): void
    {
        $auditLogger = new FlakyAuditLogger();
        $engine = $this->buildEngine($auditLogger);
        $graph = $this->buildGraph();

        $result = $engine->start($graph, 'es', new Context(), false, 'sess-audit-5', 1700000000);

        self::assertSame(1, $result->state->currentNodeId);
        self::assertTrue($this->hasAuditEventWithCode($auditLogger, 'AUDIT_LOG_FAILURE', 'EK-AUD-901'));
    }

    private function buildEngine(AuditLoggerInterface $auditLogger): ExecKernel
    {
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $evaluator = new ConditionEvaluator([], $dispatcher, $timeProvider);
        $navigator = new Navigator(
            $evaluator,
            new CycleBreaker($dispatcher),
            $dispatcher,
            auditLogger: $auditLogger,
        );

        return new ExecKernel(
            $navigator,
            new PayloadBuilder(),
            $dispatcher,
            auditLogger: $auditLogger,
        );
    }

    private function buildGraph(): Graph
    {
        $payload = [
            'graph_id' => 1,
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            'labels' => [
                ['edge_id' => 10, 'lang' => 'es', 'text' => 'Continuar'],
            ],
            'metadata' => [
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            'outputs' => [
                ['node_id' => 2, 'type' => 'redirect', 'url' => 'https://example.com', 'label' => 'Continuar'],
            ],
            'default_lang' => 'es',
        ];

        return (new ArrayGraphLoader($payload))->load(1);
    }

    private function hasAuditEventWithCode(AuditLoggerInterface $auditLogger, string $event, string $ekCode): bool
    {
        if (!$auditLogger instanceof ArrayAuditLogger && !$auditLogger instanceof FlakyAuditLogger) {
            return false;
        }

        foreach ($auditLogger->events() as $auditEvent) {
            if ($auditEvent instanceof AuditEvent && $auditEvent->event === $event && $auditEvent->ekCode === $ekCode) {
                return true;
            }
        }

        return false;
    }
}

final class FlakyAuditLogger implements AuditLoggerInterface
{
    private bool $shouldFail = true;

    /**
     * @var array<int, AuditEvent>
     */
    private array $events = [];

    public function log(AuditEvent $event): void
    {
        if ($this->shouldFail) {
            $this->shouldFail = false;
            throw new RuntimeException('audit failure');
        }

        $this->events[] = $event;
    }

    /**
     * @return array<int, AuditEvent>
     */
    public function events(): array
    {
        return $this->events;
    }
}
