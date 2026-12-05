---
title: "Condiciones temporales y TimeDSL"
description: "Haz que una opción dependa de una ventana temporal, compara su expresión en TimeDSL y comprueba su disponibilidad con un reloj controlado."
---

Una condición temporal permite que una arista dependa del momento en que ExecKernel la evalúa. Tu aplicación puede utilizarla para ofrecer una opción durante un horario, a partir de una fecha o mientras la sesión tenga una antigüedad permitida. El motor compara la condición con el instante de evaluación; tu aplicación utiliza la disponibilidad resultante para mostrar sus opciones.

TimeDSL es una notación para escribir esas condiciones temporales. Se compila en las mismas reglas que puedes declarar directamente en un grafo. Entender la regla resultante te permite distinguir si una restricción se repite cada día, señala una fecha fija o depende del tiempo transcurrido desde el inicio de la sesión.

## Elige la condición según el requisito

Parte del requisito temporal que necesita expresar tu aplicación:

| Requisito | Condición adecuada | Qué compara el motor |
|---|---|---|
| Ofrecer una opción durante un horario recurrente | `time_window` con límites horarios y `weekdays` | La hora y el día locales. Es el ejemplo que desarrollamos a continuación. |
| Permitir una opción sólo ciertos días de la semana | `weekday` con `weekdays` | El día local de la semana, sin añadir una hora de apertura. |
| Limitar una opción a un periodo de calendario | `date_range` con `start_date` y `end_date` | Las fechas locales; incluye ambos días extremos. Dos fechas iguales seleccionan un día. |
| Comparar el instante actual con un vencimiento preciso | `time`, con `source: now`, operador `before` o `after` y un `target` absoluto | Instantes, con comparaciones estrictas de anterioridad o posterioridad. Un desplazamiento explícito identifica el vencimiento. |
| Permitir una opción sólo dentro de un rango de antigüedad de su sesión | `session_age` con `min` y/o `max` | Los segundos transcurridos desde `createdAt`, incluidos los límites indicados. |
| Coincidir con un patrón de calendario recurrente, como cada quince minutos | `cron` con `expression: "*/15 * * * *"` | Si el minuto local evaluado coincide con la expresión. |

