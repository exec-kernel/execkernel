<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\EdgeLabel;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Metadata;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Domain\Graph\TerminalOutput;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\NodeNotFoundException;

final class PayloadBuilder
{
    private readonly StopwatchInterface $stopwatch;
    private readonly PayloadSanitizerInterface $payloadSanitizer;

    public function __construct(
        ?StopwatchInterface $stopwatch = null,
        ?PayloadSanitizerInterface $payloadSanitizer = null,
    )
    {
        $this->stopwatch = $stopwatch ?? new MonotonicStopwatch();
        $this->payloadSanitizer = $payloadSanitizer ?? new NoopPayloadSanitizer();
    }

    /**
     * @return array<string, mixed>
     */
    public function build(
        Graph $graph,
        SessionState $state,
        string $lang,
        ?float &$durationMs = null,
        ?array $edgeStates = null,
    ): array
    {
        $state->assertGraphRevision($graph);
        $buildStart = $this->stopwatch->start();
        $nodeId = $state->currentNodeId;
        $node = $graph->nodesById[$nodeId] ?? null;

        if (!$node instanceof Node) {
            throw new NodeNotFoundException($nodeId);
        }

        if ($node->isTerminal) {
            $payload = $this->buildTerminalPayload($graph, $state, $lang);
            PayloadBudgetValidator::assertWithinBudget($payload, $nodeId);
            $durationMs = BudgetDuration::elapsed($buildStart);
            return $payload;
        }

        $payload = $this->buildNodePayload($graph, $state, $lang, $edgeStates);
        PayloadBudgetValidator::assertWithinBudget($payload, $nodeId);
        $durationMs = BudgetDuration::elapsed($buildStart);
        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public function buildNodePayload(
        Graph $graph,
        SessionState $state,
        string $lang,
        ?array $edgeStates = null,
    ): array
    {
        $state->assertGraphRevision($graph);
        $nodeId = $state->currentNodeId;
        $metadata = $this->resolveMetadata($graph, $nodeId, $lang);

        $edges = [];
        foreach ($graph->edgesFrom[$nodeId] ?? [] as $edge) {
            if (!$edge instanceof Edge) {
                continue;
            }

            $label = $this->resolveLabel($graph, $edge->id, $lang);
            $availability = $edgeStates[$edge->id] ?? EdgeAvailability::pending(reason: 'not_evaluated');
            if (!$availability instanceof EdgeAvailability) {
                throw new \InvalidArgumentException('Expected EdgeAvailability.');
            }
            $labels = $label === null ? [] : [$label];
            $labels = $this->payloadSanitizer->labels($labels);

            $edges[] = [
                'id' => $edge->id,
                'from' => $edge->fromNode,
                'to' => $edge->toNode,
                'labels' => $labels,
                ...$availability->toPayload(),
            ];
        }

        return [
            'type' => 'node',
            'node_id' => $nodeId,
            'title' => $this->payloadSanitizer->title($metadata['title']),
            'subtitle' => $this->payloadSanitizer->subtitle($metadata['subtitle']),
            'description' => $this->payloadSanitizer->description($metadata['description']),
            'extras' => $metadata['extras'],
            'edges' => $edges,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function buildTerminalPayload(Graph $graph, SessionState $state, string $lang): array
    {
        $state->assertGraphRevision($graph);
        $nodeId = $state->currentNodeId;
        $metadata = $this->resolveMetadata($graph, $nodeId, $lang);
        $outputs = $this->buildOutputs($graph, $nodeId, $lang);

        return [
            'type' => 'terminal',
            'node_id' => $nodeId,
            'title' => $this->payloadSanitizer->title($metadata['title']),
            'subtitle' => $this->payloadSanitizer->subtitle($metadata['subtitle']),
            'description' => $this->payloadSanitizer->description($metadata['description']),
            'extras' => $metadata['extras'],
            'outputs' => $outputs,
        ];
    }

    /**
     * @return array{title: string, subtitle: ?string, description: ?string, extras: array<string, mixed>|null}
     */
    private function resolveMetadata(Graph $graph, int $nodeId, string $lang): array
    {
        $metadataByLang = $graph->metadataByNode[$nodeId] ?? [];
        $resolvedLang = $this->resolveLang($metadataByLang, $lang, $graph->defaultLang);

        if ($resolvedLang === null) {
            return [
                'title' => '',
                'subtitle' => null,
                'description' => null,
                'extras' => null,
            ];
        }

        $metadata = $metadataByLang[$resolvedLang];
        if (!$metadata instanceof Metadata) {
            return [
                'title' => '',
                'subtitle' => null,
                'description' => null,
                'extras' => null,
            ];
        }

        return [
            'title' => $metadata->title,
            'subtitle' => $metadata->subtitle,
            'description' => $metadata->description,
            'extras' => $metadata->extras,
        ];
    }

    /**
     * @return array{text: string, description: ?string, extras: array<string, mixed>|null}|null
     */
    private function resolveLabel(Graph $graph, int $edgeId, string $lang): ?array
    {
        $labelsByLang = $graph->labelsByEdge[$edgeId] ?? [];
        $resolvedLang = $this->resolveLang($labelsByLang, $lang, $graph->defaultLang);

        if ($resolvedLang === null) {
            return null;
        }

        $label = $labelsByLang[$resolvedLang] ?? null;
        if (!$label instanceof EdgeLabel) {
            return null;
        }

        return [
            'text' => $label->text,
            'description' => $label->description,
            'extras' => $label->extras,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildOutputs(Graph $graph, int $nodeId, string $lang): array
    {
        $outputs = $graph->outputsByNode[$nodeId] ?? [];
        $selectedOutputs = $this->selectOutputsForLang($outputs, $lang, $graph->defaultLang);

        $payloads = [];
        foreach ($selectedOutputs as $output) {
            if (!$output instanceof TerminalOutput) {
                continue;
            }

            $payloads[] = [
                'type' => $output->type,
                'url' => $output->url,
                'label' => $output->label,
                'open_behavior' => $output->openBehavior,
                'lang' => $output->lang,
                'content' => $output->content,
            ];
        }

        return $payloads;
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

    /**
     * @param TerminalOutput[] $outputs
     * @return TerminalOutput[]
     */
    private function selectOutputsForLang(array $outputs, string $lang, ?string $defaultLang): array
    {
        $localized = [];

        foreach ($outputs as $output) {
            if ($output instanceof TerminalOutput && $output->lang !== null) {
                $localized[$output->lang] = true;
            }
        }

        $resolved = $this->resolveLang($localized, $lang, $defaultLang);

        // Language-neutral outputs are independent of the localized group.
        // Keep declaration order, including interleaved neutral outputs.
        return array_values(array_filter(
            $outputs,
            static fn ($output): bool => $output instanceof TerminalOutput
                && ($output->lang === null || $output->lang === $resolved),
        ));
    }

}
