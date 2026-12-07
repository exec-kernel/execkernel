---
title: "Defining graphs"
description: "The parts of a graph definition, its languages and its terminal outputs."
---

A graph definition describes a process once, and every session shares it. [Your first graph](../getting-started/first-graph.md) showed a complete one; here we look at each part more closely, so you can write your own with confidence.

## Structure

In the delivery example, node `1` is the root and edges `10` and `20` lead to terminals `2` and `3`. Everything is connected by integer IDs. `root_node_id` says where sessions start, `nodes` lists the steps and marks the final ones with `is_terminal`, and `edges` connect them. `conditions` and `labels` refer to edges, while `metadata` and `outputs` refer to nodes.

Because text and rules live apart from structure, you can reword a button without touching the route. Keep IDs as numbers: `"1"` and `1` are not the same. A graph code identifies the definition; an optional numeric graph ID is also supported by the HTTP API. The root is fixed in the definition, whereas a session's current node changes.

## Titles, labels and languages

A node's **metadata** can hold a `title`, `subtitle`, `description` and `extras`, which is free data for your application, such as the name of a view to render. An edge **label** holds its `text`.

For each of these records the engine picks the requested language, then the graph's `default_lang`, then any available one. This happens record by record, so a half-translated graph produces a half-translated screen. Asking for a language that is not in `allowed_langs` is rejected. To add Spanish to our delivery graph, include `es` in that list and add localized labels, metadata and outputs. The [complete bilingual version](https://docs.execkernel.org/examples/guides/delivery-options-bilingual.json) keeps the same IDs and rule. It is an alternative definition to the English-only quickstart file, not a second file with the same code in one catalogue.

## Terminal outputs

Outputs are what your application receives when a session finishes. A terminal can have several, or none.

| Type | Required fields | Typical use |
| --- | --- | --- |
| `content` | `content` | Show a message |
| `url` | `url` | Offer a link |
| `redirect` | `url` | Send the user somewhere |
| `mixed` | `content`, `url` | A message with its link |

`label` and `open_behavior` are optional. ExecKernel only returns the data; displaying or redirecting is your code's job.

Languages work a little differently here: outputs are selected as a **group**. If you translate a terminal's message into Spanish but forget its link, Spanish users get only the message. Outputs without `lang` are included with the selected language group. Keep localized output lists complete, and retain their intended order. A terminal without outputs is also valid.

## JSON or YAML

Both describe the same graph. JSON suits generated files; YAML is comfortable to edit by hand and allows comments. Use the same delivery definition exported as [delivery-options.yaml](https://docs.execkernel.org/examples/guides/delivery-options.yaml) and save it under `graphs/`. JSON has a native loader; YAML can be parsed by the Symfony YAML dependency and imported as an array. Save the [script](https://docs.execkernel.org/examples/guides/load-yaml.php) beside `vendor/`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Infrastructure\Importer\SchemaImporter;
use Symfony\Component\Yaml\Yaml;

$definition = Yaml::parseFile(__DIR__ . '/graphs/delivery-options.yaml');
$graph = (new SchemaImporter(strict: true))->importJson($definition);

echo $graph->graphCode, PHP_EOL;
```

Despite its name, `importJson()` takes an already decoded PHP array. The example uses the flat record representation; do not combine it with nested node/edge collections in the same definition. Watch your YAML types: `value: "true"` is valid, but it is a string and will not match a boolean.

Run `php load-yaml.php`; it prints `delivery-options`. You can produce the YAML version with [Validation and tools](graph-tools.md). For exact fields and the alternative nested representation, see the [graph definition schema](https://docs.execkernel.org/reference/graph-schema/).
