---
title: "Performance and graph analysis"
description: "Check a graph before publishing it and measure whether a change made things slower."
---

Two tools help here. `optimize` looks at a graph and points out things worth reviewing. The benchmark harness measures how long the engine takes, so you can compare before and after a change.

## Analyze a graph

Using the [delivery graph](../getting-started/first-graph.md), suppose someone adds the same availability condition twice to home delivery. Save [delivery-repeated.json](https://docs.execkernel.org/examples/production/delivery-repeated.json) as `graphs/delivery-repeated.json`: The graph is still valid, so `validate` will not complain. `optimize` will:

```sh
php vendor/bin/execkernel optimize --graph=graphs/delivery-repeated.json --mode=strict
```

The semantic findings include this record (selected fields):

```json
{
  "code": "OPT-SEM-003",
  "severity": "INFO",
  "message": "Repeated identical built-in condition.",
  "edgeId": 20,
  "conditionIndex": 1,
  "rule": "context_value",
  "firstConditionIndex": 0
}
```

`optimize` never changes the file. Remove the repeated predicate, validate the revised definition and check that both allowed and blocked choices still behave the same. The graph from the quick start is the corrected version.

| Finding level | `--mode=strict` | `--mode=permissive` |
| --- | --- | --- |
| `FATAL` | Exit 2 | Exit 2 |
| `ERROR` | Exit 1 | Exit 0 |
| `WARN` | Exit 0, unless `--block-warnings` or `--max-warnings` is exceeded | Exit 0 |
| `INFO` | Exit 0 | Exit 0 |

Two limits on what the report means. It explores the **shape** of the graph: it does not evaluate your context or run custom rules, and "abandonment" in it refers to dead ends, not to users. And exploration is bounded by `--max-paths` and `--max-work`; check `simulation.complete` before concluding that a node is unreachable.

## Measure

The benchmark harness lives in the library's **source repository**, not in a plain Composer install. Use a source checkout of the version you want to measure, with its dependencies installed. From a checkout with dependencies installed:

```sh
REVISION="$(git rev-parse HEAD)"
measure() {
  php benchmarks/measure.php --scenario=S1 --sessions=20 --repetitions=5 --warmup=3 \
    --mode=plain --budget-clock=null_explicit \
    --source-revision="$REVISION" --environment-id=my-machine
}
measure > measure-a.json

php bin/execkernel bench --report --measurement=measure-a.json \
  --output=report-a.md --output-json=reference.json

measure > measure-b.json
php bin/execkernel bench --compare --baseline=reference.json --report=measure-b.json
```

`S1` to `S4` are paths of increasing size and rule weight; `S5` adds filesystem storage. None of them measures your database or your HTTP stack. Measure those separately.

| Exit code of `--compare` | Meaning |
| --- | --- |
| 0 | Within tolerance (20% latency and memory, 10% throughput) |
| 1 | Regression |
| 2 | The runs cannot be compared: different environment, protocol or workload |

Compare only runs from the same machine and settings, with the same workload and measurement protocol; the source revision identifies the measured code. and repeat a surprising result before drawing conclusions. On a shared or busy machine two identical runs can differ noticeably.

Runtime **budgets** are something else: optional acceptance thresholds the engine enforces when configured. See [limits and budgets](../guides/limits.md).
