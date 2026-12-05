<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation;

final class RawGraphData
{
    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param array<int, array<string, mixed>> $edges
     * @param array<int, array<string, mixed>> $labels
     * @param array<int, array<string, mixed>> $metadata
     * @param array<int, array<string, mixed>> $outputs
     * @param array<int, array<string, mixed>> $conditions
     * @param string[] $allowedLangs
     * @param int[]|null $activeNodes
     * @param int[]|null $activeEdges
     */
    public function __construct(
        private readonly string $graphCode,
        private readonly mixed $rootNodeId,
        private readonly array $nodes,
        private readonly array $edges,
        private readonly array $labels,
        private readonly array $metadata,
        private readonly array $outputs,
        private readonly array $conditions,
        private readonly ?string $graphVersion = null,
        private readonly ?string $dslVersion = null,
        private readonly ?string $defaultLang = null,
        private readonly array $allowedLangs = [],
        private readonly ?string $schemaVersion = null,
        private readonly ?array $activeNodes = null,
        private readonly ?array $activeEdges = null,
    ) {
    }

    public function rootNodeId(): mixed
    {
        return $this->rootNodeId;
    }

    public function graphCode(): string
    {
        return $this->graphCode;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function nodes(): array
    {
        return $this->nodes;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function edges(): array
    {
        return $this->edges;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function labels(): array
    {
        return $this->labels;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function metadata(): array
    {
        return $this->metadata;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function outputs(): array
    {
        return $this->outputs;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function conditions(): array
    {
        return $this->conditions;
    }

    public function graphVersion(): ?string
    {
        return $this->graphVersion;
    }

    public function dslVersion(): ?string
    {
        return $this->dslVersion;
    }

    public function defaultLang(): ?string
    {
        return $this->defaultLang;
    }

    public function schemaVersion(): ?string
    {
        return $this->schemaVersion;
    }

    /**
     * @return string[]
     */
    public function allowedLangs(): array
    {
        return $this->allowedLangs;
    }

    /**
     * @return int[]|null
     */
    public function activeNodes(): ?array
    {
        return $this->activeNodes;
    }

    /**
     * @return int[]|null
     */
    public function activeEdges(): ?array
    {
        return $this->activeEdges;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'graph_code' => $this->graphCode,
            'root_node_id' => $this->rootNodeId,
            'nodes' => $this->nodes,
            'edges' => $this->edges,
            'labels' => $this->labels,
            'metadata' => $this->metadata,
            'outputs' => $this->outputs,
            'conditions' => $this->conditions,
            'graph_version' => $this->graphVersion,
            'dsl_version' => $this->dslVersion,
            'default_lang' => $this->defaultLang,
            'allowed_langs' => $this->allowedLangs,
            'schema_version' => $this->schemaVersion,
        ];

        if ($this->activeNodes !== null) {
            $data['active_nodes'] = $this->activeNodes;
        }

        if ($this->activeEdges !== null) {
            $data['active_edges'] = $this->activeEdges;
        }

        return $data;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function nodesById(): array
    {
        $indexed = [];
        foreach ($this->nodes as $node) {
            $id = $node['id'] ?? null;
            if (is_int($id)) {
                $indexed[$id] = $node;
            }
        }

        return $indexed;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function edgesById(): array
    {
        $indexed = [];
        foreach ($this->edges as $edge) {
            $id = $edge['id'] ?? null;
            if (is_int($id)) {
                $indexed[$id] = $edge;
            }
        }

        return $indexed;
    }

    /**
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function edgesFromNode(): array
    {
        $indexed = [];
        foreach ($this->edges as $edge) {
            $from = $edge['from'] ?? null;
            if (!is_int($from)) {
                continue;
            }
            $indexed[$from][] = $edge;
        }

        return $indexed;
    }

}
