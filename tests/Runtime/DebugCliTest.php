<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Tests\Fixtures\Benchmarks\GraphFixtures;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../Fixtures/Benchmarks/GraphFixtures.php';

final class DebugCliTest extends TestCase
{
    public function testDebugConditionCommandOutputsAllowedResult(): void
    {
        $graph = GraphFixtures::graphWithConditions();
        $graphPath = $this->writeJsonFixture($this->graphToPayload($graph));

        $timestamp = 1700000000;
        $state = new SessionState(
            $graph->graphCode,
            1,
            new Context(['age' => 30]),
            new History([], [1]),
            $timestamp,
            $timestamp,
            $timestamp,
            flowId: $graph->graphId,
        );
        $statePath = $this->writeJsonFixture($state->toArray());

        [$exitCode, $output] = $this->runCommand(sprintf(
            '%s %s condition --graph=%s --state=%s --edge=1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/../../bin/ek-debug'),
            escapeshellarg($graphPath),
            escapeshellarg($statePath),
        ));

        @unlink($graphPath);
        @unlink($statePath);

        $decoded = json_decode($output, true);

        self::assertSame(0, $exitCode, $output);
        self::assertIsArray($decoded);
        self::assertTrue($decoded['allowed']);
        self::assertSame(1, $decoded['edge_id']);
    }

    public function testValidateGraphCommandReturnsOk(): void
    {
        $graph = GraphFixtures::graphWithConditions();
        $graphPath = $this->writeJsonFixture($this->graphToPayload($graph));

        [$exitCode, $output] = $this->runCommand(sprintf(
            '%s %s %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/../../bin/ek-validate-graph'),
            escapeshellarg($graphPath),
        ));

        @unlink($graphPath);

        $decoded = json_decode($output, true);

        self::assertSame(0, $exitCode, $output);
        self::assertIsArray($decoded);
        self::assertSame('ok', $decoded['status']);
        self::assertSame($graph->graphCode, $decoded['graph_code']);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeJsonFixture(array $payload): string
    {
        $path = tempnam(sys_get_temp_dir(), 'execkernel_fixture_');
        if ($path === false) {
            throw new RuntimeException('Unable to create temporary fixture file.');
        }

        file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $path;
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function runCommand(string $command): array
    {
        $output = [];
        $exitCode = 0;
        exec($command, $output, $exitCode);

        return [$exitCode, implode("\n", $output)];
    }

    /**
     * @return array<string, mixed>
     */
    private function graphToPayload(Graph $graph): array
    {
        $nodes = [];
        foreach ($graph->nodesById as $node) {
            $nodes[] = [
                'id' => $node->id,
                'is_terminal' => $node->isTerminal,
            ];
        }

        $edges = [];
        foreach ($graph->edgesById as $edge) {
            $edges[] = [
                'id' => $edge->id,
                'from' => $edge->fromNode,
                'to' => $edge->toNode,
            ];
        }

        $labels = [];
        foreach ($graph->labelsByEdge as $edgeId => $labelSet) {
            foreach ($labelSet as $label) {
                $labels[] = [
                    'edge_id' => $edgeId,
                    'lang' => $label->lang,
                    'text' => $label->text,
                ];
            }
        }

        $metadata = [];
        foreach ($graph->metadataByNode as $nodeMetadata) {
            foreach ($nodeMetadata as $entry) {
                $metadata[] = [
                    'id' => $entry->id,
                    'node_id' => $entry->nodeId,
                    'lang' => $entry->lang,
                    'title' => $entry->title,
                    'subtitle' => $entry->subtitle,
                    'description' => $entry->description,
                    'extras' => $entry->extras,
                ];
            }
        }

        $outputs = [];
        foreach ($graph->outputsByNode as $nodeId => $nodeOutputs) {
            foreach ($nodeOutputs as $output) {
                $outputs[] = [
                    'node_id' => $nodeId,
                    'type' => $output->type,
                    'url' => $output->url,
                    'label' => $output->label,
                    'open_behavior' => $output->openBehavior,
                    'lang' => $output->lang,
                    'content' => $output->content,
                ];
            }
        }

        $conditions = [];
        foreach ($graph->conditionsByEdge as $edgeId => $edgeConditions) {
            foreach ($edgeConditions as $condition) {
                $conditionPayload = $condition->toArray();
                $conditionPayload['edge_id'] = $edgeId;
                $conditions[] = $conditionPayload;
            }
        }

        return [
            'graph_id' => $graph->graphId,
            'graph_code' => $graph->graphCode,
            'root_node_id' => $graph->rootNodeId,
            'nodes' => $nodes,
            'edges' => $edges,
            'labels' => $labels,
            'metadata' => $metadata,
            'outputs' => $outputs,
            'conditions' => $conditions,
            'default_lang' => $graph->defaultLang,
            'allowed_langs' => $graph->allowedLangs,
        ];
    }
}
