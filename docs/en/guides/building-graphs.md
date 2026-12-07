---
title: "Building graphs in PHP or FlowDSL"
description: "Two alternatives to writing JSON by hand."
---

Using the delivery process from [Your first graph](../getting-started/first-graph.md), let's look at two alternatives to writing JSON by hand. If your code assembles processes from a catalogue or configuration, you can build them from PHP objects. If people write them by hand, FlowDSL keeps each step and its rules together.

## PHP objects

Save [build-delivery.php](https://docs.execkernel.org/examples/guides/build-delivery.php) beside `vendor/`. This builds a reduced version of the delivery graph, in English only; the two terminals intentionally have no outputs. Note how each collection is indexed: edges by their origin node, labels and conditions by edge, metadata by node.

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

The constructor already rejects broken references and unreachable nodes. The final two calls export the object and check the definition with the strict importer. Run `php build-delivery.php`; it prints `delivery-php built`.

## FlowDSL

The same reduced process as text. Save [delivery-dsl.flowdsl](https://docs.execkernel.org/examples/guides/delivery-dsl.flowdsl) in `graphs/`:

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

Check it with `vendor/bin/execkernel validate graphs/delivery-dsl.flowdsl`, or import the text in PHP with `(new SchemaImporter(strict: true))->importDsl($source)`. Syntax errors report a line, a column and a reason. `FlowDslExporter` converts a loaded graph back to text, although your comments and formatting are not preserved.

Terminal outputs have their own `terminals` block; see the [FlowDSL reference](https://docs.execkernel.org/reference/flowdsl-syntax/).
