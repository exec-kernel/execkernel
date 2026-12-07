---
title: "Referencia de sintaxis de TimeDSL"
description: "Consulta las cláusulas temporales, reglas compiladas, fechas de referencia explícitas, semántica de zonas horarias y resultados en los límites."
---

TimeDSL compila cláusulas temporales en condiciones del grafo. Utiliza `when time { ... }` dentro de una arista en [FlowDSL](https://docs.execkernel.org/es/reference/flowdsl-syntax/). La compilación y la evaluación son independientes; ni TimeDSL ni cron programan una operación.

## Catálogo completo de cláusulas

Las palabras clave de las cláusulas y las abreviaturas de los días de la semana no distinguen mayúsculas de minúsculas. Separa las cláusulas con saltos de línea o puntos y coma. Se admiten comentarios `//` y `/* ... */` fuera de expresiones cron entre comillas. Se rechazan los bloques anidados y las entradas posteriores a un bloque cerrado.

El analizador devuelve registros intermedios con `type` y operandos. La importación convierte cada uno en `{"rule": TYPE, "params": {...}}` para la arista que lo contiene.

| Cláusula | Regla intermedia y operandos | Restricción |
|---|---|---|
| `between DATE and DATE` | `time_window`: `start_date`, `end_date` | Ambas fechas de calendario válidas; el inicio no debe superar el fin. Ambos días incluidos. |
| `hours HH:MM-HH:MM` | `time_window`: `start_time`, `end_time` | Ambas horas válidas. Un par invertido cruza la medianoche; valores iguales seleccionan un minuto. |
| `weekdays mon,wed,fri` | `time_window`: `weekdays: ["monday","wednesday","friday"]` | Una o varias abreviaturas distintas de `mon,tue,wed,thu,fri,sat,sun`. Los nombres completos no son abreviaturas de TimeDSL. |
| `session.age MIN-MAX` | `time_window`: `min_session_age`, `max_session_age` | Segundos enteros no negativos, sin ceros iniciales salvo `0`; el mínimo no debe superar el máximo. Ambos límites incluidos. |
| `after TARGET` | `absolute`: `after` | Una fecha de calendario o fecha y hora absoluta admitida; límite inferior inclusivo. |
| `before TARGET` | `absolute`: `before` | Una fecha de calendario o fecha y hora absoluta admitida; límite superior inclusivo. |
| `only.today` | `time_window`: `start_date` y `end_date` iguales | Requiere una fecha de referencia explícita para la compilación. |
| `cron "EXPRESSION"` | `cron`: `expression` | Expresión no vacía entre comillas aceptada por `CronExpression::isValidExpression()`. |

Hay como máximo una cláusula de cada tipo por bloque. `only.today` y `between` comparten la posición de calendario, por lo que no pueden coexistir. `after` y `before` son distintas y pueden coexistir. Repetir `hours` después de una cláusula cron sigue siendo un duplicado.

### Formatos literales

| Literal | Sintaxis admitida |
|---|---|
| Fecha de calendario | Exactamente `YYYY-MM-DD`, con una fecha de calendario real. |
| Hora del reloj | Exactamente `HH:MM`, desde `00:00` hasta `23:59`. |
| Objetivo absoluto | `YYYY-MM-DD`, o fecha seguida de `T` o un espacio, `HH:MM`, `:SS` opcional y `Z` o un desplazamiento `HH:MM` con signo opcionales. Los segundos van de 00 a 59. |
| Límite de antigüedad | Segundos enteros decimales dentro del rango de PHP. No se admiten unidades como `5m` ni fracciones decimales. |
| Expresión cron | Expresión entre comillas dobles, normalmente de cinco campos: minuto, hora, día del mes, mes y día de la semana. El analizador cron incluido también reconoce `@yearly`, `@annually`, `@monthly`, `@weekly`, `@daily`, `@midnight` y `@hourly`. |

Los literales de fecha y hora de las cláusulas temporales no llevan comillas. Las expresiones relativas de PHP como `tomorrow` y los marcadores `TODAY` sin resolver no son sustitutos válidos de las fechas. Un desplazamiento define un instante; no establece la zona horaria de evaluación de las horas o días de la semana recurrentes.

## Orden de compilación y conjunción

Las cláusulas consecutivas de calendario, hora, día de la semana y antigüedad de sesión se acumulan en una `time_window`. Una cláusula `after`, `before` o `cron` finaliza la ventana acumulada y añade su propia regla. Las cláusulas de ventana posteriores comienzan otro registro. Todas las condiciones resultantes siguen formando una conjunción.

Para este bloque:

```text
time {
  between 2026-12-10 and 2026-12-12
  after 2026-12-10T08:30:00+01:00
  hours 08:30-12:15
  weekdays thu,fri
  cron "*/15 * * * *"
  session.age 0-90
}
```

La secuencia de reglas es:

| Posición | Regla | Parámetros aportados |
|---|---|---|
| 1 | `time_window` | Intervalo de fechas del 10 al 12 de diciembre |
| 2 | `absolute` | Límite inferior inclusivo del instante |
| 3 | `time_window` | Horario de 08:30 a 12:15 y jueves/viernes |
| 4 | `cron` | Cada quince minutos locales |
| 5 | `time_window` | Antigüedad de sesión de 0 a 90 segundos |

Los registros forman una conjunción. Descarga los [casos compilados y de límites](https://docs.execkernel.org/examples/reference/timedsl-syntax/timedsl-cases.json).

## Referencia de compilación e instante de evaluación

Tres entradas tienen funciones distintas:

| Entrada | Dónde se proporciona | Qué controla |
|---|---|---|
| Fecha de referencia de compilación | Constructor de `TimeDslParser` o argumento de `compileInline()` | Resuelve `only.today` a un día fijo. |
| Reloj y zona horaria de importación | `SchemaImporter(clock: ..., timezoneId: ...)` | Para FlowDSL, convierte el reloj proporcionado a la zona horaria de importación y pasa su fecha al analizador temporal. |
| Instante y zona horaria de evaluación | `TimeProvider` del motor/`timestamp` de la operación, y `DateTimeEvaluator` | Determina el instante observado y su interpretación local de calendario y reloj al ejecutar las condiciones. La zona predeterminada del evaluador es UTC. |

Referencia de compilación fija:

```php
use ExecKernel\Infrastructure\Importer\TimeDslParser;

$rules = (new TimeDslParser('2026-12-10'))->compileInline(
    'time { only.today }',
);
```

Devuelve `[{"type":"time_window","start_date":"2026-12-10","end_date":"2026-12-10"}]`. El 11 de diciembre en la zona de evaluación, esa condición falla. Exportar y volver a importar el grafo compilado conserva la fecha fija.

Importar en `2026-12-09T23:30:00Z` con `timezoneId: "Europe/Madrid"` resuelve `only.today` a `2026-12-10`. La zona horaria de importación no configura `DateTimeEvaluator`. Sin fecha de referencia/reloj de importación, `only.today` produce `EK-DSL-015`.

## Límites exactos

Ejemplos de evaluación: `DateTimeEvaluator("Europe/Madrid")`, con instantes explícitos.

| Cuerpo TimeDSL | Instante de evaluación | Resultado |
|---|---|---|
| `hours 08:30-12:15` | `2026-12-10T08:29:59+01:00` | Bloqueado |
| Mismo cuerpo | `2026-12-10T08:30:00+01:00` | Permitido |
| Mismo cuerpo | `2026-12-10T12:15:59+01:00` | Permitido: se incluye todo el minuto final |
| Mismo cuerpo | `2026-12-10T12:16:00+01:00` | Bloqueado |
| `after 2026-12-10T08:30:00+01:00` | Exactamente ese instante | Permitido |
| `before 2026-12-10` | `2026-12-10T23:59:59+01:00` | Permitido: el objetivo es un día civil |
| Mismo cuerpo | `2026-12-11T00:00:00+01:00` | Bloqueado |
| `hours 22:00-06:00; weekdays mon` | `2026-12-07T23:00:00+01:00` | Permitido |
| Mismo cuerpo | `2026-12-08T01:00:00+01:00` | Bloqueado: el día de la semana local observado es martes |

Un intervalo nocturno no asigna la mañana siguiente al día anterior de la semana. Las fechas de calendario y los días de la semana describen el día local actual.

`session.age 30-90` permite antigüedades transcurridas de 30 y 90 segundos y bloquea 29 y 91. La antigüedad se mide desde `createdAt` de la sesión en segundos transcurridos; un instante de creación futuro no puede satisfacerla. Esta condición no configura la caducidad de la sesión.

**`after`/`before` de TimeDSL son inclusivos porque se compilan a `absolute`.** La regla integrada independiente `time` utiliza operadores estrictos `after`/`before` sobre la fuente elegida; la igualdad falla allí. Utiliza la forma completa de parámetros de esa regla cuando tu requisito sea «estrictamente antes de este instante». Consulta la [referencia de reglas](https://docs.execkernel.org/es/reference/rules-condition-parameters/).

## Cambios de horario de verano

Las ventanas recurrentes y cron comparan el minuto local observado del calendario. Ejemplo: el minuto repetido el 25 de octubre de 2026 en Madrid:

| Expresión | Primera ocurrencia | Segunda ocurrencia | Resultado |
|---|---|---|---|
| `time { hours 02:15-02:45 }` | `2026-10-25T02:30:00+02:00` | `2026-10-25T02:30:00+01:00` | Ambas permitidas |
| `time { cron "30 2 * * *" }` | Mismo primer instante | Mismo segundo instante | Ambas permitidas |

Cron no tiene memoria de coincidencias anteriores ni garantiza una única coincidencia al día. Un minuto inexistente durante el adelanto de primavera no puede coincidir.

Los objetivos absolutos sin desplazamiento deben resolverse a exactamente un instante. En Madrid, `2026-10-25T02:30:00` es ambiguo y `2026-03-29T02:30:00` no existe; ambos fallan en la validación de parámetros en tiempo de ejecución. La compilación TimeDSL valida la sintaxis, no su resolución en la zona de evaluación final.

Los desplazamientos eliminan la ambigüedad: `2026-10-25T02:30:00+02:00` y `2026-10-25T02:30:00+01:00` identifican instantes distintos.

## Puntos de entrada del analizador

Estos métodos pertenecen a `ExecKernel\Infrastructure\Importer\TimeDslParser`.

| Firma | Entrada y resultado |
|---|---|
| `__construct(?string $referenceDate = null)` | Referencia `YYYY-MM-DD` válida opcional para `only.today`. Una fecha proporcionada que no sea válida se rechaza. |
| `compile(array $lines): array` | Une líneas de texto. Un cuerpo sin envoltorio devuelve una lista de registros de reglas. Exactamente un bloque `edge INT time { ... }` devuelve `[{"edge_id": INT, "rules": [...]}]`. |
| `compileInline(string $expression, ?string $referenceDate = null): ?array` | Compila `time { ... }` en una lista de reglas. La referencia del argumento prevalece sobre la del constructor. Devuelve null cuando la expresión no comienza con la palabra `time`; los intentos de bloque temporal mal formados lanzan una excepción. |
| `isBlockStart(string $line): bool` | Reconoce un intento de cabecera `edge ... time`, incluido un ID mal formado que la compilación debe rechazar. |

Los ID de arista independientes son enteros con signo dentro del rango de PHP. El analizador no los resuelve frente a un grafo. La asociación con el grafo y la validación de referencias corresponden a la interfaz de importación.

## Errores y formas no válidas

`TimeDslException` contiene `ekCode` y un `reason` en su contexto; algunos motivos añaden el valor, la cláusula o los límites afectados.

| Código | Motivo habitual / corrección |
|---|---|
| `EK-DSL-002` | `invalid_block_header`: corrige `time { ... }` o la cabecera de arista independiente. |
| `EK-DSL-003` | `missing_closing_brace`: cierra el bloque que se ha intentado abrir. |
| `EK-DSL-006` | `invalid_date_range`: ordena los extremos del calendario. |
| `EK-DSL-008` | `invalid_weekday`: utiliza abreviaturas admitidas y distintas. |
| `EK-DSL-009` | `invalid_session_age_range`: el mínimo no debe superar el máximo. |
| `EK-DSL-010` | `invalid_expression`: cláusula no admitida, bloque anidado, comilla o comentario sin cerrar. |
| `EK-DSL-011` | `invalid_date`: utiliza una fecha o fecha y hora absoluta válida. |
| `EK-DSL-012` | `invalid_time`: corrige las horas, minutos, segundos o componentes del desplazamiento. |
| `EK-DSL-014` | `duplicate_clause`: elimina el tipo repetido, incluida la posición de calendario compartida. |
| `EK-DSL-015` | `missing_reference_date` o `unresolved_today_marker`: proporciona una referencia explícita y conserva sus fechas compiladas. |
| `EK-DSL-016` | `trailing_block_input`: procesa exactamente un bloque. |
| `EK-DSL-017` | `empty_time_block`: incluye al menos una cláusula real. |
| `EK-DSL-018` | `invalid_cron_expression`: corrige la expresión cron entre comillas. |
| `EK-DSL-019` | `invalid_integer`: corrige un ID de arista o un límite de antigüedad, incluido el desbordamiento. |

`22:00-06:00` es un intervalo nocturno válido. Los fallos de parámetros temporales en ejecución (p. ej., objetivos locales ambiguos) utilizan errores de regla como `EK-RULE-002`, no códigos de análisis sintáctico. Consulta [Condiciones temporales](https://docs.execkernel.org/es/guides/time-conditions/) y [Códigos de error](https://docs.execkernel.org/es/reference/error-codes-exceptions/).
