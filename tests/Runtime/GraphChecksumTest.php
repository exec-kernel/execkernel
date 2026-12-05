<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\GraphChecksumCalculator;
use ExecKernel\Infrastructure\Loader\GraphLoadEventContext;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class GraphChecksumTest extends TestCase
{
    public function testChecksumRemainsStableAcrossPayloadOrdering(): void
    {
        $payload = $this->basePayload();
        $reordered = $this->reorderedPayload($payload);

        $graph = (new ArrayGraphLoader($payload))->load('graph-1');
        $graphReordered = (new ArrayGraphLoader($reordered))->load('graph-1');

        self::assertSame(
            GraphChecksumCalculator::calculate($graph),
            GraphChecksumCalculator::calculate($graphReordered),
        );
    }

    public function testGraphChecksumMismatchEmitsEvent(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $events = [];

        $dispatcher->on('graph_checksum_mismatch', function (array $payload) use (&$events): void {
            $events[] = $payload;
        });

        $context = new GraphLoadEventContext('sess-1', 1700000000, 'expected-checksum');
        $graph = (new ArrayGraphLoader($this->basePayload(), $dispatcher, $context))->load('graph-1');

        $checksum = GraphChecksumCalculator::calculate($graph);

        self::assertCount(1, $events);
        self::assertSame($checksum, $events[0]['checksum']);
        self::assertSame('expected-checksum', $events[0]['expected_checksum']);
    }

    /**
     * @return array<string, mixed>
     */
    private function basePayload(): array
    {
        return [
            'graph_id' => 1,
            'graph_code' => 'graph-1',
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            'labels' => [
                ['edge_id' => 10, 'lang' => 'es', 'text' => 'Ir'],
                ['edge_id' => 10, 'lang' => 'en', 'text' => 'Go'],
            ],
            'metadata' => [
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            'outputs' => [
                ['node_id' => 2, 'type' => 'redirect', 'url' => 'https://example.com', 'label' => 'Continuar'],
            ],
            'conditions' => [
                [
                    'edge_id' => 10,
                    'rule' => 'context_value',
                    'params' => [
                        'key' => 'age',
                        'operator' => '>=',
                        'value' => 18,
                    ],
                ],
            ],
            'webhooks' => [],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function reorderedPayload(array $payload): array
    {
        $payload['nodes'] = array_reverse($payload['nodes']);
        $payload['edges'] = array_reverse($payload['edges']);
        $payload['labels'] = array_reverse($payload['labels']);
        $payload['metadata'] = array_reverse($payload['metadata']);
        $payload['outputs'] = array_reverse($payload['outputs']);
        $payload['conditions'] = array_reverse($payload['conditions']);

        return $payload;
    }
}
