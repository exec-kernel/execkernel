<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Loader;

use ExecKernel\Domain\Graph\Graph;

final class GraphChecksumCalculator
{
    public static function calculate(Graph $graph): string
    {
        $payload = [
            'root_node_id' => $graph->rootNodeId,
            'nodes' => self::normalizeNodes($graph),
            'edges' => self::normalizeEdges($graph),
            'labels' => self::normalizeLabels($graph),
            'metadata' => self::normalizeMetadata($graph),
            'outputs' => self::normalizeOutputs($graph),
            'conditions' => self::normalizeConditions($graph),
        ];

        $json = json_encode(self::normalizeValue($payload), JSON_THROW_ON_ERROR);

        return hash('sha256', $json);
    }

    /**
     * @return array<int, array<string, bool|int>>
     */
    private static function normalizeNodes(Graph $graph): array
    {
        $nodes = [];

        foreach ($graph->nodesById as $nodeId => $node) {
            $nodes[] = [
                'id' => $nodeId,
                'is_terminal' => $node->isTerminal,
            ];
        }

        usort(
            $nodes,
            static fn (array $left, array $right): int => $left['id'] <=> $right['id'],
        );

        return $nodes;
    }

    /**
     * @return array<int, array<string, int>>
     */
    private static function normalizeEdges(Graph $graph): array
    {
        $edges = [];

        foreach ($graph->edgesById as $edge) {
            $edges[] = [
                'id' => $edge->id,
                'from_node' => $edge->fromNode,
                'to_node' => $edge->toNode,
            ];
        }

        usort(
            $edges,
            static fn (array $left, array $right): int => $left['id'] <=> $right['id'],
        );

        return $edges;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function normalizeLabels(Graph $graph): array
    {
        $labels = [];

        foreach ($graph->labelsByEdge as $edgeId => $labelsByLang) {
            foreach ($labelsByLang as $lang => $label) {
                $labels[] = [
                    'edge_id' => $edgeId,
                    'lang' => $lang,
                    'text' => $label->text,
                    'description' => $label->description,
                    'extras' => $label->extras === null ? null : self::normalizeValue($label->extras),
                ];
            }
        }

        usort(
            $labels,
            static function (array $left, array $right): int {
                $edgeCompare = $left['edge_id'] <=> $right['edge_id'];
                if ($edgeCompare !== 0) {
                    return $edgeCompare;
                }

                return ($left['lang'] ?? '') <=> ($right['lang'] ?? '');
            },
        );

        return $labels;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function normalizeMetadata(Graph $graph): array
    {
        $metadata = [];

        foreach ($graph->metadataByNode as $nodeId => $metadataByLang) {
            foreach ($metadataByLang as $lang => $entry) {
                $metadata[] = [
                    'id' => $entry->id,
                    'node_id' => $nodeId,
                    'lang' => $lang,
                    'title' => $entry->title,
                    'subtitle' => $entry->subtitle,
                    'description' => $entry->description,
                    'extras' => $entry->extras === null ? null : self::normalizeValue($entry->extras),
                ];
            }
        }

        usort(
            $metadata,
            static function (array $left, array $right): int {
                $nodeCompare = $left['node_id'] <=> $right['node_id'];
                if ($nodeCompare !== 0) {
                    return $nodeCompare;
                }

                return ($left['lang'] ?? '') <=> ($right['lang'] ?? '');
            },
        );

        return $metadata;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function normalizeOutputs(Graph $graph): array
    {
        $outputs = [];

        foreach ($graph->outputsByNode as $nodeId => $entries) {
            foreach ($entries as $output) {
                $outputs[] = self::normalizeValue([
                    'node_id' => $output->nodeId ?? $nodeId,
                    'type' => $output->type,
                    'url' => $output->url,
                    'label' => $output->label,
                    'open_behavior' => $output->openBehavior,
                    'lang' => $output->lang,
                    'content' => $output->content,
                ]);
            }
        }

        return self::sortNormalizedList($outputs);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function normalizeConditions(Graph $graph): array
    {
        $conditions = [];

        foreach ($graph->conditionsByEdge as $edgeId => $entries) {
            foreach ($entries as $condition) {
                $conditionPayload = $condition->toArray();
                $conditions[] = self::normalizeValue([
                    'edge_id' => $edgeId,
                    'rule' => $conditionPayload['rule'] ?? null,
                    'params' => self::normalizeValue($conditionPayload['params'] ?? []),
                    'version' => $conditionPayload['version'] ?? null,
                ]);
            }
        }

        return self::sortNormalizedList($conditions);
    }

    /**
     * @param array<int, array<string, mixed>> $list
     * @return array<int, array<string, mixed>>
     */
    private static function sortNormalizedList(array $list): array
    {
        usort(
            $list,
            static fn (array $left, array $right): int => self::normalizedKey($left) <=> self::normalizedKey($right),
        );

        return $list;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private static function normalizedKey(array $entry): string
    {
        return json_encode($entry, JSON_THROW_ON_ERROR);
    }

    private static function normalizeValue(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            $normalized = [];
            foreach ($value as $item) {
                $normalized[] = self::normalizeValue($item);
            }

            return $normalized;
        }

        $normalized = [];
        $keys = array_keys($value);
        sort($keys);

        foreach ($keys as $key) {
            $normalized[$key] = self::normalizeValue($value[$key]);
        }

        return $normalized;
    }
}
