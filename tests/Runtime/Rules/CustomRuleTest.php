<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\Rules\CustomRule;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ConditionEvaluationException;
use ExecKernel\Exception\InvalidRuleFormatException;
use ExecKernel\Infrastructure\Sandbox\PHPDisabledFunctionsDriver;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';

final class CustomRuleTest extends TestCase
{
    public function testAllowsWhenHandlerReturnsTrue(): void
    {
        $rule = new CustomRule([
            'is_even' => 'return (($args["value"] ?? 1) % 2) === 0;',
        ], new PHPDisabledFunctionsDriver());

        $result = $rule->evaluate(
            ['handler' => 'is_even', 'args' => ['value' => 2]],
            $this->buildEdge(),
            $this->buildState(),
        );

        self::assertTrue($result->allowed);
    }

    public function testBlocksWhenHandlerReturnsFalse(): void
    {
        $rule = new CustomRule([
            'is_even' => 'return (($args["value"] ?? 1) % 2) === 0;',
        ], new PHPDisabledFunctionsDriver());

        $result = $rule->evaluate(
            ['handler' => 'is_even', 'args' => ['value' => 3]],
            $this->buildEdge(),
            $this->buildState(),
        );

        self::assertFalse($result->allowed);
        self::assertSame('custom_rule', $result->rule);
        self::assertSame('custom_rule_failed', $result->reason);
        self::assertSame(['handler' => 'is_even', 'args' => ['value' => 3]], $result->context);
    }

    public function testThrowsWhenHandlerMissing(): void
    {
        $rule = new CustomRule([
            'noop' => 'return true;',
        ], new PHPDisabledFunctionsDriver());

        $this->expectException(InvalidRuleFormatException::class);

        $rule->evaluate([], $this->buildEdge(), $this->buildState());
    }

    public function testThrowsWhenHandlerNotRegistered(): void
    {
        $rule = new CustomRule([
            'noop' => 'return true;',
        ], new PHPDisabledFunctionsDriver());

        $this->expectException(ConditionEvaluationException::class);

        $rule->evaluate(['handler' => 'missing'], $this->buildEdge(), $this->buildState());
    }

    public function testThrowsWhenArgsNotArray(): void
    {
        $rule = new CustomRule([
            'noop' => 'return true;',
        ], new PHPDisabledFunctionsDriver());

        $this->expectException(InvalidRuleFormatException::class);

        $rule->evaluate(['handler' => 'noop', 'args' => 'invalid'], $this->buildEdge(), $this->buildState());
    }

    public function testConstructorRejectsInvalidRegistry(): void
    {
        $this->expectException(InvalidRuleFormatException::class);

        new CustomRule([
            '' => '',
        ]);
    }

    private function buildState(): SessionState
    {
        $timestamp = 1_700_000_000;

        return new SessionState('1', 1, new Context(), new History(), $timestamp, $timestamp, $timestamp, flowId: 1);
    }

    private function buildEdge(): Edge
    {
        return new Edge(10, 1, 2);
    }
}
