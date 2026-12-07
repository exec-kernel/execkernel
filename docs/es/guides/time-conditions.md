---
title: "Condiciones temporales"
description: "Haz que las elecciones dependan del horario de apertura, las fechas o la antigüedad de la sesión."
---

Algunas opciones solo deberían estar disponibles en determinados momentos: un canal de soporte durante el horario de oficina o una oferta hasta una fecha concreta. ExecKernel trata el tiempo como una condición más de una arista, de modo que el resto de tu código no cambia.

## Elegir la regla

| Necesitas | Regla |
| --- | --- |
| Horario de apertura, opcionalmente por día de la semana | `time_window` |
| Solo determinados días de la semana | `weekday` |
| Un intervalo de días naturales (ambos extremos incluidos) | `date_range` |
| Una fecha y hora límite exactas | `time` con `source: "now"`, `before` o `after` y un `target` |
| Un límite basado en la antigüedad de la sesión | `session_age` (segundos) |
| Un patrón recurrente | `cron` |

## Ejemplo: horario de oficina

Partiendo del [grafo de entrega](../getting-started/first-graph.md), vamos a limitar la entrega a domicilio a los días laborables de 09:00 a 17:00. Conserva su condición de entrega original y añade esta a la lista `conditions`:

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

Las horas se interpretan en UTC a menos que configures otra zona horaria. Guarda el [grafo modificado](https://docs.execkernel.org/examples/guides/office-hours.json) como `graphs/office-hours.json` y [office-hours.php](https://docs.execkernel.org/examples/guides/office-hours.php) junto a `vendor/`. Esta prueba evalúa cuatro instantes explícitos de un lunes en Madrid; no necesitas esperar a la hora de apertura.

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

Ejecuta `php office-hours.php`. El código del grafo es `office-hours` y la fecha de este ejemplo es fija de forma intencionada.

```text
08:59:00 blocked
09:00:00 available
17:00:59 available
17:01:00 blocked
```

Observa que la hora final abarca todo su minuto. Si necesitas un corte exacto, utiliza en su lugar la regla `time`. Y, como ocurre con cualquier condición, la comprobación se repite al llamar a `choose()`: ver una opción a las 16:59 no la reserva.

## TimeDSL

En los grafos FlowDSL, la misma ventana temporal se puede escribir dentro de una arista:

```text
when time {
  hours 09:00-17:00
  weekdays mon,tue,wed,thu,fri
}
```

Ten cuidado con `only.today`: se resuelve a una fecha fija cuando se compila el grafo, no cada día. Para un horario de apertura diario, simplemente omítelo.

Nada de esto programa ninguna ejecución. La apertura de una ventana no hace avanzar una sesión; tu aplicación debe solicitarlo. Consulta la [referencia de sintaxis de TimeDSL](https://docs.execkernel.org/es/reference/timedsl-syntax/) para conocer su gramática completa.
