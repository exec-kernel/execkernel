<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\{Graph, Node, Edge, EdgeLabel, Metadata, TerminalOutput, Condition};
use ExecKernel\Domain\Session\{Context, ContextValidationPolicy, History, SessionState};
use ExecKernel\Exception\{GraphValidationException, EmptyGraphException, NonTerminalOutputException, InvalidSessionStateException, InvalidRuleFormatException};
use PHPUnit\Framework\TestCase;

final class DomainInvariantRegressionTest extends TestCase
{
    private function graph(array $overrides): Graph
    {
        return new Graph(...array_replace([
            'graphCode' => 'audit',
            'rootNodeId' => 1,
            'nodesById' => [new Node(1), new Node(2, true)],
            'edgesFrom' => [1 => [new Edge(10, 1, 2)]],
        ], $overrides));
    }

    public function testEmptyGraphRejected(): void
    {
        $this->expectException(EmptyGraphException::class);
        $this->graph(['nodesById' => [], 'edgesFrom' => []]);
    }

    public function testActualEdgeOriginMustMatchIndex(): void
    {
        $this->expectException(GraphValidationException::class);
        $this->graph(['edgesFrom' => [1 => [new Edge(10, 999, 2)]]]);
    }

    public function testLabelMustMatchEdgeIndex(): void
    {
        $this->expectException(GraphValidationException::class);
        $this->graph(['labelsByEdge' => [10 => ['es' => new EdgeLabel(99, 'es', 'Otro')]]]);
    }

    public function testLabelMustMatchLanguageIndex(): void
    {
        $this->expectException(GraphValidationException::class);
        $this->graph(['labelsByEdge' => [10 => ['es' => new EdgeLabel(10, 'en', 'Other')]]]);
    }

    public function testMetadataMustMatchNodeIndex(): void
    {
        $this->expectException(GraphValidationException::class);
        $this->graph(['metadataByNode' => [1 => ['es' => new Metadata(7, 999, 'es', 'Other')]]]);
    }

    public function testMetadataMustMatchLanguageIndex(): void
    {
        $this->expectException(GraphValidationException::class);
        $this->graph(['metadataByNode' => [1 => ['es' => new Metadata(7, 1, 'en', 'Other')]]]);
    }

    public function testOutputMustMatchNodeIndex(): void
    {
        $this->expectException(GraphValidationException::class);
        $this->graph(['outputsByNode' => [2 => [new TerminalOutput(999, 'content', content: 'End')]]]);
    }

    public function testNonTerminalCannotOwnOutput(): void
    {
        $this->expectException(NonTerminalOutputException::class);
        $this->graph(['outputsByNode' => [1 => [new TerminalOutput(1, 'content', content: 'End')]]]);
    }

    public function testScalarInsteadOfEdgeGroupRejected(): void
    {
        $this->expectException(GraphValidationException::class);
        $this->graph(['edgesFrom' => [1 => 'invalid']]);
    }

    public function testHistoryConstructorRejectsNonIntegerEdges(): void
    {
        $this->expectException(InvalidSessionStateException::class);
        new History(['10'], [1]);
    }

    public function testHistoryConstructorRejectsNonIntegerNodes(): void
    {
        $this->expectException(InvalidSessionStateException::class);
        new History([10], [false]);
    }

    public function testHistoryDetachesInputAndExportedReferences(): void
    {
        $edge = 10;
        $history = new History([&$edge], [1]);
        $before = $history->toArray();
        $edge = 20;
        $copy = $history->edges();
        $copy[0] = 30;
        self::assertSame($before, $history->toArray());
        self::assertTrue($history->hasEdge(10));
    }

    public function testContextDetachesNestedReferences(): void
    {
        $age = 18;
        $context = new Context(['person' => ['age' => &$age]], new ContextValidationPolicy(allowArrays: true));
        $before = $context->all();
        $age = 21;
        $copy = $context->all();
        $copy['person']['age'] = 25;
        self::assertSame(['person' => ['age' => 18]], $before);
        self::assertSame(['person' => ['age' => 18]], $context->all());
    }

    public function testSessionCannotBeConstructedWithReversedTimestamps(): void
    {
        $this->expectException(InvalidSessionStateException::class);
        new SessionState('1', 1, new Context(), new History(), 100, 90, 100, flowId: 1);
    }

    public function testConditionSnapshotsNestedReferences(): void
    {
        $age = 18;
        $condition = new Condition('context_value', ['args' => ['age' => &$age]]);
        $age = 21;
        self::assertSame(['args' => ['age' => 18]], $condition->params);
    }

    public function testConditionRejectsMutableObjectsAndRecursiveArrays(): void
    {
        $cycle = [];
        $cycle['self'] = &$cycle;
        foreach ([['object' => new stdClass()], $cycle] as $params) {
            try {
                new Condition('custom_rule', $params);
                self::fail('Expected declarative data validation.');
            } catch (InvalidRuleFormatException $exception) {
                self::assertSame('EK-RULE-002', $exception->ekCode);
            }
        }
    }

    public function testLabelAndMetadataSnapshotExtras(): void
    {
        $hint = 'before';
        $label = new EdgeLabel(10, 'es', 'Next', extras: ['hint' => &$hint]);
        $metadata = new Metadata(1, 1, 'es', 'Node', extras: ['hint' => &$hint]);
        $hint = 'after';
        self::assertSame(['hint' => 'before'], $label->extras);
        self::assertSame(['hint' => 'before'], $metadata->extras);
    }

    public function testGraphSnapshotsLanguageAndWebhookConfiguration(): void
    {
        $lang = 'es';
        $event = 'node.enter';
        $graph = $this->graph([
            'allowedLangs' => [&$lang],
            'graphWebhooks' => [['url' => 'https://example.test', 'events' => [&$event]]],
        ]);
        $lang = 'en';
        $event = 'node.exit';
        self::assertSame(['es'], $graph->allowedLangs);
        self::assertSame(['node.enter'], $graph->graphWebhooks[0]['events']);
    }

    public function testContextPolicySnapshotsWhitelist(): void
    {
        $key = 'age';
        $policy = new ContextValidationPolicy(keyWhitelist: [&$key]);
        $key = 'other';
        self::assertTrue($policy->isKeyAllowed('age'));
        self::assertFalse($policy->isKeyAllowed('other'));
    }

    public function testAllMalformedNestedIndexGroupsFailWithDomainException(): void
    {
        foreach ([
            ['labelsByEdge' => [10 => false]],
            ['metadataByNode' => [1 => null]],
            ['outputsByNode' => [2 => 1]],
            ['conditionsByEdge' => [10 => 'invalid']],
            ['webhooksByNode' => [1 => 1]],
            ['webhooksByEdge' => [10 => null]],
        ] as $overrides) {
            try {
                $this->graph($overrides);
                self::fail('Expected malformed index rejection.');
            } catch (GraphValidationException $exception) {
                self::assertSame('EK-VALID-001', $exception->ekCode);
            }
        }
    }
}
