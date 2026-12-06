---
title: "Graph templates and scaffolding"
description: "Export a published template, adapt its JSON explicitly and validate the graph you will use in your application."
---

A graph template gives your application an initial definition to adapt. The catalog pairs a named, versioned package with its available graph files and a README explaining the starting point. Exporting a published template copies those resources into your working folder; you then edit the definition to describe your application's process.

This guide uses the published `wizard_onboarding_v1.1` package, version `v1.1`. It is a small, linear graph: one initial step, one choice and one terminal result. Its simplicity makes the changes visible without requiring an onboarding application to understand them.

## Choose a published version and format

The catalog groups templates into `wizard`, `decision_tree`, `eligibility` and `funnel` families. Filter it by the family and format you need:

```bash
vendor/bin/execkernel scaffold list --family=wizard --status=published --format=json
```

The relevant entries are:

```text
Templates: 4
  - wizard_onboarding_v1 (v1) [wizard] published formats=json
  - wizard_onboarding_v1.1 (v1.1) [wizard] published formats=json
  - wizard_product_setup_v1 (v1) [wizard] published formats=json
  - wizard_product_setup_v1.1 (v1.1) [wizard] published formats=json
```

Each entry identifies the template code, its package version, its publication status and the formats it actually supplies. We choose `wizard_onboarding_v1.1`, `v1.1`, `json`. A `pending` package is not exportable, and selecting a format does not create a representation that the package has not declared.

The README for this template describes a base flow without conditions: the person selects its only option and receives terminal content. Start with it when that small initial structure is useful, then add the steps and decisions your application needs.

## Export the graph and its instructions

Choose a working folder for the copy:

```bash
vendor/bin/execkernel scaffold export --template=wizard_onboarding_v1.1 --version=v1.1 --format=json --output=./onboarding
```

`--template` and `--version` identify the package you selected. `--format=json` selects its existing JSON resource, and `--output` sets the destination folder. The resulting files are:

```text
onboarding/
  graph.json
  README.md
```

`graph.json` contains the definition you will edit. `README.md` explains the template's purpose, rules and example input and output. Both files initially contain the catalog's data unchanged. The export does not rename the graph, translate its text or substitute application parameters.

Open `graph.json`. Its initial identity and language settings are:

```json
{
  "graphCode": "wizard_onboarding_v1.1",
  "rootNodeId": 1,
  "defaultLang": "en",
  "allowedLangs": ["en", "es"]
}
```

This is an extract, not the whole file. The template uses these camelCase field names. It defines node `1` as the initial step, node `2` as a terminal and edge `1` between them. English is the default language: the option is `Continue` and the terminal content is `You have completed the onboarding flow.` Spanish is also available, with `Continuar` and `Has completado el flujo de onboarding.` The earlier Spanish-only `v1` package is unchanged.

The package supplies JSON only. If you later need YAML, FlowDSL or a diagram, load the adapted graph and use the [graph import and export paths](https://docs.execkernel.org/graphs/import-export-mermaid/).

## Adapt the definition for your application

Suppose your application will use this initial flow to introduce a workspace. Give the graph its own identity, change the heading at the initial step and replace the terminal message. These are three groups of edits to `graph.json`; keep its other fields and records.

First, replace the graph code:

```diff
-  "graphCode": "wizard_onboarding_v1.1",
+  "graphCode": "workspace_onboarding",
```

The graph in your working copy now has the identity `workspace_onboarding`; the template package retains its original code. The file remains `onboarding/graph.json`. [Graph loaders and repositories](https://docs.execkernel.org/graphs/loaders-repositories/) explains how to load a definition by its file path or configure lookup by code.

In the metadata records for `nodeId: 1`, change the English and Spanish titles:

```diff
-      "title": "Getting started",
+      "title": "Set up your workspace",
-      "title": "Onboarding inicial",
+      "title": "Prepara tu espacio",
```

Edit each title in its corresponding language record. The node stays `1`, so the existing edge still starts at the same place.

Finally, change the localized `content` values in the output records for `nodeId: 2`:

```diff
-      "content": "You have completed the onboarding flow.",
+      "content": "Your workspace is ready to use.",
-      "content": "Has completado el flujo de onboarding.",
+      "content": "Tu espacio está listo para trabajar.",
```

When the person reaches terminal `2`, your application receives the content for the selected language. English remains the default. Keep the localized records aligned when you adapt the template, as explained in [Labels, metadata and languages](https://docs.execkernel.org/graphs/labels-metadata-languages/).

The [complete adapted JSON](../../examples/graphs/onboarding-adapted.json) includes these edits. This adaptation changes the graph's identity and presentation. Your application still performs any workspace setup that the completion message is intended to confirm.

## Validate the adapted graph

Check the file that your application will actually load:

```bash
vendor/bin/execkernel validate onboarding/graph.json --json
```

For the edits above, the command exits with status `0` and returns these summary fields:

```json
{
  "nodes": 2,
  "edges": 1,
  "terminal_nodes": 1,
  "warnings": 0
}
```

The changed definition remains coherent: the initial node, choice and terminal still connect, and their presentation records still refer to the correct elements. If you add or remove steps while adapting it, run validation again before putting that version into use. [Graph validation and diagnostics](https://docs.execkernel.org/graphs/validation-diagnostics/) shows how to turn a failed check into a concrete correction.

## Create a new package with scaffold init

Use `scaffold init` when you want to author a new template package of your own. It is a separate task from using the published template above.

For example, this command creates a package named `wizard_workspace_v1`:

```bash
vendor/bin/execkernel scaffold init --template=wizard_workspace_v1 --family=wizard --version=v1 --output=./templates --dry-run=false
```

The template code includes its family and version; the separate `--family` and `--version` values must agree with it. `init` defaults to a dry run that describes the planned files. `--dry-run=false` writes them.

The generated package has this structure:

```text
templates/
  wizard/
    wizard_workspace_v1/
      v1/
        json/
          graph.json
        meta/
          manifest.json
          README.md
```

Its JSON starts with two nodes and an unconditional transition, localized in English and Spanish with English as the default. The manifest declares JSON support and a `pending` status, and the README is a starting point for the package's instructions. Edit these resources as part of authoring the package. Writing them to `./templates` does not add the package to the bundled catalog or publish it.
