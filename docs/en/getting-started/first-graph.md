---
title: "Your first graph"
description: "Define the delivery example used by every quick start."
---

Let's define the delivery process introduced in [What is ExecKernel?](overview.md). A store offers collection or home delivery, and home delivery is only possible for addresses it serves. Every quick start uses this same graph: one question, two outcomes and one rule.

![Root node 1 branches through edge 10 to collection (terminal 2) or through edge 20 to home delivery (terminal 3). The second edge requires delivery_available to be true.](https://docs.execkernel.org/docs-assets/getting-started/first-graph-en.svg)

When a customer makes a choice, your application sends the **edge** ID. The engine works out the destination.

## The definition

Save this definition as `graphs/delivery-options.json`, or [download the JSON file](https://docs.execkernel.org/examples/getting-started/delivery-options.json).

```json
{
  "graph_code": "delivery-options",
  "graph_id": 1001,
  "root_node_id": 1,
  "default_lang": "en",
  "allowed_langs": ["en"],
  "nodes": [
    {"id": 1, "is_terminal": false},
    {"id": 2, "is_terminal": true},
    {"id": 3, "is_terminal": true}
  ],
  "edges": [
    {"id": 10, "from": 1, "to": 2},
    {"id": 20, "from": 1, "to": 3}
  ],
  "labels": [
    {"edge_id": 10, "lang": "en", "text": "Collect from store"},
    {"edge_id": 20, "lang": "en", "text": "Home delivery"}
  ],
  "metadata": [
    {"node_id": 1, "lang": "en", "title": "How would you like to receive your order?"},
    {"node_id": 2, "lang": "en", "title": "Collection selected"},
    {"node_id": 3, "lang": "en", "title": "Home delivery selected"}
  ],
  "conditions": [
    {"edge_id": 20, "rule": "context_value", "params": {"key": "delivery_available", "operator": "==", "value": true}}
  ],
  "outputs": [
    {"node_id": 2, "type": "content", "lang": "en", "content": "Bring your order number when you collect your order."},
    {"node_id": 3, "type": "content", "lang": "en", "content": "Confirm the delivery address for your order."}
  ]
}
```

The first keys identify the graph: your application can select it by `graph_code`, or by its numeric `graph_id` in the HTTP API. `nodes` and `edges` describe the structure.

The text lives apart from the structure. `labels` name each choice, `metadata` gives each step a title and `outputs` holds what is returned on reaching a terminal node. To add a language, include it in `allowed_langs` and add its entries to those three lists.

Finally, `conditions` attaches the delivery rule to edge `20`. The comparison is strict about types, so the string `"true"` will not pass. Your server should calculate this value from data it trusts.

## Validate it

With the PHP package from [Installation](installation.md) available, let the command-line tool check it:

```bash
vendor/bin/execkernel validate graphs/delivery-options.json
```

```text
VALIDATE summary:
  nodes: 3
  edges: 2
  terminal_nodes: 2
  warnings: 0
Warnings: 0
```

Validation only inspects the definition; no session is created. Next, [run it in PHP](local-php-quickstart.md), or start the [HTTP API](https://docs.execkernel.org/getting-started/http-api-quickstart/) if you want to use another language.
