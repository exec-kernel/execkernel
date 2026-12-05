<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class PayloadBuilderTest extends TestCase
{
    public function testBuildsNodePayloadWithFallbackLanguage(): void
    {
        $graph = $this->buildGraph();
        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $builder = new PayloadBuilder();
        $payload = $builder->build($graph, $state, 'en');

        self::assertSame('node', $payload['type']);
        self::assertSame('Inicio', $payload['title']);
        self::assertSame('Continuar', $payload['edges'][0]['labels'][0]['text']);
        self::assertTrue($payload['edges'][0]['enabled']);
        self::assertNull($payload['edges'][0]['disabled_reason']);
    }

    public function testBuildsTerminalPayload(): void
    {
        $graph = $this->buildGraph();
        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 2, new Context(), new History([10], [1, 2]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $builder = new PayloadBuilder();
        $payload = $builder->build($graph, $state, 'es');

        self::assertSame('terminal', $payload['type']);
        self::assertSame(1, count($payload['outputs']));
        self::assertSame('redirect', $payload['outputs'][0]['type']);
    }

    public function testBuildsNodePayloadWithDisabledEdgeMetadata(): void
    {
        $graph = $this->buildGraph();
        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $durationMs = null;
        $builder = new PayloadBuilder();
        $payload = $builder->build(
            $graph,
            $state,
            'es',
            $durationMs,
            [
                10 => \ExecKernel\Domain\Engine\EdgeAvailability::blocked('condition', 'context_value_failed', 'EK-RULE-003'),
            ],
        );

        self::assertFalse($payload['edges'][0]['enabled']);
        self::assertSame('context_value_failed', $payload['edges'][0]['disabled_reason']);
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
            'allowed_langs' => ['es', 'en'],
        ];

        return (new ArrayGraphLoader($payload))->load(1);
    }
}
