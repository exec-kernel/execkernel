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
use ExecKernel\Domain\Session\SessionLockInterface;
use ExecKernel\Domain\Session\StateVersioningInterface;
use ExecKernel\Exception\SessionLockNotAcquiredException;
use ExecKernel\Exception\SessionPersistenceConflictException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Observability\MetricsAdapterInterface;
use ExecKernel\Observability\RuntimeMetricNames;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class ExecKernelConcurrencyTest extends TestCase
{
    public function testStartThrowsWhenLockCannotBeAcquired(): void
    {
        $graph = $this->buildGraph();
        $metrics = new InMemoryMetricsAdapter();
        $engine = $this->buildEngine(new FailingSessionLock(), null, $metrics);

        $this->expectException(SessionLockNotAcquiredException::class);

        try {
            $engine->start($graph, 'es', sessionId: 'session-123');
        } catch (SessionLockNotAcquiredException $exception) {
            self::assertSame('EK-LOCK-001', $exception->ekCode);
            self::assertArrayHasKey(RuntimeMetricNames::CONCURRENCY_ERRORS, $metrics->counters);

            throw $exception;
        }
    }

    public function testChooseReleasesLockAndThrowsCasConflict(): void
    {
        $graph = $this->buildGraph();
        $metrics = new InMemoryMetricsAdapter();
        $lock = new RecordingSessionLock();
        $versioning = new ConflictingStateVersioning('persisted-hash');
        $engine = $this->buildEngine($lock, $versioning, $metrics);

        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $this->expectException(SessionPersistenceConflictException::class);

        try {
            $engine->choose(
                $graph,
                $state,
                10,
                'es',
                sessionId: 'session-abc',
                expectedStateHash: 'stale-hash',
            );
        } catch (SessionPersistenceConflictException $exception) {
            self::assertSame('EK-STATE-007', $exception->ekCode);
            self::assertTrue($lock->released);
            self::assertSame([], $state->history->edges());
            self::assertArrayHasKey(RuntimeMetricNames::CONCURRENCY_ERRORS, $metrics->counters);

            throw $exception;
        }
    }

    public function testChooseStopsWhenLockIsRejected(): void
    {
        $graph = $this->buildGraph();
        $metrics = new InMemoryMetricsAdapter();
        $lock = new RecordingSessionLock(false);
        $engine = $this->buildEngine($lock, null, $metrics);

        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $this->expectException(SessionLockNotAcquiredException::class);

        try {
            $engine->choose($graph, $state, 10, 'es', sessionId: 'session-lock-fail');
        } catch (SessionLockNotAcquiredException $exception) {
            self::assertSame('EK-LOCK-001', $exception->ekCode);
            self::assertFalse($lock->released);
            self::assertArrayHasKey(RuntimeMetricNames::CONCURRENCY_ERRORS, $metrics->counters);

            throw $exception;
        }
    }

    private function buildEngine(
        ?SessionLockInterface $sessionLock = null,
        ?StateVersioningInterface $versioning = null,
        ?MetricsAdapterInterface $metricsAdapter = null,
    ): ExecKernel {
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $navigator = new Navigator(
            new ConditionEvaluator([], $dispatcher, $timeProvider),
            new CycleBreaker($dispatcher),
            $dispatcher,
        );

        return new ExecKernel(
            $navigator,
            new PayloadBuilder(),
            $dispatcher,
            sessionLock: $sessionLock,
            stateVersioning: $versioning,
            metricsCollector: $metricsAdapter,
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
}

final class InMemoryMetricsAdapter implements MetricsAdapterInterface
{
    /** @var array<string, array<int, array{labels: array<string, int|float|string>, amount: int}>> */
    public array $counters = [];

    public function incrementCounter(string $metricName, array $labels = [], int $amount = 1): void
    {
        $this->counters[$metricName][] = ['labels' => $labels, 'amount' => $amount];
    }

    public function observeHistogram(string $metricName, float $value, array $labels = []): void
    {
    }

    public function setGauge(string $metricName, float $value, array $labels = []): void
    {
    }
}

final class RecordingSessionLock implements SessionLockInterface
{
    public bool $released = false;

    public function __construct(private readonly bool $acquire = true)
    {
    }

    public function acquire(string $sessionId): bool
    {
        return $this->acquire;
    }

    public function release(string $sessionId): void
    {
        $this->released = true;
    }
}

final class FailingSessionLock implements SessionLockInterface
{
    public function acquire(string $sessionId): bool
    {
        return false;
    }

    public function release(string $sessionId): void
    {
    }
}

final class ConflictingStateVersioning implements StateVersioningInterface
{
    public function __construct(private readonly ?string $persistedHash)
    {
    }

    public function assertVersion(string $sessionId, SessionState $state, ?string $expectedHash = null): void
    {
        if ($expectedHash !== $this->persistedHash) {
            throw new SessionPersistenceConflictException($sessionId, $expectedHash, $this->persistedHash);
        }
    }

    public function hash(SessionState $state): ?string
    {
        return $this->persistedHash;
    }
}
