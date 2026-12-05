<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Importer\FlowDsl;

use ExecKernel\Domain\Graph\Graph;

/** Lossless graph representation in the same grammar consumed by FlowDslParser. */
final class FlowDslExporter
{
    public function export(Graph $graph): string
    {
        $lines = ['flow ' . $this->name($graph->graphCode) . ' {'];
        if ($graph->graphId !== null) {
            $lines[] = '  graph_id ' . $graph->graphId;
        }
        if ($graph->allowedLangs !== []) {
            $lines[] = '  lang ' . implode(', ', array_map(fn (string $lang): string => $this->name($lang), $graph->allowedLangs));
        }
        // Explicit null avoids changing the default when a language list exists.
        $lines[] = '  default_lang ' . ($graph->defaultLang === null ? 'null' : $this->literal($graph->defaultLang));
        foreach (['version' => $graph->graphVersion, 'dsl_version' => $graph->dslVersion, 'schema_version' => $graph->schemaVersion] as $field => $value) {
            if ($value !== null) {
                $lines[] = '  ' . $field . ' ' . $this->literal($value);
            }
        }
        if ($graph->graphWebhooks !== []) {
            $lines[] = '  webhooks ' . $this->literal($graph->graphWebhooks);
        }

        $lines[] = '  nodes {';
        foreach ($graph->nodesById as $id => $node) {
            $flags = $id === $graph->rootNodeId ? ' root' : '';
            $flags .= $node->isTerminal ? ' terminal' : '';
            $lines[] = '    node ' . $id . $flags . ' {';
            foreach ($graph->metadataByNode[$id] ?? [] as $lang => $metadata) {
                $lines[] = '      meta ' . $this->name($lang) . ' {';
                $lines[] = '        id ' . $metadata->id;
                $lines[] = '        title ' . $this->literal($metadata->title);
                $this->optionalFields($lines, [
                    'subtitle'=>$metadata->subtitle, 'description'=>$metadata->description, 'extras'=>$metadata->extras,
                ], '        ');
                $lines[] = '      }';
            }
            if (($graph->webhooksByNode[$id] ?? []) !== []) {
                $lines[] = '      webhooks ' . $this->literal($graph->webhooksByNode[$id]);
            }
            $lines[] = '    }';
        }
        $lines[] = '  }';

        $lines[] = '  edges {';
        foreach ($graph->edgesById as $id => $edge) {
            $lines[] = sprintf('    edge %d: %d -> %d {', $id, $edge->fromNode, $edge->toNode);
            foreach ($graph->labelsByEdge[$id] ?? [] as $lang => $label) {
                $line = '      label ' . $this->name($lang) . ' ' . $this->literal($label->text);
                if ($label->description !== null || $label->extras !== null) {
                    $lines[] = $line . ' {';
                    $this->optionalFields($lines, ['description'=>$label->description,'extras'=>$label->extras], '        ');
                    $lines[] = '      }';
                } else {
                    $lines[] = $line;
                }
            }
            foreach ($graph->conditionsByEdge[$id] ?? [] as $condition) {
                $lines[] = '      when condition ' . $this->name($condition->rule) . ' {';
                $lines[] = '        params ' . $this->literal($condition->params);
                $this->optionalFields($lines, ['version'=>$condition->version], '        ');
                $lines[] = '      }';
            }
            if (($graph->webhooksByEdge[$id] ?? []) !== []) {
                $lines[] = '      webhooks ' . $this->literal($graph->webhooksByEdge[$id]);
            }
            $lines[] = '    }';
        }
        $lines[] = '  }';

        $lines[] = '  terminals {';
        foreach ($graph->nodesById as $id => $node) {
            if (!$node->isTerminal) {
                continue;
            }
            $lines[] = '    terminal ' . $id . ' {';
            foreach ($graph->outputsByNode[$id] ?? [] as $output) {
                $lines[] = '      output ' . $this->name($output->type) . ' {';
                if ($output->lang !== null) {
                    $lines[] = '        lang ' . $this->name($output->lang);
                }
                $this->optionalFields($lines, [
                    'url'=>$output->url, 'content'=>$output->content,
                    'label'=>$output->label, 'open_behavior'=>$output->openBehavior,
                ], '        ');
                $lines[] = '      }';
            }
            $lines[] = '    }';
        }
        $lines[] = '  }';
        $lines[] = '}';

        return implode("\n", $lines) . "\n";
    }

    private function optionalFields(array &$lines, array $fields, string $indent): void
    {
        foreach ($fields as $name => $value) {
            if ($value !== null) {
                $lines[] = $indent . $name . ' ' . $this->literal($value);
            }
        }
    }

    private function name(string $value): string
    {
        return preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]*$/D', $value) === 1 ? $value : $this->literal($value);
    }

    private function literal(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
