<?php

declare(strict_types=1);

use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Infrastructure\Validation\RawGraphData;
use ExecKernel\Infrastructure\Validation\Rules\EdgeValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\NodeValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\SemanticValidationRule;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class GraphValidationRulesTest extends TestCase
{
    public function testTerminalNodeWithOutgoingEdgesFails(): void
    {
        $data = $this->buildData(
            nodes: [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            edges: [
                ['id' => 10, 'from' => 1, 'to' => 2],
                ['id' => 11, 'from' => 2, 'to' => 1],
            ],
        );

        $rule = new NodeValidationRule();

        try {
            $rule->validate($data);
            self::fail('Expected terminal node validation failure.');
        } catch (GraphValidationException $exception) {
            self::assertSame('EK-GRAPH-021', $exception->ekCode);
        }
    }

    public function testEdgeRuleDetectsDuplicateConnections(): void
    {
        $data = $this->buildData(
            nodes: [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => false],
            ],
            edges: [
                ['id' => 10, 'from' => 1, 'to' => 2],
                ['id' => 11, 'from' => 1, 'to' => 2],
            ],
        );

        $rule = new EdgeValidationRule();

        try {
            $rule->validate($data);
            self::fail('Expected duplicate edge validation failure.');
        } catch (GraphValidationException $exception) {
            self::assertSame('EK-GRAPH-032', $exception->ekCode);
        }
    }

    public function testSemanticRuleDetectsIrreversibleCycle(): void
    {
        $data = $this->buildData(
            nodes: [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => false],
                ['id' => 3, 'is_terminal' => false],
            ],
            edges: [
                ['id' => 10, 'from' => 1, 'to' => 2],
                ['id' => 11, 'from' => 2, 'to' => 1],
                ['id' => 12, 'from' => 3, 'to' => 1],
            ],
            rootNodeId: 3,
        );

        $rule = new SemanticValidationRule();

        try {
            $rule->validate($data);
            self::fail('Expected irreversible cycle validation failure.');
        } catch (GraphValidationException $exception) {
            self::assertSame('EK-GRAPH-051', $exception->ekCode);
        }
    }

    private function buildData(array $nodes, array $edges, int $rootNodeId = 1): RawGraphData
    {
        return new RawGraphData(
            rootNodeId: $rootNodeId,
            graphCode: 'graph-code',
            nodes: $nodes,
            edges: $edges,
            labels: [],
            metadata: [],
            outputs: [],
            conditions: [],
            graphVersion: '1.0.0',
            dslVersion: '1.0',
            defaultLang: 'es',
            allowedLangs: ['es'],
        );
    }
}
