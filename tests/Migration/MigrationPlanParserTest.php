<?php

declare(strict_types=1);

use ExecKernel\Infrastructure\Migration\MigrationPlanParser;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';

final class MigrationPlanParserTest extends TestCase
{
    public function testParseJsonPlan(): void
    {
        $payload = json_encode([
            'version' => '1.0.0-mig.020',
            'author' => 'raul.piera',
            'description' => 'Migración JSON',
            'actions' => [
                ['type' => 'ADD_NODE', 'nodeId' => 3, 'metadata' => ['title' => ['es' => 'FAQ']]],
            ],
        ], JSON_THROW_ON_ERROR);

        $parser = new MigrationPlanParser();
        $plan = $parser->parseString($payload, 'json');

        self::assertSame('1.0.0-mig.020', $plan->version);
        self::assertSame('raul.piera', $plan->author);
        self::assertSame('Migración JSON', $plan->description);
        self::assertCount(1, $plan->actions);
    }

    public function testParseYamlPlan(): void
    {
        $payload = <<<YAML
version: "1.0.0-mig.021"
author: "raul.piera"
description: "Migración YAML"
actions:
  - type: ADD_EDGE
    edgeId: 11
    from: 1
    to: 2
YAML;

        $parser = new MigrationPlanParser();
        $plan = $parser->parseString($payload, 'yaml');

        self::assertSame('1.0.0-mig.021', $plan->version);
        self::assertSame('raul.piera', $plan->author);
        self::assertSame('Migración YAML', $plan->description);
        self::assertCount(1, $plan->actions);
        self::assertSame('ADD_EDGE', $plan->actions[0]['type']);
    }

    public function testInvalidPayloadThrowsException(): void
    {
        $payload = json_encode([
            'author' => 'raul.piera',
            'actions' => ['invalid'],
        ], JSON_THROW_ON_ERROR);

        $parser = new MigrationPlanParser();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('version');

        $parser->parseString($payload, 'json');
    }
}
