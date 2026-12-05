<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\Rules\VisitedNodeRule;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidRuleFormatException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';

final class VisitedNodeRuleTest extends TestCase
{
    public function testAllowsWhenVisitedByDefault(): void
    {
        $rule = new VisitedNodeRule();
        $state = $this->buildState(new Context(), new History([], [5]));

        $result = $rule->evaluate(['node_id' => 5], $this->buildEdge(), $state);

        self::assertTrue($result->allowed);
    }

    public function testBlocksWhenNotVisited(): void
    {
        $rule = new VisitedNodeRule();
        $state = $this->buildState(new Context(), new History());

        $result = $rule->evaluate(['node_id' => 5], $this->buildEdge(), $state);

        self::assertFalse($result->allowed);
        self::assertSame('visited_node', $result->rule);
        self::assertSame('visited_node_failed', $result->reason);
        self::assertSame(['node_id' => 5, 'must_be_visited' => true], $result->context);
    }

    public function testAllowsWhenMustNotBeVisited(): void
    {
        $rule = new VisitedNodeRule();
        $state = $this->buildState(new Context(), new History());

        $result = $rule->evaluate(['node_id' => 5, 'must_be_visited' => false], $this->buildEdge(), $state);

        self::assertTrue($result->allowed);
    }

    public function testBlocksWhenMustNotBeVisitedButWasVisited(): void
    {
        $rule = new VisitedNodeRule();
        $state = $this->buildState(new Context(), new History([], [5]));

        $result = $rule->evaluate(['node_id' => 5, 'must_be_visited' => false], $this->buildEdge(), $state);

        self::assertFalse($result->allowed);
        self::assertSame('visited_node', $result->rule);
    }

    public function testThrowsWhenNodeIdMissing(): void
    {
        $rule = new VisitedNodeRule();
        $state = $this->buildState(new Context(), new History());

        $this->expectException(InvalidRuleFormatException::class);

        $rule->evaluate([], $this->buildEdge(), $state);
    }

    private function buildState(Context $context, History $history): SessionState
    {
        $timestamp = 1_700_000_000;

        return new SessionState('1', 1, $context, $history, $timestamp, $timestamp, $timestamp, flowId: 1);
    }

    private function buildEdge(): Edge
    {
        return new Edge(10, 1, 2);
    }
}
