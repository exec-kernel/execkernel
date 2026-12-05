<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\Rules\ContextValueRule;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidRuleFormatException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';

final class ContextValueRuleTest extends TestCase
{
    /**
     * @dataProvider provideOperatorCases
     */
    public function testOperatorsMatchAndMismatch(
        string $operator,
        mixed $currentValue,
        mixed $comparisonValue,
        bool $expectedAllowed,
    ): void {
        $rule = new ContextValueRule();
        $state = $this->buildState(new Context(['value' => $currentValue]));

        $result = $rule->evaluate(
            ['key' => 'value', 'operator' => $operator, 'value' => $comparisonValue],
            $this->buildEdge(),
            $state,
        );

        self::assertSame($expectedAllowed, $result->allowed);

        if ($expectedAllowed) {
            self::assertNull($result->rule);
            return;
        }

        self::assertSame('context_value', $result->rule);
        self::assertSame('context_value_failed', $result->reason);
        self::assertSame('EK-RULE-003', $result->ekCode);
    }

    public function testBlocksWhenContextKeyMissing(): void
    {
        $rule = new ContextValueRule();
        $state = $this->buildState(new Context());

        $result = $rule->evaluate(
            ['key' => 'value', 'operator' => '==', 'value' => 'x'],
            $this->buildEdge(),
            $state,
        );

        self::assertFalse($result->allowed);
        self::assertSame('EK-SESSION-003', $result->ekCode);
        self::assertSame(['key' => 'value', 'operator' => '==', 'value' => 'x', 'actual' => null, 'has_key' => false], $result->context);
    }

    public function testThrowsWhenOperatorInvalid(): void
    {
        $rule = new ContextValueRule();
        $state = $this->buildState(new Context(['value' => 10]));

        $this->expectException(InvalidRuleFormatException::class);

        $rule->evaluate(
            ['key' => 'value', 'operator' => '???', 'value' => 10],
            $this->buildEdge(),
            $state,
        );
    }

    /**
     * @return array<string, array{string, mixed, mixed, bool}>
     */
    public static function provideOperatorCases(): array
    {
        return [
            'equals match' => ['==', 10, 10, true],
            'equals mismatch' => ['==', 10, 11, false],
            'not equals match' => ['!=', 10, 11, true],
            'not equals mismatch' => ['!=', 10, 10, false],
            'less than match' => ['<', 10, 11, true],
            'less than mismatch' => ['<', 10, 9, false],
            'greater than match' => ['>', 10, 9, true],
            'greater than mismatch' => ['>', 10, 10, false],
            'less than or equal match' => ['<=', 10, 10, true],
            'less than or equal mismatch' => ['<=', 10, 9, false],
            'greater than or equal match' => ['>=', 10, 10, true],
            'greater than or equal mismatch' => ['>=', 10, 11, false],
            'in match' => ['in', 'red', ['red', 'blue'], true],
            'in mismatch' => ['in', 'red', ['blue'], false],
            'not in match' => ['not_in', 'red', ['blue'], true],
            'not in mismatch' => ['not_in', 'red', ['red'], false],
        ];
    }

    private function buildState(Context $context): SessionState
    {
        $timestamp = 1_700_000_000;

        return new SessionState('1', 1, $context, new History(), $timestamp, $timestamp, $timestamp, flowId: 1);
    }

    private function buildEdge(): Edge
    {
        return new Edge(10, 1, 2);
    }
}
