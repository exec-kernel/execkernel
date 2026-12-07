---
title: "Time conditions"
description: "Make choices depend on opening hours, dates or session age."
---

Some choices should only be open at certain times: a support channel during office hours, an offer until a given date. ExecKernel treats time as one more condition on an edge, so the rest of your code does not change.

## Pick the rule

| You need | Rule |
| --- | --- |
| Opening hours, optionally by weekday | `time_window` |
| Only certain weekdays | `weekday` |
| A period of calendar days (both ends included) | `date_range` |
| An exact deadline | `time` with `source: "now"`, `before` or `after`, and a `target` |
| A limit based on how old the session is | `session_age` (seconds) |
| A recurring pattern | `cron` |

## Example: office hours

Starting with the [delivery graph](../getting-started/first-graph.md), let's restrict home delivery to weekdays from 09:00 to 17:00. Keep its original delivery condition and add this one to the `conditions` list:

```json
{
  "edge_id": 20,
  "rule": "time_window",
  "params": {
    "start_time": "09:00",
    "end_time": "17:00",
    "weekdays": ["monday", "tuesday", "wednesday", "thursday", "friday"]
  }
}
```

Hours are interpreted in UTC unless you configure another timezone. Save the [modified graph](https://docs.execkernel.org/examples/guides/office-hours.json) as `graphs/office-hours.json` and [office-hours.php](https://docs.execkernel.org/examples/guides/office-hours.php) beside `vendor/`. This test evaluates four explicit instants on a Monday in Madrid; you do not need to wait for opening time.

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

$engine = (new ExecKernelFactory())->build(
    dateTimeEvaluator: new DateTimeEvaluator('Europe/Madrid'),
);
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('office-hours');
$start = (new DateTimeImmutable('2026-12-07T08:59:00+01:00'))->getTimestamp();
$state = $engine->start(
    $graph, 'en', new Context(['delivery_available' => true]),
    timestamp: $start,
)->state;

foreach (['08:59:00', '09:00:00', '17:00:59', '17:01:00'] as $time) {
    $instant = (new DateTimeImmutable("2026-12-07T{$time}+01:00"))->getTimestamp();
    $payload = $engine->getPayload($graph, $state, 'en', timestamp: $instant);
    foreach ($payload['edges'] as $edge) {
        if ($edge['id'] === 20) {
            echo $time, ' ', $edge['availability'], PHP_EOL;
        }
    }
}
```

Run `php office-hours.php`. The graph's code is `office-hours`, and the date in this example is deliberately fixed.

```text
08:59:00 blocked
09:00:00 available
17:00:59 available
17:01:00 blocked
```

Notice that the end time covers its whole minute. If you need a precise cut-off, use the `time` rule instead. And as with any condition, the check is repeated on `choose()`: seeing an option at 16:59 does not reserve it.

## TimeDSL

In FlowDSL graphs the same window can be written inside an edge:

```text
when time {
  hours 09:00-17:00
  weekdays mon,tue,wed,thu,fri
}
```

Be careful with `only.today`: it is resolved to a fixed date when the graph is compiled, not each day. For daily opening hours, simply leave it out.

Nothing here schedules anything. A window opening does not move a session; your application has to ask. See the [TimeDSL syntax reference](https://docs.execkernel.org/reference/timedsl-syntax/) for its complete grammar.
