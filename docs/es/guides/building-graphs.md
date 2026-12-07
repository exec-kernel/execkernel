---
title: "Construir grafos con PHP o FlowDSL"
description: "Dos alternativas a escribir JSON a mano."
---

Utilizando el proceso de entrega de [Tu primer grafo](../getting-started/first-graph.md), veamos dos alternativas a escribir JSON a mano. Si tu código construye procesos a partir de un catálogo o una configuración, puedes utilizar objetos PHP. Si se escriben a mano, FlowDSL mantiene cada paso junto a sus reglas.

## Objetos PHP

Guarda [build-delivery.php](https://docs.execkernel.org/examples/guides/build-delivery.php) junto a `vendor/`. Construye una versión reducida del grafo de entrega, únicamente en inglés; los dos terminales no tienen salidas de forma intencionada. Fíjate en cómo se indexa cada colección: las aristas por su nodo de origen, las etiquetas y condiciones por arista y los metadatos por nodo.

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Graph\{Condition, Edge, EdgeLabel, Graph, Metadata, Node};
use ExecKernel\Infrastructure\Exporter\GraphSchemaExporter;
use ExecKernel\Infrastructure\Importer\SchemaImporter;

$graph = new Graph(
    graphCode: 'delivery-php',
    nodesById: [
        1 => new Node(id: 1),
        2 => new Node(id: 2, isTerminal: true),
        3 => new Node(id: 3, isTerminal: true),
    ],
    rootNodeId: 1,
    edgesFrom: [
        1 => [
            new Edge(id: 10, fromNode: 1, toNode: 2),
            new Edge(id: 20, fromNode: 1, toNode: 3),
        ],
    ],
    labelsByEdge: [
        10 => ['en' => new EdgeLabel(10, 'en', 'Collect from store')],
        20 => ['en' => new EdgeLabel(20, 'en', 'Home delivery')],
    ],
    metadataByNode: [
        1 => ['en' => new Metadata(id: 1, nodeId: 1, lang: 'en', title: 'Delivery method')],
        2 => ['en' => new Metadata(id: 2, nodeId: 2, lang: 'en', title: 'Collection')],
        3 => ['en' => new Metadata(id: 3, nodeId: 3, lang: 'en', title: 'Home delivery')],
    ],
    outputsByNode: [],
    conditionsByEdge: [
        20 => [
            new Condition(rule: 'context_value', params: [
                'key' => 'delivery_available',
                'operator' => '==',
                'value' => true,
            ]),
        ],
    ],
    defaultLang: 'en',
    allowedLangs: ['en'],
);

// Check rule parameters and the complete exported definition.
$definition = (new GraphSchemaExporter())->toPayload($graph);
$graph = (new SchemaImporter(strict: true))->importJson($definition);

echo $graph->graphCode, ' built', PHP_EOL;
```

El constructor ya rechaza referencias rotas y nodos inalcanzables. Las dos últimas llamadas exportan el objeto y comprueban la definición con el importador en modo estricto. Ejecuta `php build-delivery.php`; imprime `delivery-php built`.

## FlowDSL

El mismo proceso reducido, en formato de texto. Guarda [delivery-dsl.flowdsl](https://docs.execkernel.org/examples/guides/delivery-dsl.flowdsl) en `graphs/`:

```text
flow delivery-dsl {
  lang en
  default_lang en

  nodes {
    node 1 root {
      meta en {
        title "Delivery method"
      }
    }
    node 2 terminal {
      meta en {
        title "Collection"
      }
    }
    node 3 terminal {
      meta en {
        title "Home delivery"
      }
    }
  }

  edges {
    edge 10: 1 -> 2 {
      label en "Collect from store"
    }
    edge 20: 1 -> 3 {
      label en "Home delivery"
      when context_value delivery_available == true
    }
  }
}
```

Compruébalo con `vendor/bin/execkernel validate graphs/delivery-dsl.flowdsl` o importa el texto en PHP con `(new SchemaImporter(strict: true))->importDsl($source)`. Los errores de sintaxis indican una línea, una columna y un motivo. `FlowDslExporter` vuelve a convertir un grafo cargado en texto, aunque no conserva tus comentarios ni el formato original.

Las salidas terminales tienen su propio bloque `terminals`; consulta la [referencia de FlowDSL](https://docs.execkernel.org/es/reference/flowdsl-syntax/).
