<?php

declare(strict_types=1);

namespace ExecKernel\Tests\Fixtures\Benchmarks;

use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\EdgeLabel;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Metadata;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Domain\Graph\Condition;
use ExecKernel\Domain\Graph\TerminalOutput;

final class GraphFixtures
{
    public static function smallGraph(): Graph
    {
        return self::buildLinearGraph(101, 10, 3);
    }

    public static function mediumGraph(): Graph
    {
        return self::buildLinearGraph(202, 100, 4);
    }

    public static function largeGraph(): Graph
    {
        return self::buildLinearGraph(303, 500, 5);
    }

    public static function graphWithConditions(): Graph
    {
        $nodes = [
            new Node(1, false),
            new Node(2, true),
        ];

        $edge = new Edge(1, 1, 2);
        $edgesFrom = [
            1 => [$edge],
        ];

        $labelsByEdge = [
            1 => [
                'es' => new EdgeLabel(1, 'es', 'Continuar'),
            ],
        ];

        $metadataByNode = [
            1 => [
                'es' => new Metadata(1, 1, 'es', 'Inicio', 'Paso 1', 'Nodo inicial'),
            ],
            2 => [
                'es' => new Metadata(2, 2, 'es', 'Fin', 'Paso 2', 'Nodo terminal'),
            ],
        ];

        $outputsByNode = [
            2 => [
                new TerminalOutput(2, 'content', null, 'Finalizar', 'same_tab', 'es', 'Fin del flujo'),
            ],
        ];

        $conditionsByEdge = [
            1 => [
                new Condition('context_value', [
                    'key' => 'age',
                    'operator' => '>=',
                    'value' => 18,
                ]),
                new Condition('visited_node', [
                    'node_id' => 1,
                    'must_be_visited' => true,
                ]),
            ],
        ];

        return new Graph(
            rootNodeId: 1,
            graphCode: 'graph-404',
            graphId: 404,
            nodesById: $nodes,
            edgesFrom: $edgesFrom,
            labelsByEdge: $labelsByEdge,
            metadataByNode: $metadataByNode,
            outputsByNode: $outputsByNode,
            conditionsByEdge: $conditionsByEdge,
            defaultLang: 'es',
            allowedLangs: ['es'],
        );
    }

    public static function heavyRulesGraph(): Graph
    {
        $graphId = 505;
        $nodeCount = 10;
        $branchEvery = 2;

        $nodes = [];
        $edgesFrom = [];
        $labelsByEdge = [];
        $metadataByNode = [];
        $outputsByNode = [];

        for ($i = 1; $i <= $nodeCount; $i++) {
            $nodes[] = new Node($i, $i === $nodeCount);
            $metadataByNode[$i] = [
                'es' => new Metadata($i, $i, 'es', "Nodo {$i}", "Paso {$i}", "Descripción del nodo {$i}"),
            ];
        }

        $edgeId = 1;
        for ($i = 1; $i < $nodeCount; $i++) {
            $edgeId = self::addEdge($edgesFrom, $labelsByEdge, $edgeId, $i, $i + 1);

            if ($branchEvery > 0 && $i % $branchEvery === 0 && $i + 2 <= $nodeCount) {
                $edgeId = self::addEdge($edgesFrom, $labelsByEdge, $edgeId, $i, $i + 2);
            }
        }

        $outputsByNode[$nodeCount] = [
            new TerminalOutput($nodeCount, 'content', null, 'Finalizar', 'same_tab', 'es', "Salida del nodo {$nodeCount}"),
        ];

        // 80 valid predicates distributed across the first three chosen
        // edges, each below or at the existing 32-condition hard limit.
        $chunks = array_chunk(self::buildHeavyConditions(), 32);
        $conditionsByEdge = [
            $edgesFrom[1][0]->id => $chunks[0],
            $edgesFrom[2][0]->id => $chunks[1],
            $edgesFrom[3][0]->id => $chunks[2],
        ];

        return new Graph(
            rootNodeId: 1,
            graphCode: "graph-{$graphId}",
            graphId: $graphId,
            nodesById: $nodes,
            edgesFrom: $edgesFrom,
            labelsByEdge: $labelsByEdge,
            metadataByNode: $metadataByNode,
            outputsByNode: $outputsByNode,
            conditionsByEdge: $conditionsByEdge,
            defaultLang: 'es',
            allowedLangs: ['es'],
        );
    }

    private static function buildLinearGraph(int $graphId, int $nodeCount, int $branchEvery): Graph
    {
        $nodes = [];
        $edgesFrom = [];
        $labelsByEdge = [];
        $metadataByNode = [];
        $outputsByNode = [];

        for ($i = 1; $i <= $nodeCount; $i++) {
            $nodes[] = new Node($i, $i === $nodeCount);
            $metadataByNode[$i] = [
                'es' => new Metadata($i, $i, 'es', "Nodo {$i}", "Paso {$i}", "Descripción del nodo {$i}"),
            ];
        }

        $edgeId = 1;
        for ($i = 1; $i < $nodeCount; $i++) {
            $edgeId = self::addEdge($edgesFrom, $labelsByEdge, $edgeId, $i, $i + 1);

            if ($branchEvery > 0 && $i % $branchEvery === 0 && $i + 2 <= $nodeCount) {
                $edgeId = self::addEdge($edgesFrom, $labelsByEdge, $edgeId, $i, $i + 2);
            }
        }

        $outputsByNode[$nodeCount] = [
            new TerminalOutput($nodeCount, 'content', null, 'Finalizar', 'same_tab', 'es', "Salida del nodo {$nodeCount}"),
        ];

        return new Graph(
            rootNodeId: 1,
            graphCode: "graph-{$graphId}",
            graphId: $graphId,
            nodesById: $nodes,
            edgesFrom: $edgesFrom,
            labelsByEdge: $labelsByEdge,
            metadataByNode: $metadataByNode,
            outputsByNode: $outputsByNode,
            conditionsByEdge: [],
            defaultLang: 'es',
            allowedLangs: ['es'],
        );
    }

    /**
     * @param array<int, Edge[]> $edgesFrom
     * @param array<int, array<string, EdgeLabel>> $labelsByEdge
     */
    private static function addEdge(array &$edgesFrom, array &$labelsByEdge, int $edgeId, int $from, int $to): int
    {
        $edge = new Edge($edgeId, $from, $to);
        $edgesFrom[$from][] = $edge;
        $labelsByEdge[$edgeId] = [
            'es' => new EdgeLabel($edgeId, 'es', "Ir a {$to}"),
        ];

        return $edgeId + 1;
    }

    /**
     * @return Condition[]
     */
    private static function buildHeavyConditions(): array
    {
        $conditions = [];

        for ($i = 1; $i <= 50; $i++) {
            $conditions[] = new Condition('context_value', [
                'key' => "flag_{$i}",
                'operator' => 'not_exists',
            ]);
        }

        for ($i = 1; $i <= 20; $i++) {
            $conditions[] = new Condition('time_window', [
                'start_date' => '2000-01-01',
                'end_date' => '2100-01-01',
                'start_time' => '00:00',
                'end_time' => '23:59',
                'weekdays' => [
                    'monday',
                    'tuesday',
                    'wednesday',
                    'thursday',
                    'friday',
                    'saturday',
                    'sunday',
                ],
            ]);
        }

        for ($i = 1; $i <= 10; $i++) {
            $conditions[] = new Condition('visited_node', [
                'node_id' => $i,
                'must_be_visited' => $i <= 3,
            ]);
        }

        return $conditions;
    }
}
