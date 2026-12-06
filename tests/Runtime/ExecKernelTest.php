<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Migration\MigrationAction;
use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Security\FlowSecurityPolicy;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Domain\Versioning\SessionVersionMismatch;
use ExecKernel\Domain\Versioning\SessionVersionUpgradeDecision;
use ExecKernel\Domain\Versioning\SessionVersionUpgradePolicyInterface;
use ExecKernel\Exception\SessionStateSizeExceededException;
use ExecKernel\Exception\UnknownLanguageException;
use ExecKernel\Exception\VersionCompatibilityException;
use ExecKernel\Infrastructure\Migration\MigrationApplier;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class ExecKernelTest extends TestCase
{
    public function testStartReturnsPayloadAndState(): void
    {
        $graph = $this->buildGraph();
        $engine = $this->buildEngine();

        $result = $engine->start($graph, 'es', new Context(['channel' => 'web']), false, null, 1700000000);

        self::assertSame(1, $result->state->currentNodeId);
        self::assertSame('node', $result->payload['type']);
        self::assertSame('Inicio', $result->payload['title']);
    }

    public function testChooseReturnsNextStateAndPayload(): void
    {
        $graph = $this->buildGraph();
        $engine = $this->buildEngine();

        $timestamp = 1700000000;
        $initial = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);
        $result = $engine->choose($graph, $initial, 10, 'es');

        self::assertSame(2, $result->state->currentNodeId);
        self::assertSame('terminal', $result->payload['type']);
    }

    public function testChooseMergesContextUpdates(): void
    {
        $graph = $this->buildGraph();
        $engine = $this->buildEngine();

        $timestamp = 1700000000;
        $initial = new SessionState($graph->graphCode, 1, new Context(['channel' => 'web']), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);
        $updates = new Context(['age' => 22]);

        $result = $engine->choose($graph, $initial, 10, 'es', $updates);

        self::assertSame(['channel' => 'web', 'age' => 22], $result->state->context->all());
    }

    public function testGetPayloadIncludesEdgeStateMetadata(): void
    {
        $graph = $this->buildGraph();
        $engine = $this->buildEngine(new FlowSecurityPolicy(forbiddenEdges: [10]));
        $timestamp = 1700000000;
        $state = $engine->start($graph, 'es', timestamp: $timestamp)->state;
        $payload = $engine->getPayload($graph, $state, 'es', timestamp: $timestamp);

        self::assertFalse($payload['edges'][0]['enabled']);
        self::assertSame('policy_forbidden', $payload['edges'][0]['disabled_reason']);
        self::assertSame('blocked', $payload['edges'][0]['availability']);
    }

    public function testStartRejectsUnknownLanguage(): void
    {
        $graph = $this->buildGraph(['es'], 'es');
        $engine = $this->buildEngine();

        $this->expectException(UnknownLanguageException::class);

        $engine->start($graph, 'en');
    }

    public function testStartRejectsSessionStateTooLarge(): void
    {
        $graph = $this->buildGraph();
        $engine = $this->buildEngine(new FlowSecurityPolicy(maxSessionStateSize: 10));

        $this->expectException(SessionStateSizeExceededException::class);

        $engine->start($graph, 'es');
    }

    public function testChooseRejectsGraphVersionMismatch(): void
    {
        $graph = $this->buildGraph(graphVersion: '1.0.0', dslVersion: '1.0');
        $engine = $this->buildEngine();

        $timestamp = 1700000000;
        $state = new SessionState(
            $graph->graphCode,
            1,
            new Context(),
            new History([], [1]),
            $timestamp,
            $timestamp,
            $timestamp,
            graphVersion: '2.0.0',
            dslVersion: '1.0',
            flowId: 1,
        );

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('Graph version is incompatible with the session.');

        $engine->choose($graph, $state, 10, 'es');
    }

    public function testResumeRejectsDslVersionMismatch(): void
    {
        $graph = $this->buildGraph(graphVersion: '1.0.0', dslVersion: '1.0');
        $engine = $this->buildEngine();

        $timestamp = 1700000000;
        $state = new SessionState(
            $graph->graphCode,
            1,
            new Context(),
            new History([], [1]),
            $timestamp,
            $timestamp,
            $timestamp,
            graphVersion: '1.0.0',
            dslVersion: '2.0',
            flowId: 1,
        );

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('DSL version is incompatible with the session.');

        $engine->resume($graph, $state, 'es');
    }

    public function testGetPayloadUsesVersionUpgradePolicyToResolvePinnedRevision(): void
    {
        $graph = $this->buildGraph(graphVersion: '1.0.0', dslVersion: '1.0');

        $timestamp = 1700000000;
        $state = new SessionState(
            $graph->graphCode,
            1,
            new Context(),
            new History([], [1]),
            $timestamp,
            $timestamp,
            $timestamp,
            graphVersion: '1.1.0',
            dslVersion: '1.0',
            flowId: 1,
        );

        $plan = new MigrationPlan(
            version: '1.0.0-mig.001',
            author: 'tests',
            description: 'Actualizar título inicial',
            actions: [
                [
                    'type' => MigrationAction::SET_TITLE,
                    'nodeId' => 1,
                    'lang' => 'es',
                    'value' => 'Inicio migrado',
                ],
            ],
        );
        $snapshot = $this->buildGraphSnapshot(
            graphVersion: '1.1.0',
            dslVersion: '1.0',
            title: 'Inicio',
        );

        $policy = new MigratingVersionUpgradePolicy($plan, $snapshot);
        $engine = $this->buildEngine(versionUpgradePolicy: $policy);

        $payload = $engine->getPayload($graph, $state, 'es');

        self::assertSame('Inicio migrado', $payload['title']);
    }

    public function testChooseBlocksWhenVersionUpgradePolicyRejectsMismatch(): void
    {
        $graph = $this->buildGraph(graphVersion: '1.0.0', dslVersion: '1.0');

        $timestamp = 1700000000;
        $state = new SessionState(
            $graph->graphCode,
            1,
            new Context(),
            new History([], [1]),
            $timestamp,
            $timestamp,
            $timestamp,
            graphVersion: '2.0.0',
            dslVersion: '1.0',
            flowId: 1,
        );

        $engine = $this->buildEngine(versionUpgradePolicy: new BlockingVersionUpgradePolicy());

        $this->expectException(VersionCompatibilityException::class);
        $this->expectExceptionMessage('Política de versión bloqueó la sesión.');

        $engine->choose($graph, $state, 10, 'es');
    }

    private function buildEngine(
        ?FlowSecurityPolicy $securityPolicy = null,
        ?SessionVersionUpgradePolicyInterface $versionUpgradePolicy = null
    ): ExecKernel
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
            securityPolicy: $securityPolicy,
            versionUpgradePolicy: $versionUpgradePolicy,
            timeProvider: $timeProvider,
        );
    }

    /**
     * @param string[] $allowedLangs
     */
    private function buildGraph(
        array $allowedLangs = [],
        string $defaultLang = 'es',
        ?string $graphVersion = null,
        ?string $dslVersion = null,
    ): Graph {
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
            'default_lang' => $defaultLang,
            'allowed_langs' => $allowedLangs,
            'graph_version' => $graphVersion,
            'dsl_version' => $dslVersion,
        ];

        return (new ArrayGraphLoader($payload))->load(1);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildGraphSnapshot(
        string $graphVersion,
        string $dslVersion,
        string $title,
    ): array {
        return [
            'graph_id' => 1,
            'graph_code' => '1',
            'engine_version' => '1.0.0',
            'graph_version' => $graphVersion,
            'dsl_version' => $dslVersion,
            'schema_version' => '1.0',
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
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => $title],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            'outputs' => [
                ['node_id' => 2, 'type' => 'redirect', 'url' => 'https://example.com', 'label' => 'Continuar'],
            ],
            'conditions' => [],
            'default_lang' => 'es',
            'allowed_langs' => [],
        ];
    }
}

