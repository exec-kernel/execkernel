---
title: "Referencia de sintaxis de TimeDSL"
description: "Consulta las cláusulas temporales, las reglas compiladas, las fechas de referencia explícitas, las zonas y los resultados en las fronteras."
---

TimeDSL compila cláusulas temporales en condiciones del grafo. Una cláusula puede restringir una fecha del calendario, un minuto de la hora local, un día de la semana o la edad de la sesión. La compilación produce datos; la evaluación posterior los compara con el instante suministrado al motor.

Dentro de [FlowDSL](https://docs.execkernel.org/es/reference/flowdsl-syntax/), asocia un bloque a una arista con `when time { ... }`. `TimeDslParser` también puede compilar un cuerpo o un bloque con prefijo de arista. Ni un bloque temporal ni un predicado cron programan una llamada al motor. Tu aplicación decide cuándo consultar o elegir una arista.

## Entradas del parser

Estos métodos pertenecen a `ExecKernel\Infrastructure\Importer\TimeDslParser`.

| Firma | Entrada y resultado |
|---|---|
| `__construct(?string $referenceDate = null)` | Referencia opcional `YYYY-MM-DD` válida para `only.today`. Se rechaza una fecha suministrada que sea inválida. |
| `compile(array $lines): array` | Une las líneas de texto. Un cuerpo sin envoltura devuelve una lista de reglas. Exactamente un bloque `edge INT time { ... }` devuelve `[{"edge_id": INT, "rules": [...]}]`. |
| `compileInline(string $expression, ?string $referenceDate = null): ?array` | Compila `time { ... }` a una lista de reglas. La referencia del argumento prevalece sobre la del constructor. Devuelve null si la expresión no comienza por la palabra `time`; un intento de bloque temporal mal formado lanza una excepción. |
| `isBlockStart(string $line): bool` | Reconoce un intento de cabecera `edge ... time`, incluido un ID mal formado que la compilación debe rechazar. |

Los IDs de arista del formato independiente son enteros con signo dentro del rango de PHP. El parser no los resuelve contra un grafo. La asociación con una arista y la validación de referencias pertenecen a la superficie que importa el bloque.

## Catálogo completo de cláusulas

Las palabras clave y las abreviaturas de días no distinguen mayúsculas y minúsculas. Separa las cláusulas con saltos de línea o punto y coma. Se admiten comentarios `//` y `/* ... */` fuera de las expresiones cron entre comillas. Se rechazan los bloques anidados y el contenido posterior a un bloque cerrado.

La tabla muestra los registros intermedios que devuelve el parser. `type` identifica la regla y los demás campos son operandos. La importación los convierte a `{"rule": TYPE, "params": {...}}` y aporta la arista que los contiene.

| Cláusula | Regla intermedia y operandos | Restricción |
|---|---|---|
| `between DATE and DATE` | `time_window`: `start_date`, `end_date` | Fechas válidas; inicio no posterior al final. Incluye ambos días. |
| `hours HH:MM-HH:MM` | `time_window`: `start_time`, `end_time` | Horas válidas. Si el inicio supera el final, cruza medianoche; si coinciden, selecciona un minuto. |
| `weekdays mon,wed,fri` | `time_window`: `weekdays: ["monday","wednesday","friday"]` | Una o varias abreviaturas distintas de `mon,tue,wed,thu,fri,sat,sun`. Los nombres completos no son abreviaturas de TimeDSL. |
| `session.age MIN-MAX` | `time_window`: `min_session_age`, `max_session_age` | Segundos enteros no negativos, sin ceros iniciales salvo `0`; min no puede superar max. Incluye ambos límites. |
| `after TARGET` | `absolute`: `after` | Fecha del calendario o fecha-hora absoluta admitida; límite inferior inclusivo. |
| `before TARGET` | `absolute`: `before` | Fecha del calendario o fecha-hora absoluta admitida; límite superior inclusivo. |
| `only.today` | `time_window`: `start_date` y `end_date` iguales | Requiere una fecha de referencia explícita para la compilación. |
| `cron "EXPRESSION"` | `cron`: `expression` | Expresión no vacía entre comillas aceptada por `CronExpression::isValidExpression()`. |

Cada tipo de cláusula puede aparecer como máximo una vez por bloque. `only.today` y `between` ocupan el mismo lugar de calendario, por lo que no pueden coexistir. `after` y `before` son tipos distintos y pueden coexistir. Repetir `hours` después de cron sigue siendo una duplicación.

### Formatos de los literales

| Literal | Escritura admitida |
|---|---|
| Fecha del calendario | Exactamente `YYYY-MM-DD`, con una fecha real. |
| Hora | Exactamente `HH:MM`, desde `00:00` hasta `23:59`. |
| Objetivo absoluto | `YYYY-MM-DD`, o fecha seguida de `T` o un espacio, `HH:MM`, `:SS` opcional y `Z` u offset `HH:MM` con signo opcionales. Los segundos van de 00 a 59. |
| Límite de edad | Segundos enteros decimales dentro del rango de PHP. No se admiten unidades como `5m` ni fracciones decimales. |
| Expresión cron | Expresión con comillas dobles, normalmente de cinco campos: minuto, hora, día del mes, mes y día de la semana. El parser cron incluido también reconoce `@yearly`, `@annually`, `@monthly`, `@weekly`, `@daily`, `@midnight` y `@hourly`. |

Los literales de fecha y hora se escriben sin comillas en las cláusulas temporales. Las expresiones relativas de PHP, como `tomorrow`, y los marcadores `TODAY` sin resolver no sustituyen a una fecha válida. Un offset define un instante; no configura la zona de evaluación de horas recurrentes ni días de la semana.

## Orden de compilación y conjunción

Las cláusulas consecutivas de calendario, hora, día de semana y edad de sesión se acumulan en una `time_window`. Una cláusula `after`, `before` o `cron` emite la ventana acumulada y añade su propia regla. Las cláusulas de ventana posteriores comienzan otro registro. Todas las condiciones resultantes siguen formando una conjunción.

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
| 1 | `time_window` | Fechas del 10 al 12 de diciembre |
| 2 | `absolute` | Instante límite inferior inclusivo |
| 3 | `time_window` | Horas 08:30–12:15 y jueves/viernes |
| 4 | `cron` | Cada cuarto de hora local |
| 5 | `time_window` | Edad de sesión desde 0 hasta 90 segundos |

Es una conjunción, no cinco ventanas alternativas. Los [casos temporales descargables](../../examples/reference/timedsl-syntax/timedsl-cases.json) incluyen los registros completos compilados de este bloque, cada cláusula individual y los resultados con instantes fijos que aparecen más abajo.

## Referencia de compilación y tiempo de evaluación

Tres entradas tienen funciones distintas:

| Entrada | Dónde se suministra | Qué controla |
|---|---|---|
| Fecha de referencia de compilación | Constructor de `TimeDslParser` o argumento de `compileInline()` | Resuelve `only.today` a un día fijo. |
| Reloj y zona de importación | `SchemaImporter(clock: ..., timezoneId: ...)` | En FlowDSL, convierte el reloj suministrado a la zona de importación y pasa su fecha al parser temporal. |
| Instante y zona de evaluación | `TimeProvider` del motor/`timestamp` de la operación y `DateTimeEvaluator` | Determina el instante observado y su interpretación local de calendario/hora al evaluar. La zona por defecto del evaluador es UTC. |

Por ejemplo, esta compilación no depende de la fecha actual del equipo:

```php
use ExecKernel\Infrastructure\Importer\TimeDslParser;

$rules = (new TimeDslParser('2026-12-10'))->compileInline(
    'time { only.today }',
);
```

Devuelve `[{"type":"time_window","start_date":"2026-12-10","end_date":"2026-12-10"}]`. El 11 de diciembre en la zona de evaluación, la condición falla. Exportar y reimportar el grafo compilado conserva esa fecha fija.

En una importación completa de FlowDSL, el instante explícito `2026-12-09T23:30:00Z` con `timezoneId: 'Europe/Madrid'` resuelve `only.today` a `2026-12-10`. Configurar la zona de importación no configura el `DateTimeEvaluator` del motor. Sin referencia del parser ni reloj explícito de importación, `only.today` falla con `EK-DSL-015`.

## Fronteras exactas

Las siguientes observaciones utilizan `DateTimeEvaluator('Europe/Madrid')` y los instantes explícitos indicados.

| Cuerpo TimeDSL | Instante de evaluación | Resultado |
|---|---|---|
| `hours 08:30-12:15` | `2026-12-10T08:29:59+01:00` | Bloqueado |
| Mismo cuerpo | `2026-12-10T08:30:00+01:00` | Permitido |
| Mismo cuerpo | `2026-12-10T12:15:59+01:00` | Permitido: incluye todo el minuto final |
| Mismo cuerpo | `2026-12-10T12:16:00+01:00` | Bloqueado |
| `after 2026-12-10T08:30:00+01:00` | Exactamente ese instante | Permitido |
| `before 2026-12-10` | `2026-12-10T23:59:59+01:00` | Permitido: el objetivo es un día civil |
| Mismo cuerpo | `2026-12-11T00:00:00+01:00` | Bloqueado |
| `hours 22:00-06:00; weekdays mon` | `2026-12-07T23:00:00+01:00` | Permitido |
| Mismo cuerpo | `2026-12-08T01:00:00+01:00` | Bloqueado: el día local observado es martes |

Un rango nocturno no asigna la madrugada al día de la semana anterior. Las fechas y los días de semana describen el día local actual.

`session.age 30-90` permite edades de 30 y 90 segundos, y bloquea 29 y 91. La edad mide los segundos transcurridos desde `createdAt`; una fecha de creación futura no puede satisfacerla. Esta condición no configura la expiración de la sesión.

**`after`/`before` de TimeDSL son inclusivos porque compilan a `absolute`.** La regla integrada `time` utiliza operadores `after`/`before` estrictos sobre su fuente seleccionada: la igualdad falla. Utiliza su forma completa de parámetros cuando necesites «estrictamente antes de este instante». Véase la [referencia de reglas](https://docs.execkernel.org/es/reference/rules-condition-parameters/).

## Cambios de horario

Las ventanas recurrentes y cron comparan el **minuto observado del calendario local**. Durante el cambio de hora de Madrid del 25 de octubre de 2026, estos instantes están separados por una hora, pero muestran la misma hora local:

| Expresión | Primera ocurrencia | Segunda ocurrencia | Resultado |
|---|---|---|---|
| `time { hours 02:15-02:45 }` | `2026-10-25T02:30:00+02:00` | `2026-10-25T02:30:00+01:00` | Ambas permitidas |
| `time { cron "30 2 * * *" }` | Mismo primer instante | Mismo segundo instante | Ambas permitidas |

Una condición cron no recuerda una coincidencia anterior ni proporciona ejecución una sola vez al día. En un salto de primavera, un minuto local ausente no tiene un instante real en el que pueda coincidir.

Los objetivos absolutos sin offset tienen otro requisito: deben resolver a **exactamente un instante** en la zona de evaluación. En Madrid, `2026-10-25T02:30:00` es ambiguo y `2026-03-29T02:30:00` no existe. Ambos fallan la validación de parámetros temporales al evaluar. La compilación de TimeDSL comprueba su escritura sin inventar una zona, de modo que compilar correctamente no demuestra que resuelvan en la zona final.

Utiliza `2026-10-25T02:30:00+02:00` o `2026-10-25T02:30:00+01:00` para seleccionar la ocurrencia deseada. El offset explícito identifica el instante aunque se repita su hora local.

## Errores y formas inválidas

`TimeDslException` aporta `ekCode` y `reason` en su contexto; algunos motivos añaden el valor, la cláusula o los límites que causaron el error.

| Código | Motivo habitual y corrección |
|---|---|
| `EK-DSL-002` | `invalid_block_header`: corrige `time { ... }` o la cabecera independiente de arista. |
| `EK-DSL-003` | `missing_closing_brace`: cierra el bloque. |
| `EK-DSL-006` | `invalid_date_range`: ordena los extremos del calendario. |
| `EK-DSL-008` | `invalid_weekday`: utiliza abreviaturas admitidas y distintas. |
| `EK-DSL-009` | `invalid_session_age_range`: min no puede superar max. |
| `EK-DSL-010` | `invalid_expression`: cláusula no admitida, bloque anidado, comillas o comentario sin cerrar. |
| `EK-DSL-011` | `invalid_date`: utiliza una fecha o fecha-hora absoluta válida. |
| `EK-DSL-012` | `invalid_time`: corrige horas, minutos, segundos o componentes del offset. |
| `EK-DSL-014` | `duplicate_clause`: elimina el tipo repetido, incluido el lugar compartido del calendario. |
| `EK-DSL-015` | `missing_reference_date` o `unresolved_today_marker`: aporta una referencia explícita y conserva las fechas compiladas. |
| `EK-DSL-016` | `trailing_block_input`: procesa exactamente un bloque. |
| `EK-DSL-017` | `empty_time_block`: incluye al menos una cláusula real. |
| `EK-DSL-018` | `invalid_cron_expression`: corrige la expresión cron entre comillas. |
| `EK-DSL-019` | `invalid_integer`: corrige el ID de arista o límite de edad, incluido un desbordamiento. |

Un rango horario invertido como `22:00-06:00` es sintaxis nocturna válida, no un error de fechas invertidas. Los fallos de parámetros en ejecución, como un objetivo absoluto local ambiguo, utilizan diagnósticos de reglas —incluido `EK-RULE-002`— en lugar de códigos de análisis TimeDSL. La [guía de condiciones temporales](https://docs.execkernel.org/es/execution/temporal-conditions/) desarrolla la configuración del motor y el uso desde tu aplicación; [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/) recoge los límites de cada contrato de error.
