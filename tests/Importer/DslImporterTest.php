<?php

declare(strict_types=1);

use ExecKernel\Infrastructure\Importer\MermaidImporter;
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';
require_once __DIR__ . '/ImporterTestHelper.php';

final class DslImporterTest extends TestCase
{
    public function testGeneratesDslUsingMermaidMapping(): void
    {
        $importer = new MermaidImporter(engineVersion: '1.0.0', generateDsl: true);
        $result = $importer->import(ImporterTestHelper::sampleMermaidDiagram());

        $dsl = $result['dsl'] ?? '';
        self::assertIsString($dsl);
        self::assertStringContainsString('flow onboarding_v1 {', $dsl);
        self::assertStringContainsString('node 1 root', $dsl);
        self::assertStringContainsString('edge 1: 1 -> 2', $dsl);
        self::assertStringContainsString('terminals {', $dsl);
    }

    public function testDslTimeBlockCompilesIntoConditions(): void
    {
        $dsl = <<<'DSL'
flow demo {
  nodes { node 1 root { meta es { title "Inicio" } } node 2 terminal { meta es { title "Fin" } } }
  edges {
    edge 1: 1 -> 2 {
      when time {
        between 2025-01-01 and 2025-03-10
        hours 08:00-14:00
        weekdays mon,fri
        session.age 5-50
      }
    }
  }
  terminals { terminal 2 { output redirect { value "https://example.com" label "Finalizar" } } }
}
DSL;

        $graph = (new SchemaImporter())->importDsl($dsl);

        $conditions = $graph->conditionsByEdge[1] ?? [];
        self::assertNotEmpty($conditions);
        self::assertSame('time_window', $conditions[0]->rule);
        self::assertSame(['monday', 'friday'], $conditions[0]->params['weekdays']);
        self::assertSame(5, $conditions[0]->params['min_session_age']);
        self::assertSame('08:00', $conditions[0]->params['start_time']);
    }

    public function testOnlyTodayIsExpandedUsingConfiguredTimezone(): void
    {
        $dsl = <<<'DSL'
flow demo {
  nodes { node 1 root { meta es { title "Inicio" } } node 2 terminal { meta es { title "Fin" } } }
  edges {
    edge 1: 1 -> 2 {
      when time {
        only.today
      }
    }
  }
  terminals { terminal 2 { output redirect { value "https://example.com" label "Finalizar" } } }
}
DSL;

        $timezone = 'America/Los_Angeles';
        $now = new \DateTimeImmutable('2025-06-01 02:00:00', new \DateTimeZone('UTC'));

        $graph = (new SchemaImporter(clock: $now, timezoneId: $timezone))->importDsl($dsl);

        $conditions = $graph->conditionsByEdge[1] ?? [];
        self::assertCount(1, $conditions);

        $condition = $conditions[0];
        self::assertSame('time_window', $condition->rule);
        self::assertSame('2025-05-31', $condition->params['start_date']);
        self::assertSame('2025-05-31', $condition->params['end_date']);
    }
}
