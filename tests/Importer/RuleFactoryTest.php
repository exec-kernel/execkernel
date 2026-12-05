<?php

declare(strict_types=1);

use ExecKernel\Infrastructure\Importer\Factory\RuleFactory;
use ExecKernel\Exception\ImporterMalformedSchemaException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';

final class RuleFactoryTest extends TestCase
{
    public function testCustomRuleTypeNormalizesToCustomRule(): void
    {
        $factory = new RuleFactory();
        $condition = $factory->create([
            'type' => 'custom',
            'handler' => 'custom_handler',
        ]);

        self::assertSame('custom_rule', $condition->rule);
        self::assertSame(['handler' => 'custom_handler'], $condition->params);
    }

    public function testRuleVersionIsStoredWhenProvided(): void
    {
        $factory = new RuleFactory();
        $condition = $factory->create([
            'type' => 'context_value',
            'key' => 'age',
            'operator' => '>=',
            'value' => 18,
            'version' => '1.0.0',
        ]);

        self::assertSame('1.0.0', $condition->version);
    }

    public function testRuleDotVersionIsStoredWhenProvided(): void
    {
        $factory = new RuleFactory();
        $condition = $factory->create([
            'type' => 'context_value',
            'key' => 'age',
            'operator' => '>=',
            'value' => 18,
            'rule.version' => '1.2.3',
        ]);

        self::assertSame('1.2.3', $condition->version);
    }

    public function testRuleVersionRejectsInvalidSemver(): void
    {
        $factory = new RuleFactory();

        $this->expectException(ImporterMalformedSchemaException::class);

        $factory->create([
            'type' => 'context_value',
            'key' => 'age',
            'operator' => '>=',
            'value' => 18,
            'version' => '1.0',
        ]);
    }
}