final class MigratingVersionUpgradePolicy implements SessionVersionUpgradePolicyInterface
{
    public function __construct(
        private readonly MigrationPlan $plan,
        private readonly array $snapshot,
        private readonly CompatibilityMode $mode = CompatibilityMode::LOOSE,
        private readonly MigrationApplier $applier = new MigrationApplier(),
    ) {
    }

    public function resolve(SessionVersionMismatch $mismatch): SessionVersionUpgradeDecision
    {
        $snapshot = $this->applier->apply($this->plan, $this->snapshot, $this->mode);
        $graphCode = $snapshot['graph_code'] ?? $mismatch->graph->graphCode;
        $snapshot['graph_code'] = $graphCode;
        $snapshot['graph_id'] = $snapshot['graph_id'] ?? $mismatch->graph->graphId;

        $graph = (new ArrayGraphLoader($snapshot))->load($graphCode);
        $state = new SessionState(
            $mismatch->state->graphCode,
            $mismatch->state->currentNodeId,
            $mismatch->state->context,
            $mismatch->state->history,
            $mismatch->state->createdAt,
            $mismatch->state->updatedAt,
            $mismatch->state->lastTransitionAt,
            $graph->graphVersion,
            $graph->dslVersion,
            flowId: $mismatch->state->flowId,
        );

        return SessionVersionUpgradeDecision::allow($graph, $state);
    }
}

final class BlockingVersionUpgradePolicy implements SessionVersionUpgradePolicyInterface
{
    public function resolve(SessionVersionMismatch $mismatch): SessionVersionUpgradeDecision
    {
        return SessionVersionUpgradeDecision::block('Política de versión bloqueó la sesión.', [
            'graph_version' => $mismatch->graphVersion,
            'session_graph_version' => $mismatch->sessionGraphVersion,
        ]);
    }
}
