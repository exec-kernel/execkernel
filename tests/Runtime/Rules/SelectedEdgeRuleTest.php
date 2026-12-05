<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\Rules\SelectedEdgeRule;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidRuleFormatException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';

final class SelectedEdgeRuleTest extends TestCase
{
    public function testAllowsWhenEdgeWasUsedByDefault(): void
    {
        $rule = new SelectedEdgeRule();
        $state = $this->buildState(new Context(), new History([8], []));

        $result = $rule->evaluate(['edge_id' => 8], $this->buildEdge(), $state);

        self::assertTrue($result->allowed);
    }

    public function testBlocksWhenEdgeWasNotUsed(): void
    {
        $rule = new SelectedEdgeRule();
        $state = $this->buildState(new Context(), new History());

        $result = $rule->evaluate(['edge_id' => 8], $this->buildEdge(), $state);

        self::assertFalse($result->allowed);
        self::assertSame('selected_edge', $result->rule);
        self::assertSame('selected_edge_failed', $result->reason);
        self::assertSame(['edge_id' => 8, 'must_be_used' => true], $result->context);
    }

    public function testAllowsWhenMustNotBeUsed(): void
    {
        $rule = new SelectedEdgeRule();
        $state = $this->buildState(new Context(), new History());

        $result = $rule->evaluate(['edge_id' => 8, 'must_be_used' => false], $this->buildEdge(), $state);

        self::assertTrue($result->allowed);
    }

    public function testBlocksWhenMustNotBeUsedButWasUsed(): void
    {
        $rule = new SelectedEdgeRule();
        $state = $this->buildState(new Context(), new History([8], []));

        $result = $rule->evaluate(['edge_id' => 8, 'must_be_used' => false], $this->buildEdge(), $state);

        self::assertFalse($result->allowed);
        self::assertSame('selected_edge', $result->rule);
    }

    public function testThrowsWhenEdgeIdMissing(): void
    {
        $rule = new SelectedEdgeRule();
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
