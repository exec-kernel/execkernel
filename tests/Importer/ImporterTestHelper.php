<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;

final class ImporterTestHelper
{
    public static function sampleMermaidDiagram(): string
    {
        return <<<DIAGRAM
flowchart TD
  %% flow: onboarding_v1
  %% lang: es,en
  %% root: A
  %% terminal: C
  %% node_meta: A lang=en title="Welcome" description="Choose one"
  %% terminal_output: C type=url lang=es value="https://example.com/out" label="Finalizar"
  %% edge_cond: B->C when context_value canal == "web"

  A[¿Qué trámite necesitas?]
  B[Renovar permiso]
  C((Fin del trámite))

  A -->|Renovar| B
  B -->|Ir a web| C
DIAGRAM;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function loadGraphFromPayload(array $payload): Graph
    {
        return (new ArrayGraphLoader($payload))->load($payload['graph_id'] ?? 1);
    }
}
