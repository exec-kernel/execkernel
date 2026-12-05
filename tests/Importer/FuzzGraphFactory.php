<?php

declare(strict_types=1);

use ExecKernel\Infrastructure\Validation\RawGraphData;

final class FuzzGraphFactory
{
    private const DEFAULT_LANG = 'es';

    private int $state;

    public function __construct(private readonly int $seed)
    {
        $this->state = $seed;
    }

    public function rawGraphData(bool $valid): RawGraphData
    {
        $data = $this->buildBaseRawGraphData();

        if (!$valid) {
            $data = $this->corruptRawGraphData($data);
        }

        return new RawGraphData(
            rootNodeId: 1,
            graphCode: $data['graph_code'],
            nodes: $data['nodes'],
            edges: $data['edges'],
            labels: $data['labels'],
            metadata: $data['metadata'],
            outputs: $data['outputs'],
            conditions: $data['conditions'],
            graphVersion: null,
            dslVersion: null,
            defaultLang: $data['default_lang'],
            allowedLangs: $data['allowed_langs'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function schemaPayload(bool $valid): array
    {
        $base = $this->buildBaseSchemaPayload();

        if (!$valid) {
            $edgeIndex = $this->nextIndex($base['edges']);
            $base['edges'][$edgeIndex]['to'] = 9999;
        }

        return $base;
    }

    public function dslSource(): string
    {
        $graphCode = $this->graphCode();
        $title = $this->label('Nodo', 1);
        $terminal = $this->label('Fin', 2);

        return <<<DSL
        flow {$graphCode} {
          nodes { node 1 root { meta es { title "{$title}" } } node 2 terminal { meta es { title "{$terminal}" } } }
          edges { edge 1: 1 -> 2 { label es "Continuar {$this->seed}" } }
          terminals { terminal 2 { output redirect { value "https://example.com/{$this->seed}" label "Finalizar" } } }
        }
        DSL;
    }

    public function mermaidDiagram(bool $valid): string
    {
        if (!$valid) {
            return "invalid diagram {$this->seed}";
        }

        $flowCode = $this->graphCode();
        $label = $this->label('Continuar', 0);
        $start = $this->label('Inicio', 1);
        $end = $this->label('Fin', 2);
        $content = $this->label('Contenido', 3);

        return <<<MERMAID
        flowchart TD
        %% flow: {$flowCode}
        %% lang: es
        %% root: A
        %% terminal_output: B type=content value="{$content}" label="Final"
        A[{$start}] -->|{$label}| B(({$end}))
        MERMAID;
    }

    private function buildBaseRawGraphData(): array
    {
        $nodeCount = 2 + $this->nextInt(0, 2);
        $nodes = [];
        for ($i = 1; $i <= $nodeCount; $i++) {
            $nodes[] = [
                'id' => $i,
                'is_terminal' => $i !== 1,
            ];
        }

        $edges = [];
        $labels = [];
        $edgeId = 1;
        foreach (range(2, $nodeCount) as $target) {
            $edges[] = [
                'id' => $edgeId,
                'from' => 1,
                'to' => $target,
            ];
            $labels[] = [
                'edge_id' => $edgeId,
                'lang' => self::DEFAULT_LANG,
                'text' => $this->label('Continuar', $edgeId),
            ];
            $edgeId++;
        }

        $metadata = [];
        $metadataId = 1;
        foreach ($nodes as $node) {
            $metadata[] = [
                'id' => $metadataId++,
                'node_id' => $node['id'],
                'lang' => self::DEFAULT_LANG,
                'title' => $this->label('Nodo', $node['id']),
            ];
        }

        $outputs = [];
        foreach ($nodes as $node) {
            if ($node['is_terminal'] !== true) {
                continue;
            }
            $outputs[] = [
                'node_id' => $node['id'],
                'type' => 'content',
                'label' => 'Final',
                'content' => $this->label('Salida', $node['id']),
            ];
        }

        return [
            'graph_code' => $this->graphCode(),
            'root_node_id' => 1,
            'nodes' => $nodes,
            'edges' => $edges,
            'labels' => $labels,
            'metadata' => $metadata,
            'outputs' => $outputs,
            'conditions' => [],
            'default_lang' => self::DEFAULT_LANG,
            'allowed_langs' => [self::DEFAULT_LANG],
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function corruptRawGraphData(array $data): array
    {
        $edgeIndex = $this->nextIndex($data['edges']);
        $edge = $data['edges'][$edgeIndex];
        $edge['to'] = 9999;

        $data['edges'][$edgeIndex] = $edge;

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildBaseSchemaPayload(): array
    {
        $graphCode = $this->graphCode();

        $nodes = [
            [
                'id' => 1,
                'metadata' => [
                    'title' => [self::DEFAULT_LANG => $this->label('Nodo', 1)],
                ],
            ],
            [
                'id' => 2,
                'metadata' => [
                    'title' => [self::DEFAULT_LANG => $this->label('Nodo', 2)],
                ],
            ],
        ];

        $edges = [
            [
                'id' => 1,
                'from' => 1,
                'to' => 2,
                'labels' => [
                    ['lang' => self::DEFAULT_LANG, 'text' => $this->label('Continuar', 1)],
                ],
                'rules' => [],
            ],
        ];

        $terminals = [
            [
                'nodeId' => 2,
                'type' => 'content',
                'label' => 'Final',
                'content' => $this->label('Salida', 2),
            ],
        ];

        return [
            'graph' => [
                'startNode' => 1,
                'code' => $graphCode,
                'defaultLang' => self::DEFAULT_LANG,
                'allowedLangs' => [self::DEFAULT_LANG],
            ],
            'nodes' => $nodes,
            'edges' => $edges,
            'terminals' => $terminals,
        ];
    }

    private function graphCode(): string
    {
        return 'fuzz_' . $this->seed;
    }

    private function label(string $prefix, int $suffix): string
    {
        return sprintf('%s %d %d', $prefix, $this->seed, $suffix);
    }

    /**
     * @param array<int, mixed> $items
     */
    private function nextIndex(array $items): int
    {
        return $items === [] ? 0 : $this->nextInt(0, count($items) - 1);
    }

    private function nextInt(int $min, int $max): int
    {
        $this->state = (int) (($this->state * 1103515245 + 12345) & 0x7fffffff);

        return $min + ($this->state % ($max - $min + 1));
    }
}
