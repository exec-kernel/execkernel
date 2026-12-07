---
title: "Publishing graph changes"
description: "Turn a reviewed change into a new graph revision, checked before it is stored."
---

In [Versioning graphs](../guides/versioning.md), we kept the original definition available while introducing a new revision. For many projects, preparing and validating a new JSON file is enough. When changes need a reviewed migration, compensation and confirmed publication, use the upgrade pipeline.

This guide uses a support-request graph. We will rename its first screen to "Describe your request", while keeping the route and existing revision intact.

## Prepare a migration

Download [migration-source.json](https://docs.execkernel.org/examples/production/migration-source.json), [migration-plan.json](https://docs.execkernel.org/examples/production/migration-plan.json) and [migration-roundtrip.php](https://docs.execkernel.org/examples/production/migration-roundtrip.php) beside your project's `vendor/` directory.

The plan identifies the original snapshot by its hash and describes the change. Here is its English title change; the plan also updates the Spanish title:

```json
{
  "type": "RENAME_NODE",
  "nodeId": 10,
  "lang": "en",
  "title": "Describe your request"
}
```

The example parses and validates the plan, then applies it to the original snapshot:

```php
$plan = (new MigrationPlanParser())->parseFile(__DIR__ . '/migration-plan.json');
$mode = CompatibilityMode::STRICT;

(new MigrationValidator())->validate($plan, $source, $mode);
$applier = new MigrationApplier();
$candidate = $applier->apply($plan, $source, $mode);
```

Here `$source` is the decoded original definition. The plan is bound to that snapshot: a change to the original after review must not be silently overwritten.

Run `php migration-roundtrip.php` to see the before and after titles and the compensating plan. Applying the compensation restores the original content, but not the original snapshot bytes: the migration ledger retains the forward change and its compensation.

![A forward migration changes the title, and a compensation restores its original value while preserving both ledger entries.](https://docs.execkernel.org/docs-assets/production/migration-compensation-en.svg)

## Publish a revision

The upgrade pipeline coordinates the checks and delegates storage to your application. Download [publication-example.php](https://docs.execkernel.org/examples/production/publication-example.php) and [publication-memory-repository.php](https://docs.execkernel.org/examples/production/publication-memory-repository.php) beside the migration files.

```php
$request = new UpgradeExportRequest('support-request', '1.0.0', '1.1.0');

$repository = new PublicationMemoryRepository();
$result = publicationPipeline($source, $planJson, $repository)->run($request);
```

The complete program defines `publicationPipeline()`, supplies the stages and uses an in-memory repository. It does not publish to a real catalogue.

| Stage | What it does |
| --- | --- |
| `EXPORT` | Gets the source and checks its identity |
| `CHECK` | Checks version compatibility |
| `MIGRATOR` | Obtains the migration plan |
| `VALIDATE` | Applies it and validates the candidate |
| `ROLLBACK` | Builds the compensating plan |
| `DRY_RUN` | Exercises a path through the candidate |
| `PUBLISH` | Stores the new revision and confirms it by reading it back |

![The pipeline prepares and checks a candidate before delegating publication and confirming the stored revision.](https://docs.execkernel.org/docs-assets/production/publication-pipeline-en.svg)

A failure before publication does not publish a revision. The dry run follows an available path to a terminal; it does not explore every context or route. Test the alternatives your application relies on.

Run `php publication-example.php`. The output confirms graph `support-request`, version `1.1.0`, title "Describe your request", and the compensation bound to the published snapshot. Your production repository must enforce atomic creation of immutable revisions and provide a meaningful readback. The in-memory example is only for one process.

## When confirmation is lost

The same program simulates a repository that stores a revision but loses its acknowledgement. The pipeline cannot confirm the write. It does not automatically retry, delete the revision or execute a compensation.

Read the requested graph code and version from your repository. Compare the observed snapshot with the reviewed candidate before deciding what to do. The example verifies that the observed revision matches the candidate and that only one write was attempted.

Publishing a new revision does not upgrade existing sessions or activate the revision in your application's catalogue. Keep those decisions explicit. To restore earlier content, publish another immutable revision using the compensating change; it does not undo external business effects.

See the [migration plan format](https://docs.execkernel.org/reference/migration-plan/) and [version compatibility matrix](https://docs.execkernel.org/reference/version-compatibility/) for the exact contracts. The graph/model versions in this example are not package release versions.