Una condición de antigüedad de sesión controla la disponibilidad de su arista; no configura la expiración de la sesión. De igual modo, una condición cron responde a una pregunta sobre el minuto observado; tu aplicación sigue teniendo que solicitar la evaluación. Cuando varias restricciones de calendario van juntas, `time_window` puede combinar fechas, horas, días de la semana y límites de antigüedad de sesión. La [referencia de reglas incorporadas](https://docs.execkernel.org/es/reference/rules-condition-parameters/) detalla sus contratos completos de parámetros.

## Define la ventana que necesita tu aplicación

Retomamos el **grafo de elección de aprendizaje presentado en [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/)**. Desde el nodo `10`, la arista `101` abre una guía y la `102` abre la práctica en el navegador. La opción de práctica ya requiere `practiceEnabled: true` en el contexto de la sesión.

La variante [temporal-learning-window.json](https://docs.execkernel.org/examples/execution/temporal-learning-window.json) conserva esos nodos, aristas, presentación y salidas. Cambia el código del grafo a `learning-window` y añade una condición temporal a la práctica: de lunes a viernes, desde las 09:00 hasta el minuto de las 17:00 incluido, en `Europe/Madrid`. Deben cumplirse tanto la condición de contexto existente como esta nueva ventana. La guía sigue disponible fuera del horario.

Esta es la entrada que se añade al array `conditions` del grafo:

```json
{
  "edge_id": 102,
  "rule": "time_window",
  "params": {
    "start_time": "09:00",
    "end_time": "17:00",
    "weekdays": ["monday", "tuesday", "wednesday", "thursday", "friday"]
  }
}
```

`time_window` combina las restricciones de sus parámetros. En este caso comprueba la hora local y el día local de la semana. Como no hay `start_date` ni `end_date`, la ventana se repite esos días; no señala una semana concreta.

Los límites horarios utilizan **minutos inclusivos**. En un día permitido, tanto las 09:00:00 como las 17:00:59 están dentro de esta ventana; las 17:01:00 quedan fuera. Si tu aplicación necesita un instante exacto como fecha límite, utiliza una regla `time` con `source: "now"`, `operator: "before"` y un `target` de fecha y hora absoluta. Esa comparación sólo permite instantes anteriores al límite; la igualdad ya no pasa. No interpretes `end_time` como un cierre al comienzo de su minuto.

![La misma opción de práctica está bloqueada antes de abrir, disponible al mediodía y bloqueada después del cierre, sin cambiar la sesión. La evaluación utiliza la hora local de Europe/Madrid.](../../assets/execution/cards-04/time-window-es.svg)

## Establece el instante de evaluación y la zona horaria

El instante y la zona horaria tienen funciones distintas. Un `TimeProvider` proporciona el instante que utiliza el motor. Un `DateTimeEvaluator` determina la zona en la que las reglas temporales interpretan horas, días de la semana y fechas de calendario. La zona de evaluación predeterminada es UTC.

Para este ejemplo, construye el motor con un instante fijo y la zona de evaluación de Madrid:

```php
use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;

$clock = new FixedTimeProvider(
    new DateTimeImmutable('2026-12-07T08:59:00+01:00'),
);

$engine = (new ExecKernelFactory())->build(
    timeProvider: $clock,
    dateTimeEvaluator: new DateTimeEvaluator('Europe/Madrid'),
);
```

`FixedTimeProvider` hace que el ejemplo sea repetible: siempre devuelve el instante indicado al pedirle la hora actual. En una aplicación en funcionamiento, el `SystemTimeProvider` predeterminado de la factoría proporciona la hora actual. Al configurar `DateTimeEvaluator('Europe/Madrid')`, una ventana de 09:00–17:00 se refiere a esa zona, con independencia de la zona predeterminada de PHP o de la utilizada para representar la fecha del proveedor.

El motor toma el instante una sola vez por operación y lo transmite a la evaluación. Las operaciones públicas también admiten un `timestamp` explícito, en segundos Unix; si lo proporcionas, sustituye al proveedor para esa operación. Esto permite hacer una comprobación controlada. Avanzar ese timestamp no añade por sí solo recorrido al historial ni lleva la sesión a otro nodo.

En una fecha y hora absoluta, un desplazamiento explícito como `2026-12-07T09:00:00+01:00` identifica un instante. Una fecha y hora sin desplazamiento se interpreta en la zona de evaluación y debe corresponder a un único instante. Cerca de un cambio de horario, utiliza un desplazamiento explícito cuando una hora local se repita o no exista.

## Expresa la misma ventana con TimeDSL

En [FlowDSL](https://docs.execkernel.org/es/graphs/flowdsl/), las condiciones se incluyen dentro de la declaración de una arista mediante `when`. Retomando esa notación, la arista de práctica puede contener esta cláusula temporal junto a su condición `context_value` existente:

```text
when time {
  hours 09:00-17:00
  weekdays mon,tue,wed,thu,fri
}
```

`hours` aporta los dos límites horarios. `weekdays` transforma las abreviaturas en los nombres completos que utiliza la regla. Al importar el grafo FlowDSL completo se crea una `Condition` con `rule: time_window` y los mismos parámetros mostrados arriba.

También puedes inspeccionar la compilación directamente, sin importar un grafo completo:

```php
use ExecKernel\Infrastructure\Importer\TimeDslParser;

$rules = (new TimeDslParser())->compileInline(
    'time { hours 09:00-17:00; weekdays mon,tue,wed,thu,fri }',
);
```

El parser devuelve estos datos de regla:

```json
[
  {
    "type": "time_window",
    "start_time": "09:00",
    "end_time": "17:00",
    "weekdays": ["monday", "tuesday", "wednesday", "thursday", "friday"]
  }
]
```

Esta es la representación intermedia del parser: `type` identifica la regla y el resto de campos se convierten en sus parámetros. El importador la asocia a la arista que la contiene. No sustituye a la entrada completa del formato plano del grafo, que también necesita `edge_id`, `rule` y `params`.

## Comprueba antes, durante y después sin esperar

Utiliza la variante del grafo anterior con `practiceEnabled: true`, de modo que el tiempo sea el único dato que cambia. El siguiente fragmento supone que `$graph` es ese grafo importado y que `$engine` es el motor con reloj fijo que acabamos de configurar:

```php
use ExecKernel\Domain\Session\Context;

$state = $engine->start(
    $graph,
    'es',
    new Context(['practiceEnabled' => true]),
)->state;

$checks = [
    '2026-12-07T08:59:00+01:00',
    '2026-12-07T09:00:00+01:00',
    '2026-12-07T12:00:00+01:00',
    '2026-12-07T17:00:59+01:00',
    '2026-12-07T17:01:00+01:00',
];

foreach ($checks as $instant) {
    $payload = $engine->getPayload(
        $graph,
        $state,
        'es',
        timestamp: (new DateTimeImmutable($instant))->getTimestamp(),
    );
    $choices = array_column($payload['edges'], null, 'id');
    $practice = $choices[102];

    // Muestra la opción de práctica con la disponibilidad recién calculada.
    $availability = $practice['availability'];
    $enabled = $practice['enabled'];
}
```

Cada llamada reutiliza el mismo `$state`: nodo actual `10`, el mismo contexto y el mismo historial. `getPayload()` calcula y devuelve una vista para el instante indicado; no recorre la arista `102`. No hay pausas ni esperas de tiempo real.

| Hora de Madrid el lunes 7 de diciembre de 2026 | `availability` de práctica | `enabled` | Qué puede mostrar tu aplicación |
|---|---|---|---|
| 08:59:00 | `blocked` | `false` | La práctica todavía no está abierta. |
| 09:00:00 | `available` | `true` | Se puede seleccionar la práctica. |
| 12:00:00 | `available` | `true` | Se puede seleccionar la práctica. |
| 17:00:59 | `available` | `true` | El minuto final inclusivo todavía cumple la condición. |
| 17:01:00 | `blocked` | `false` | La práctica ha cerrado por hoy. |

Los mensajes de la última columna son ejemplos de textos de tu aplicación. El motor proporciona la disponibilidad, no esas frases dirigidas a la persona que la utiliza. Si activas la información de depuración, la condición temporal incumplida identifica `time_window_blocked` y `EK-TIME-001`.

El ejemplo completo [temporal-window.php](https://docs.execkernel.org/examples/execution/temporal-window.php) carga la variante JSON, realiza estas comprobaciones y verifica que el estado no haya cambiado. Espera encontrar el JSON y el directorio `vendor/` de tu proyecto a su lado.

Cuando alguien selecciona la práctica, `choose()` vuelve a evaluar la condición en el instante de la selección. Una vista obtenida a las 17:00 no reserva la arista para una petición posterior. [Evaluación de condiciones y disponibilidad de aristas](https://docs.execkernel.org/es/execution/condition-evaluation/) desarrolla esta distinción: una consulta describe las opciones actuales, mientras que una elección debe superar las comprobaciones de la transición real.

## Entiende qué fija `only.today` al compilar

`only.today` es relativo a una **fecha de referencia explícita para la compilación**. Se convierte en una `start_date` y una `end_date` fijas; no conserva una instrucción para consultar «hoy» en cada evaluación.

```php
$pinned = (new TimeDslParser('2026-12-07'))->compileInline(
    'time { only.today; hours 09:00-17:00 }',
);
```

La regla `time_window` resultante contiene:

```json
{
  "type": "time_window",
  "start_date": "2026-12-07",
  "end_date": "2026-12-07",
  "start_time": "09:00",
  "end_time": "17:00"
}
```

Si tu aplicación evalúa ese grafo el 8 de diciembre, la condición falla. Para expresar un horario diario, omite `only.today`; para publicar una ventana de un día concreto, conserva la fecha resuelta como parte de la definición del grafo.

Al compilar un grafo FlowDSL completo, `SchemaImporter` puede obtener la fecha de referencia de un `DateTimeImmutable` proporcionado y de la zona de importación. Por ejemplo, un reloj de importación `2026-12-06T23:30:00Z` con `timezoneId: 'Europe/Madrid'` fija la fecha en `2026-12-07`. Esa zona de importación no configura el evaluador del motor: establece la zona deseada en ambos lugares. Sin una fecha de referencia o un reloj de importación explícitos, `only.today` lanza `TimeDslException` con `EK-DSL-015` y el motivo `missing_reference_date`.

Compilar y evaluar son operaciones distintas. Una regla temporal, incluido un predicado cron, se comprueba cuando tu aplicación pide al motor que la evalúe. No programa una llamada futura ni recorre automáticamente una arista cuando se abre la ventana. Tu aplicación decide cuándo actualizar su vista o solicitar una transición. Consulta la [referencia de TimeDSL](https://docs.execkernel.org/es/reference/timedsl-syntax/) para conocer la notación completa.
