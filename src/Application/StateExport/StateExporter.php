<?php

declare(strict_types=1);

namespace ExecKernel\Application\StateExport;

use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Metadata;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\NodeNotFoundException;
use InvalidArgumentException;

final class StateExporter
{
    /**
     * @param array<int, array<string, mixed>>|null $timeline
     * @param array<string, mixed>|null $contextPolicy
     * @param array<string, mixed>|null $timeSnapshot
     */
    public function __construct(
        private readonly ?array $timeline = null,
        private readonly ?array $contextPolicy = null,
        private readonly ?array $timeSnapshot = null,
        private readonly ?string $engineVersion = null,
        private readonly ?string $sessionId = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function export(Graph $graph, SessionState $sessionState, string $lang): array
    {
        $sessionState->assertGraphCode($graph->graphCode);
        $nodeId = $sessionState->currentNodeId;
        $node = $graph->nodesById[$nodeId] ?? null;

        if (!$node instanceof Node) {
            throw new NodeNotFoundException($nodeId);
        }

        $history = $sessionState->history->toArray();
        $timeline = $this->timeline ?? ($history['timeline'] ?? null);
        $normalizedTimeline = null;

        if ($timeline !== null) {
            if (!is_array($timeline)) {
                throw new InvalidArgumentException('history.timeline must be an array when provided.');
            }
            $normalizedTimeline = $this->normalizeTimeline($timeline);
        }

        $historyPayload = [
            'visited_nodes' => $history['nodes'] ?? [],
            'used_edges' => $history['edges'] ?? [],
        ];

        if ($normalizedTimeline !== null) {
            $historyPayload['timeline'] = $normalizedTimeline;
        }

        $current = [
            'node_id' => $nodeId,
            'is_terminal' => $node->isTerminal,
            'available_edges' => $this->resolveAvailableEdges($graph, $nodeId),
        ];

        $metadata = $this->resolveMetadata($graph, $nodeId, $lang);
        if ($metadata !== null) {
            $current['metadata'] = $metadata;
        }

        $export = [
            'export_version' => '1.0.0',
            'graph_code' => $graph->graphCode,
            'flow_id' => $sessionState->flowId,
            'current' => $current,
            'history' => $historyPayload,
            'context' => [
                'values' => $sessionState->context->toArray(),
            ],
        ];

        if ($this->sessionId !== null) {
            $export['session_id'] = $this->sessionId;
        }

        $versions = $this->buildVersions($graph, $sessionState);
        if ($versions !== []) {
            $export['versions'] = $versions;
        }

        $timeSnapshot = $this->normalizeTimeSnapshot($this->timeSnapshot);
        if ($timeSnapshot !== null) {
            $export['time_snapshot'] = $timeSnapshot;
        }

        $contextPolicy = $this->normalizeContextPolicy($this->contextPolicy);
        if ($contextPolicy !== null) {
            $export['context_policy'] = $contextPolicy;
        }

        return $export;
    }

    public function exportAsJson(Graph $graph, SessionState $sessionState, string $lang): string
    {
        return json_encode(
            $this->export($graph, $sessionState, $lang),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
        );
    }

    /**
     * @return array<string, string>
     */
    private function buildVersions(Graph $graph, SessionState $sessionState): array
    {
        $graphVersion = $sessionState->graphVersion ?? $graph->graphVersion;
        $dslVersion = $sessionState->dslVersion ?? $graph->dslVersion;

        $versions = [
            'engine_version' => $this->engineVersion,
            'graph_version' => $graphVersion,
            'dsl_version' => $dslVersion,
            'schema_version' => $graph->schemaVersion,
        ];

        return array_filter(
            $versions,
            static fn ($value): bool => $value !== null && $value !== '',
        );
    }

    /**
     * @param array<int, array<string, mixed>> $timeline
     * @return array<int, array<string, mixed>>
     */
    private function normalizeTimeline(array $timeline): array
    {
        foreach ($timeline as $index => $event) {
            if (!is_array($event)) {
                throw new InvalidArgumentException('Timeline entries must be objects.');
            }

            if (array_key_exists('ts', $event)) {
                $event['ts'] = $this->normalizeTimestamp($event['ts'], 'history.timeline.ts');
            }

            $timeline[$index] = $event;
        }

        return $timeline;
    }

    /**
     * @param array<string, mixed>|null $contextPolicy
     * @return array<string, mixed>|null
     */
    private function normalizeContextPolicy(?array $contextPolicy): ?array
    {
        if ($contextPolicy === null) {
            return null;
        }

        if (array_key_exists('expires_at', $contextPolicy)) {
            $contextPolicy['expires_at'] = $this->normalizeTimestamp(
                $contextPolicy['expires_at'],
                'context_policy.expires_at',
            );
        }

        return $contextPolicy;
    }

    /**
     * @param array<string, mixed>|null $timeSnapshot
     * @return array<string, mixed>|null
     */
    private function normalizeTimeSnapshot(?array $timeSnapshot): ?array
    {
        if ($timeSnapshot === null) {
            return null;
        }

        if (array_key_exists('timestamp', $timeSnapshot)) {
            $timeSnapshot['timestamp'] = $this->normalizeTimestamp(
                $timeSnapshot['timestamp'],
                'time_snapshot.timestamp',
            );
        }

        return $timeSnapshot;
    }

    private function normalizeTimestamp(mixed $value, string $path): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value)) {
            $date=(new DateTimeEvaluator('UTC'))->toDateTime($value);
            if ($date!==null) return $date->getTimestamp();
        }
        throw new InvalidArgumentException(sprintf('Invalid absolute timestamp for %s.', $path));
    }

    /**
     * @return int[]
     */
    private function resolveAvailableEdges(Graph $graph, int $nodeId): array
    {
        $edges = $graph->edgesFrom[$nodeId] ?? [];
        $available = [];

        foreach ($edges as $edge) {
            if (!$edge instanceof Edge) {
                continue;
            }

            $available[] = $edge->id;
        }

        return $available;
    }

    /**
     * @return array{title: string, subtitle: ?string, description: ?string}|null
     */
    private function resolveMetadata(Graph $graph, int $nodeId, string $lang): ?array
    {
        $metadataByLang = $graph->metadataByNode[$nodeId] ?? [];
        $resolvedLang = $this->resolveLang($metadataByLang, $lang, $graph->defaultLang);

        if ($resolvedLang === null) {
            return null;
        }

        $metadata = $metadataByLang[$resolvedLang] ?? null;
        if (!$metadata instanceof Metadata) {
            return null;
        }

        return [
            'title' => $metadata->title,
            'subtitle' => $metadata->subtitle,
            'description' => $metadata->description,
        ];
    }

    /**
     * @param array<string, mixed> $byLang
     */
    private function resolveLang(array $byLang, string $requested, ?string $defaultLang): ?string
    {
        if ($requested !== '' && array_key_exists($requested, $byLang)) {
            return $requested;
        }

        if ($defaultLang !== null && $defaultLang !== '' && array_key_exists($defaultLang, $byLang)) {
            return $defaultLang;
        }

        $first = array_key_first($byLang);

        return is_string($first) ? $first : null;
    }
}
