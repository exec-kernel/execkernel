<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Condition;
use ExecKernel\Exception\InvalidRuleFormatException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class ConditionTest extends TestCase
{
    public function testConditionConstruction(): void
    {
        $condition = new Condition('context_value', ['key' => 'age', 'operator' => '>=', 'value' => 18]);

        self::assertSame('context_value', $condition->rule);
        self::assertSame(['key' => 'age', 'operator' => '>=', 'value' => 18], $condition->params);
        self::assertNull($condition->version);
    }

    public function testConditionAcceptsVersion(): void
    {
        $condition = new Condition('context_value', ['key' => 'age'], '1.2.3');

        self::assertSame('1.2.3', $condition->version);
        self::assertSame(
            [
                'rule' => 'context_value',
                'params' => ['key' => 'age'],
                'version' => '1.2.3',
            ],
            $condition->toArray()
        );
    }

    public function testEmptyConditionTypeThrows(): void
    {
        $this->expectException(InvalidRuleFormatException::class);

        new Condition('', ['key' => 'age']);
    }
}
