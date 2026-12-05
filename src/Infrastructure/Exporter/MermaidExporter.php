<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Exporter;

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Mermaid\MermaidDocument;
use InvalidArgumentException;

/** Mermaid is a visual projection; FlowDSL remains the authoritative lossless format. */
final class MermaidExporter
{
    public function export(
        Graph $graph,
        string $mode = 'visual',
        ?string $lang = null,
        string $orientation = 'TD',
        bool $includeWebhooks = false,
    ): string {
        if (!in_array($mode, ['visual', 'rich'], true)) {
            throw new InvalidArgumentException('Mermaid mode must be visual or rich.');
        }
        if (!in_array($orientation, ['TD', 'LR'], true)) {
            throw new InvalidArgumentException('Mermaid orientation must be TD or LR.');
        }

        $projection = $this->project($graph, $lang, $orientation);
        if ($mode === 'visual') {
            return $projection;
        }

        // Rich exports are lossless. Never silently strip adapter configuration,
        // and never copy webhook credentials to diagrams without explicit opt-in.
        if (!$includeWebhooks && ($graph->graphWebhooks !== []
            || $graph->webhooksByNode !== [] || $graph->webhooksByEdge !== [])) {
            throw new InvalidArgumentException('Rich Mermaid export contains webhook configuration; explicit includeWebhooks is required.');
        }

        return MermaidDocument::encode($projection, (new FlowDslExporter())->export($graph), $lang);
    }

    /** Stable identifiers, independent of ordering and Mermaid-reserved words. */
    public static function nodeKey(int $id): string
    {
        return $id < 0 ? 'n_neg' . substr((string) $id, 1) : 'n' . $id;
    }

    private function project(Graph $graph, ?string $lang, string $orientation): string
    {
        $lines = ['flowchart ' . $orientation];
        foreach ($graph->nodesById as $id => $node) {
            $metadata = $this->select($graph->metadataByNode[$id] ?? [], $lang, $graph->defaultLang);
            $title = $metadata?->title ?? 'Node';
            $role = $id === $graph->rootNodeId ? 'ROOT · ' : ($node->isTerminal ? 'TERMINAL · ' : '');
            $label = '"' . $this->safeText($role . $id . ' · ' . $title) . '"';
            $shape = $node->isTerminal ? '((' . $label . '))'
                : ($id === $graph->rootNodeId ? '([' . $label . '])' : '[' . $label . ']');
            $lines[] = '  ' . self::nodeKey($id) . $shape;
        }
        foreach ($graph->edgesById as $id => $edge) {
            $entry = $this->select($graph->labelsByEdge[$id] ?? [], $lang, $graph->defaultLang);
            $label = 'E' . $id . ($entry === null ? '' : ' · ' . $entry->text);
            $count = count($graph->conditionsByEdge[$id] ?? []);
            if ($count > 0) {
                $label .= ' [' . $count . ($count === 1 ? ' rule]' : ' rules]');
            }
            $lines[] = sprintf('  %s -->|"%s"| %s', self::nodeKey($edge->fromNode), $this->safeText($label), self::nodeKey($edge->toNode));
        }
        return implode("\n", $lines) . "\n";
    }

    private function select(array $entries, ?string $lang, ?string $defaultLang): ?object
    {
        foreach ([$lang, $defaultLang] as $candidate) {
            if ($candidate !== null && isset($entries[$candidate])) {
                return $entries[$candidate];
            }
        }
        return $entries === [] ? null : reset($entries);
    }

    /**
     * Labels are an inert, deliberately simplified display of the source.
     * Avoid HTML, Markdown strings, raw syntax, directives and line breaks.
     * The original text is preserved only in the rich FlowDSL annotation.
     */
    private function safeText(string $text): string
    {
        $text = preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $text);
        if ($text === null) {
            throw new InvalidArgumentException('Mermaid label is not valid UTF-8.');
        }
        return strtr($text, [
            '"' => '”', "'" => '’', '<' => '‹', '>' => '›', '&' => '＆',
            '|' => '¦', '#' => '＃', '%' => '％', chr(96) => 'ˋ', "\\" => '⧵',
            '[' => '［', ']' => '］', '(' => '（', ')' => '）',
            '{' => '｛', '}' => '｝', ';' => '；',
        ]);
    }
}
