<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Exception\InvalidGraphStructureException;
use ExecKernel\Infrastructure\Loader\DslGraphLoader;
use ExecKernel\Observability\ArrayExecKernelLogger;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';
require_once __DIR__ . '/ImporterTestHelper.php';

final class DslGraphLoaderTest extends TestCase
{
    public function testLogsGraphLoadedWithContext(): void
    {
        $dsl = <<<'DSL'
flow demo {
  nodes { node 1 root { meta es { title "Inicio" } } node 2 terminal { meta es { title "Fin" } } }
  edges { edge 1: 1 -> 2 {} }
  terminals { terminal 2 { output redirect { value "https://example.com" label "Finalizar" } } }
}
DSL;

        $logger = new ArrayExecKernelLogger();
        $loader = new DslGraphLoader(logger: $logger);

        $graph = $loader->load($dsl);

        $entries = $logger->entries();
        $log = end($entries);

        self::assertIsArray($log);
        self::assertSame('debug', $log['level']);
        self::assertSame('Graph loaded', $log['message']);

        $context = $log['context'];

        self::assertSame(DslGraphLoader::class, $context['loader']);
        self::assertSame($graph->graphId, $context['flow_id']);
        self::assertSame($graph->graphCode, $context['graph_code']);
        self::assertSame(count($graph->nodesById), $context['nodes_count']);
        self::assertSame(count($graph->edgesById), $context['edges_count']);
        self::assertSame($this->expectedLanguages($graph->defaultLang, $graph->allowedLangs), $context['languages']);
    }

    public function testGraphInvalidEventEmittedForInvalidDslGraph(): void
    {
        $dsl = <<<'DSL'
flow demo {
  nodes { node 1 { meta es { title "Inicio" } } node 2 terminal { meta es { title "Fin" } } }
  edges { edge 1: 1 -> 2 {} edge 2: 2 -> 1 {} }
  terminals { terminal 2 { output redirect { value "https://example.com" label "Finalizar" } } }
}
DSL;

        $dispatcher = new FlowEventsDispatcher();
        $events = [];

        $dispatcher->on('graph_invalid', function (array $payload) use (&$events): void {
            $events[] = $payload;
        });

        $loader = new DslGraphLoader(dispatcher: $dispatcher);

        try {
            $loader->load($dsl);
        } catch (InvalidGraphStructureException) {
            // Expected invalid graph.
        }

        self::assertCount(1, $events);
        self::assertSame('demo', $events[0]['graph_code']);
        self::assertSame('EK-SEC-LOD-001', $events[0]['ek_code']);
        self::assertSame('El grafo no contiene un nodo raíz.', $events[0]['reason']);
    }

    public function testStrictCompatibilityRejectsIncompatibleGraphVersion(): void
    {
        $dsl = <<<'DSL'
flow demo {
  version 2.0.0
  dsl_version 1.0
  schema_version 1.0
  nodes { node 1 root { meta es { title "Inicio" } } node 2 terminal { meta es { title "Fin" } } }
  edges { edge 1: 1 -> 2 {} }
  terminals { terminal 2 { output redirect { value "https://example.com" label "Finalizar" } } }
}
DSL;

        $loader = new DslGraphLoader(
            engineVersion: '1.0.0',
            compatibilityMode: CompatibilityMode::STRICT,
        );

        $this->expectException(InvalidGraphStructureException::class);
        $this->expectExceptionMessage('Versión de grafo incompatible con el motor.');

        $loader->load($dsl);
    }

    /**
     * @param string[] $allowedLangs
     * @return string[]
     */
    private function expectedLanguages(?string $defaultLang, array $allowedLangs): array
    {
        $languages = [];

        if (is_string($defaultLang) && $defaultLang !== '') {
            $languages[] = $defaultLang;
        }

        foreach ($allowedLangs as $lang) {
            if (!is_string($lang) || $lang === '') {
                continue;
            }

            $languages[] = $lang;
        }

        return array_values(array_unique($languages));
    }
}
