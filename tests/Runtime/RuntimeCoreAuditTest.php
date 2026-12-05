<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Exception\UnknownLanguageException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RuntimeCoreAuditTest extends TestCase
{
    private const NOW = 1700000000;

    private static function graph(): Graph
    {
        return (new ArrayGraphLoader([
            'graph_code' => 'runtime-audit',
            'graph_id' => 42,
            'root_node_id' => 20,
            'graph_version' => '1.0.0',
            'dsl_version' => '1.0',
            'default_lang' => 'es',
            'allowed_langs' => ['es', 'en', 'ca'],
            'nodes' => [
                ['id' => 10, 'is_terminal' => false],
                ['id' => 20, 'is_terminal' => false],
                ['id' => 90, 'is_terminal' => true],
                ['id' => 70, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 101, 'from' => 20, 'to' => 10],
                ['id' => 102, 'from' => 10, 'to' => 20],
                ['id' => 407, 'from' => 20, 'to' => 90],
                ['id' => 400, 'from' => 10, 'to' => 70],
            ],
            'conditions' => [
                ['edge_id' => 407, 'rule' => 'context_value', 'params' => ['key' => 'age', 'operator' => '>=', 'value' => 18]],
                ['edge_id' => 407, 'rule' => 'visited_node', 'params' => ['nodeId' => 10]],
            ],
            'metadata' => [
                ['id' => 1, 'node_id' => 20, 'lang' => 'en', 'title' => 'Start'],
                ['id' => 2, 'node_id' => 20, 'lang' => 'es', 'title' => 'Inicio'],
                ['id' => 3, 'node_id' => 90, 'lang' => 'en', 'title' => 'End'],
            ],
            'labels' => [
                ['edge_id' => 101, 'lang' => 'en', 'text' => 'Continue'],
                ['edge_id' => 101, 'lang' => 'es', 'text' => 'Continuar'],
            ],
            'outputs' => [
                ['node_id' => 90, 'type' => 'redirect', 'url' => 'https://example.test/end', 'lang' => 'es'],
            ],
        ]))->load('runtime-audit');
    }

    private static function engine(): ExecKernel
    {
        return (new ExecKernelFactory())->build(timeProvider: FixedTimeProvider::fromTimestamp(self::NOW));
    }

    public function testBranchRevisitThenTerminalPreservesImmutableHistoryAndVersions(): void
    {
        $graph = self::graph();
        $engine = self::engine();
        $initial = $engine->start($graph, 'ca', new Context(['age' => 21]));
        $before = $initial->state->toArray();
        self::assertSame(20, $initial->state->currentNodeId);
        self::assertSame('Inicio', $initial->payload['title']);
        self::assertSame('Continuar', $initial->payload['edges'][0]['labels'][0]['text']);

        $step = $engine->choose($graph, $initial->state, 101, 'es', new Context(['answer' => 'yes']), timestamp: self::NOW + 1);
        self::assertSame(10, $step->state->currentNodeId);
        self::assertSame('', $step->payload['title']);
        self::assertSame($before, $initial->state->toArray());
        self::assertSame(['age' => 21, 'answer' => 'yes'], $step->state->context->all());
        self::assertSame(self::NOW, $step->state->createdAt);
        self::assertSame(self::NOW + 1, $step->state->updatedAt);
        self::assertSame(self::NOW + 1, $step->state->lastTransitionAt);

        $back = $engine->choose($graph, $step->state, 102, 'es', timestamp: self::NOW + 2);
        self::assertSame(20, $back->state->currentNodeId);
        self::assertSame([101, 102], $back->state->history->edges());
        self::assertSame([20, 10, 20], $back->state->history->nodes());

        $restored = SessionState::fromArray($back->state->toArray());
        $snapshot = $restored->toArray();
        $resumed = $engine->resume($graph, $restored, 'es', timestamp: self::NOW + 2);
        self::assertSame($snapshot, $resumed->state->toArray());

        $end = $engine->choose($graph, $resumed->state, 407, 'ca', timestamp: self::NOW + 3);
        self::assertSame('terminal', $end->payload['type']);
        self::assertSame('End', $end->payload['title']);
        self::assertSame('https://example.test/end', $end->payload['outputs'][0]['url']);
        self::assertNull($end->payload['outputs'][0]['label']);
        self::assertSame([101, 102, 407], $end->state->history->edges());
        self::assertSame([20, 10, 20, 90], $end->state->history->nodes());
        self::assertSame('1.0.0', $end->state->graphVersion);
        self::assertSame('1.0', $end->state->dslVersion);
        self::assertSame($snapshot, $restored->toArray());
    }

    public static function invalidChoices(): iterable
    {
        yield 'unknown edge' => [999, 'EK-SEC-NAV-001'];
        yield 'wrong origin' => [102, 'EK-SEC-NAV-001'];
        yield 'unvisited requirement' => [407, 'EK-SEC-NAV-002'];
    }

    #[DataProvider('invalidChoices')]
    public function testRejectedTransitionDoesNotMutateState(int $edge, string $code): void
    {
        $graph = self::graph();
        $engine = self::engine();
        $start = $engine->start($graph, 'es', new Context(['age' => 21]));
        $before = $start->state->toArray();
        try {
            $engine->choose($graph, $start->state, $edge, 'es', new Context(['answer' => 'not committed']));
            self::fail('Expected transition rejection.');
        } catch (ExecKernelException $e) {
            self::assertSame($code, $e->ekCode);
            self::assertSame($before, $start->state->toArray());
        }
    }

    public function testCycleBreakerAndEmptyTerminalKeepTheirApprovedContracts(): void
    {
        $graph = self::graph();
        $engine = self::engine();
        $start = $engine->start($graph, 'es', new Context(['age' => 16]));
        $step = $engine->choose($graph, $start->state, 101, 'es');
        $back = $engine->choose($graph, $step->state, 102, 'es');
        $snapshot = $back->state->toArray();
        foreach ([101 => 'EK-SEC-CYC-001', 407 => 'EK-SEC-NAV-002'] as $edge => $code) {
            try {
                $engine->choose($graph, $back->state, $edge, 'es');
                self::fail('Expected blocked transition.');
            } catch (ExecKernelException $e) {
                self::assertSame($code, $e->ekCode);
                self::assertSame($snapshot, $back->state->toArray());
            }
        }
        self::assertSame('node', $back->payload['type']);
        $terminal = $engine->choose($graph, $step->state, 400, 'es');
        self::assertSame('terminal', $terminal->payload['type']);
        self::assertSame([], $terminal->payload['outputs']);
        try {
            $engine->choose($graph, $terminal->state, 102, 'es');
            self::fail('Terminal state was navigable.');
        } catch (ExecKernelException $e) {
            self::assertSame('EK-STATE-004', $e->ekCode);
        }
    }

    public function testInvalidLanguageFailsBeforeSuccessfulStartOrNavigationEvents(): void
    {
        $graph = self::graph();
        $engine = self::engine();
        $events = [];
        foreach (['engine.started', 'runtime.session_started', 'engine.transitioned', 'navigation.end', 'runtime.node_visited'] as $name) {
            $engine->on($name, static function () use (&$events, $name): void {
                $events[] = $name;
            });
        }
        try {
            $engine->start($graph, 'fr');
            self::fail('Invalid language accepted.');
        } catch (UnknownLanguageException $e) {
            self::assertSame('EK-META-003', $e->ekCode);
        }
        self::assertSame([], $events);
        $start = $engine->start($graph, 'es', new Context(['age' => 21]));
        $events = [];
        $before = $start->state->toArray();
        try {
            $engine->choose($graph, $start->state, 101, 'fr');
            self::fail('Invalid language accepted.');
        } catch (UnknownLanguageException $e) {
            self::assertSame('EK-META-003', $e->ekCode);
        }
        self::assertSame([], $events);
        self::assertSame($before, $start->state->toArray());
    }
}
