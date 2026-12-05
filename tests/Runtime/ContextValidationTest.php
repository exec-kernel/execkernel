<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Security\FlowSecurityPolicy;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\ContextValidationPolicy;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidContextKeyException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class ContextValidationTest extends TestCase
{
    public function testStartRejectsContextOutsideAllowlist(): void
    {
        $graph = $this->buildGraph();
        $policy = new ContextValidationPolicy(keyWhitelist: ['allowed']);
        $engine = $this->buildEngine(new FlowSecurityPolicy(contextPolicy: $policy));

        $context = new Context(['allowed' => true, 'blocked' => false]);

        $this->expectException(InvalidContextKeyException::class);

        $engine->start($graph, 'es', $context);
    }

    public function testNavigateRejectsContextUpdatesOutsideRegex(): void
    {
        $graph = $this->buildGraph();
        $policy = new ContextValidationPolicy(keyRegex: '/^(age|city)$/');
        $navigator = $this->buildNavigator(new FlowSecurityPolicy(contextPolicy: $policy));
        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(['age' => 20]), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);
        $updates = new Context(['invalid' => 'value']);

        $this->expectException(InvalidContextKeyException::class);

        $navigator->navigate($graph, $state, 10, $updates);
    }

    public function testExpiredSessionRejectsBeforeContextUpdates(): void
    {
        $graph = $this->buildGraph();
        $policy = new ContextValidationPolicy(keyWhitelist: ['allowed']);
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $evaluator = new ConditionEvaluator([], $dispatcher, $timeProvider, null, null, 5);
        $navigator = new Navigator(
            $evaluator,
            new CycleBreaker($dispatcher),
            $dispatcher,
            securityPolicy: new FlowSecurityPolicy(contextPolicy: $policy),
        );

        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(['allowed' => true]), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);
        $updates = new Context(['blocked' => false]);

        $this->expectException(\ExecKernel\Exception\SessionExpiredException::class);

        $navigator->navigate($graph, $state, 10, $updates, 'sess-context-exp', 1700000010);
    }

    private function buildEngine(?FlowSecurityPolicy $policy = null): ExecKernel
    {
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
            securityPolicy: $policy,
        );
    }

    private function buildNavigator(?FlowSecurityPolicy $policy = null): Navigator
    {
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);

        return new Navigator(
            new ConditionEvaluator([], $dispatcher, $timeProvider),
            new CycleBreaker($dispatcher),
            $dispatcher,
            securityPolicy: $policy,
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
                ['node_id' => 2, 'type' => 'content', 'label' => 'Fin', 'content' => 'Hecho'],
            ],
        ];

        return (new ArrayGraphLoader($payload))->load(1);
    }
}
