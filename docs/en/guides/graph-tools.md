---
title: "Validation and tools"
description: "Check, inspect, export and scaffold graphs from the command line."
---

A broken graph is much easier to fix while you edit it than when a user is halfway through it. The command-line tool lets you check definitions before they reach your application, and fits naturally into a CI step.

Run these commands from the PHP project set up in [Installation](../getting-started/installation.md), using the file `graphs/delivery-options.json` from [Your first graph](../getting-started/first-graph.md).

## Validate

```bash
vendor/bin/execkernel validate graphs/delivery-options.json --json
```

It exits with status `0` if the graph is accepted and `1` if not. If you point edge `20` at a node that does not exist, the report gives `ek_code` `EK-SEC-LOD-001`, the underlying `validation_ek_code` `EK-GRAPH-010` and the offending edge. Use the diagnostic code and context to locate the invalid reference, not the wording of its message.

Validation stops at the first problem, so run it again after each fix. It cannot tell whether your rules say what you meant, so also test real contexts.

## Inspect

```bash
vendor/bin/execkernel lint graphs/delivery-options.json
vendor/bin/execkernel explain graphs/delivery-options.json --lang=en
```

`lint` reports additional warnings. `explain` describes nodes, destinations and conditions, which helps when a valid graph does not behave as you expected.

## Export

```bash
vendor/bin/execkernel graph export graphs/delivery-options.json --format=yaml --out=graphs/delivery-options.yaml
vendor/bin/execkernel graph export graphs/delivery-options.json --format=mermaid --lang=en --out=delivery.mmd
```

JSON and YAML exports keep the definition. The `mermaid` format is for visual inspection: it omits rule details, outputs and other languages. To keep the information needed for a round trip, use the rich format instead:

```bash
vendor/bin/execkernel graph export graphs/delivery-options.json --format=mermaid-rich --lang=en --out=delivery.rich.mmd
```

The [import-mermaid.php](https://docs.execkernel.org/examples/guides/import-mermaid.php) example loads that rich export using `MermaidImporter`, validates the resulting graph and writes JSON. Run `php import-mermaid.php delivery.rich.mmd delivery.recovered.json` beside `vendor/`. The plain diagram is not a lossless definition.

Be careful when sharing exports of graphs with webhooks, since they can contain secrets. Rich Mermaid refuses to include them unless you pass `--include-webhooks`.

## Start from a template

```bash
vendor/bin/execkernel scaffold list --family=wizard --status=published --format=json
vendor/bin/execkernel scaffold export --template=wizard_onboarding_v1.1 --version=v1.1 --format=json --output=./onboarding
```

You get a `graph.json` and a README. This revision is bilingual (English by default, Spanish available); the original `v1` is preserved. Give your copy its own graph code, adapt the text and rules, then validate `onboarding/graph.json`. Export does not change the template's identity or translate it automatically.

## Template manifests

If you create your own template packages, each package declares six fields in its manifest:

```json
{
  "templateCode": "wizard_onboarding_v1.1",
  "version": "v1.1",
  "family": "wizard",
  "status": "published",
  "supportedFormats": ["json"],
  "description": "A basic bilingual onboarding wizard."
}
```

The [manifest schema](https://docs.execkernel.org/examples/guides/template-manifest.schema.json) defines the exact fields and allowed values. The package layout is `<family>/<templateCode>/<version>/meta/manifest.json`, with `meta/README.md` and declared graph files such as `json/graph.json` in that package. Only published packages and their existing formats can be exported. Use `vendor/bin/execkernel scaffold init --help` to see the authoring options; initialization is a dry run by default. See the [CLI reference](https://docs.execkernel.org/reference/cli-commands/) for arguments and exit codes.
