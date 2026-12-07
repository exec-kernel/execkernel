---
title: "Reglas integradas y parámetros de condiciones"
description: "Consulta los nombres de reglas, tipos de parámetros, alias, semántica de comparación y comportamiento ante errores del evaluador predeterminado."
---

El `ConditionEvaluator` predeterminado registra los 15 nombres de regla que se enumeran a continuación. Las condiciones vinculadas a una arista se evalúan como un AND ordenado. Los nombres canónicos de ejecución y los [alias de RuleFactory](#alias-de-importación-de-rulefactory) son distintos.

## Contratos de condición y resultado

Registro plano `conditions[]`:

```json
{
  "edge_id": 10,
  "rule": "context_value",
  "params": {"key": "ready", "operator": "==", "value": true},
  "version": "1.0.0"
}
```

`edge_id` identifica la arista evaluada; el `version` opcional tiene una comprobación de compatibilidad independiente. Consulta [Esquema de definición de grafos](https://docs.execkernel.org/es/reference/graph-schema/).

En la interfaz de regla, la operación es:

```php
public function evaluate(
    array $params,
    Edge $edge,
    SessionState $state,
    ?DateTimeImmutable $now = null,
): ConditionEvaluationResult;
```

`Edge` es la arista propuesta; `SessionState` es el estado propuesto; `$now` es el instante de evaluación (obligatorio para las reglas temporales). `ConditionEvaluationResult`: `allowed: bool`, `rule` que admite null, `reason`, `ekCode` y `context: array`. Los resultados false y los errores que lanzan excepciones son distintos.

La validación integrada rechaza claves desconocidas, valores obligatorios ausentes, tipos incorrectos y alias en conflicto. La evaluación no modifica los parámetros declarados. Los parámetros son valores declarativos escalares, null y arrays anidados, no objetos PHP ni referencias recursivas.

## Reglas de contexto e historial

| Regla | Parámetros obligatorios | Parámetros opcionales / valores predeterminados | Significado |
|---|---|---|---|
| `context_value` | `key`: cadena no vacía ni compuesta solo por espacios; `operator`: cadena admitida; `value`: obligatorio salvo para los operadores de existencia | Sin operador de comparación predeterminado | Compara la clave exacta del contexto con el operando. No recorre rutas separadas por puntos. |
| `visited_node` | `node_id`: entero | `must_be_visited`: booleano, valor predeterminado true | Si el historial de nodos contiene ese ID en algún lugar. La raíz inicial ya cuenta como visitada. |
| `selected_edge` | `edge_id`: entero | `must_be_used`: booleano, valor predeterminado true | Si el historial de aristas contiene esa arista aceptada anteriormente. |

Las reglas de historial comprueban presencia, no cantidad, orden ni antigüedad. Un indicador false exige ausencia. La evaluación precede a la incorporación de la arista/nodo propuestos; exigir que la arista actual haya sido seleccionada bloquea su primer uso.

### Operadores de contexto

Todas las comparaciones salvo `not_exists` requieren que la clave esté presente. En particular, una clave ausente no satisface `!=`, `not_in` ni `not_contains`.

| Operador | Contrato del operando | Coincidencia |
|---|---|---|
| `exists` | `value` innecesario | La clave está presente. |
| `not_exists` | `value` innecesario | La clave está ausente. |
| `==`, `!=` | Cualquier valor declarativo | Igualdad/desigualdad estricta de PHP: importan el valor y el tipo. |
| `>`, `>=`, `<`, `<=` | Valor numérico finito o cadena numérica | Comparación numérica; el valor actual también debe ser finito y numérico. Un valor actual no numérico bloquea. |
| `in`, `not_in` | Una lista, incluida una lista vacía | Pertenencia/no pertenencia estricta del valor actual a `value`. Un mapa asociativo no es una lista de operandos válida. |
| `contains`, `not_contains` | Valor declarativo | Si el valor actual es un array, pertenencia estricta del operando a ese array. Si el valor actual es una cadena, coincidencia de subcadena sensible a mayúsculas y minúsculas con un operando de tipo cadena. |

Para otros tipos del valor actual, `contains` es false y `not_contains` es true, siempre que exista la clave. Un valor actual de tipo cadena con operando de otro tipo tiene el mismo resultado. Un operando de cadena vacía es subcadena de cualquier cadena.

El contexto de sesión impone su propio contrato de entrada antes de evaluar las reglas: **los valores null se rechazan**; los arrays requieren una política de contexto de Core con `allowArrays: true`. La API HTTP desplegada solo admite valores de contexto escalares. Un operando de regla null es un dato declarativo, pero no hace que una clave ausente del contexto sea igual a null.

Los ejemplos utilizan la clave de contexto `x`:

| Contexto | Operador y operando | Resultado |
|---|---|---|
| `{}` | `exists` | false |
| `{}` | `not_exists` | true |
| `{}` | `!= true` | false |
| `{"x": true}` | `== true` | true |
| `{"x": "true"}` | `== true` | false |
| `{}` | `== null` | false |
| `{"x": "12"}` | `> 10` | true |
| `{"x": "twelve"}` | `> 10` | false |
| `{"x": 1}` | `in ["1"]` | false |
| `{"x": ["red", "blue"]}`, arrays habilitados | `contains "blue"` | true |
| `{"x": 7}` | `not_contains "7"` | true |
| `{"x": null}` | Cualquier regla | Se rechaza como contexto no válido antes de evaluar la regla |

Descarga los [casos de contexto completos](https://docs.execkernel.org/examples/reference/rules-condition-parameters/context-cases.json) para consultar los parámetros, motivos de fallo y diagnóstico del rechazo de null.

## Reglas temporales

Las reglas temporales utilizan la zona horaria del evaluador, UTC por defecto, para las fechas de calendario, horas y días de la semana. El motor proporciona un instante de evaluación. Los límites omitidos dejan ese extremo sin restricción, pero un intervalo o ventana sigue requiriendo al menos una restricción real.

| Regla | Parámetros | Semántica y valores predeterminados |
|---|---|---|
| `date_equals` | Cadena obligatoria `value` | Mismo día de calendario local para un valor que solo contiene fecha, o mismo instante para un objetivo absoluto. |
| `date_before` | Mismo contrato de parámetros | Inclusivo: el día/instante actual es menor o igual que el objetivo. |
| `date_after` | Mismo contrato de parámetros | Inclusivo: el día/instante actual es mayor o igual que el objetivo. |
| `absolute` | Al menos una de las cadenas `after`, `before`, `equals` | Conjunción de las comparaciones correspondientes de la familia de fechas. Los límites son inclusivos. |
| `date_range` | Al menos uno de `start_date`, `end_date` | Fechas `YYYY-MM-DD` válidas, inclusivas. Si existen ambas, el inicio no debe superar el fin. |
| `time_range` | Al menos uno de `start_time`, `end_time` | Horas locales `HH:MM` válidas. Minutos completos inclusivos. Inicio/fin ausentes significan 00:00/23:59; un inicio mayor que el fin cruza la medianoche. Los límites iguales seleccionan un minuto. |
| `weekday` | `weekdays`: lista no vacía de nombres completos en inglés de días de la semana | De `monday` a `sunday`, sin distinguir mayúsculas de minúsculas. Utiliza el día de la semana local observado. |
| `session_age` | Al menos uno de los enteros `min`, `max` | Segundos transcurridos no negativos desde `createdAt`, inclusivos. El mínimo no debe superar el máximo; un instante de creación futuro bloquea. |
| `time_window` | Al menos uno de `start_date`, `end_date`, `start_time`, `end_time`, `weekdays`, `min_session_age`, `max_session_age` | Deben cumplirse todas las restricciones proporcionadas, con las reglas correspondientes anteriores. El `window_id` opcional, no vacío ni compuesto solo por espacios, identifica la ventana en las observaciones; no es una restricción en sí mismo. |
| `cron` | `expression`: cadena cron válida | Predicado sobre el minuto local actual. Los segundos no distinguen coincidencias dentro de ese minuto. No programa una operación. |
| `time` | `operator`, `source`, `target` | Comparación de instante o antigüedad transcurrida basada en una fuente, descrita a continuación. |

Los objetivos de cadena de la familia de fechas admiten una fecha de calendario válida, una fecha y hora absoluta o una cadena canónica de segundos Unix con signo. Un `value` que solo contiene fecha compara **días locales completos** en la familia de fechas. Una fecha y hora absoluta sin desplazamiento debe resolverse sin ambigüedad en la zona de evaluación; una hora local repetida o inexistente no es válida. Los desplazamientos explícitos identifican instantes.

Para `time_window`, los campos opcionales no pueden proporcionarse como null en lugar de un límite válido. `weekdays` utiliza nombres completos en los parámetros de regla; TimeDSL traduce sus nombres abreviados. La [referencia de TimeDSL](https://docs.execkernel.org/es/reference/timedsl-syntax/) recoge la gramática, los resultados exactos en los límites y los casos de cambio de horario.

### La regla `time`

`source` es exactamente uno de `now`, `session_start`, `last_transition` o `context[KEY]`. La forma de contexto lee la clave exacta sin espacios en los extremos. Si su valor no se puede resolver como fecha y hora, la regla devuelve un resultado bloqueado con motivo `time_source_unresolved`.

| `operator` | `target` | Comparación |
|---|---|---|
| `before` | Fecha/hora absoluta o entero/cadena de segundos Unix | Fuente estrictamente anterior al objetivo. La igualdad falla. |
| `after` | Igual | Fuente estrictamente posterior al objetivo. La igualdad falla. |
| `between` | Lista de exactamente dos objetivos absolutos que puedan resolverse | Inicio y fin inclusivos. El orden se comprueba con la zona horaria de evaluación efectiva. |
| `older_than` | Segundos enteros no negativos o cadena decimal canónica | `now - source > target`; la igualdad falla. |
| `younger_than` | Igual | `now - source < target`; la igualdad falla. |

Las cadenas de duración utilizan segundos, como `"60"`, no `"1m"`, fracciones decimales ni ceros iniciales redundantes. Un objetivo que solo contiene fecha en `time` se resuelve a la medianoche local, en lugar de comparar un día completo. La utilidad de fecha y hora de bajo nivel también admite un `DateTimeImmutable`; los objetos PHP no son `Condition.params` declarativos.

Fragmento de parámetros con plazo estricto:

```json
{
  "operator": "before",
  "source": "now",
  "target": "2026-12-10T12:15:00+01:00"
}
```

La igualdad falla aquí. En cambio, `time_range` con fin `12:15` incluye las 12:15:59 y `absolute.before` incluye la igualdad.

## Reglas personalizadas y registradas

| Regla | Parámetros obligatorios | Parámetros opcionales / valores predeterminados | Significado |
|---|---|---|---|
| `custom_rule` | `handler`: cadena no vacía ni compuesta solo por espacios | `args` y `sandbox_context`: arrays, valor predeterminado `[]` | El handler debe estar registrado en `customRules`; la ejecución requiere un controlador. |

El controlador recibe el contexto propuesto, arista, nodo actual, instante de evaluación, argumentos y contexto del sandbox. False es un bloqueo por condición; un controlador ausente o fallo de ejecución es un error técnico. Consulta [Reglas personalizadas](https://docs.execkernel.org/es/guides/custom-rules/).

Las implementaciones externas de `RuleInterface` devuelven `ConditionEvaluationResult` y definen su propio esquema de parámetros. `getType(): string` proporciona el nombre. Los nombres no pueden sustituir reglas integradas o registradas; se rechaza el registro durante una operación. Consulta [Contratos de plugins](https://docs.execkernel.org/es/reference/plugin-extension-contracts/).

## Consulta, ejecución y errores

Una consulta de payload evalúa las reglas integradas sin ejecutar handlers personalizados ni implementaciones de reglas externas registradas. Esas reglas normalmente permanecen `pending`; una condición integrada cuyo resultado sea false conocido puede hacer que la arista esté `blocked`. Los parámetros no válidos, un tipo desconocido o un handler personalizado no registrado son errores conocidos y bloquean la consulta en lugar de quedar pendientes. La ausencia de un controlador de sandbox se descubre en la ejecución personalizada efectiva; una consulta pendiente no demuestra que exista.

Una elección valida cada contrato de condición declarado, después evalúa en orden y se detiene ante false. Una consulta previa no es una reserva. Consulta [Condiciones y disponibilidad](https://docs.execkernel.org/es/guides/conditions/).

| Situación | Resultado / diagnóstico en el ámbito de la regla |
|---|---|
| La condición válida se cumple | `allowed: true` |
| Falla la comparación de contexto con la clave presente | `context_value_failed`, `EK-RULE-003` |
| Falla la comparación de contexto con la clave ausente | `context_value_failed`, `EK-SESSION-003` |
| Falla el requisito de historial | `visited_node_failed` o `selected_edge_failed`, `EK-RULE-003` |
| Falla una restricción temporal válida | Motivo específico de la regla, `EK-TIME-001` |
| Tipo de evaluador no admitido | `UnknownRuleTypeException`, `EK-RULE-001` |
| Parámetro de regla integrada no válido | `InvalidRuleFormatException`, `EK-RULE-002`, con `rule`, `field`, `reason` |
| Intervalo temporal incoherente | `TemporalValidationException`, `EK-VALIDATION-001` |
| Nombre de regla del factory no admitido | `ImporterUnsupportedRuleException`, `EK-IMPORT-003` |
| Operando del factory ausente/mal formado o conflicto entre alias comprobados | `ImporterMalformedSchemaException`, `EK-IMPORT-005` |

La carga estricta de grafos puede envolver un error de parámetro en `EK-GRAPH-040` y después en una excepción de estructura del cargador; la carga flexible registra advertencias por estos defectos de parámetros, pero no hace ejecutable la regla no válida. Una consulta expone un motivo de disponibilidad seguro `condition_evaluation_error`. Los rechazos de navegación y las correspondencias SDK y HTTP tienen sus propios contratos en [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/).

## Alias y formas anteriores admitidos

### Alias de parámetros de ejecución

`context_value` admite `op` para `operator`. La familia de fechas admite `date` o `datetime` para `value`. `session_age` admite `min_session_age` y `max_session_age` para `min` y `max`.

Para `visited_node`, `nodeId` es alias de `node_id`; `mustBeVisited` y `expected` son alias de `must_be_visited`. Para `selected_edge`, `edgeId` es alias de `edge_id`; `mustBeUsed` y `expected` son alias de `must_be_used`. Los alias proporcionados deben coincidir en valor y tipo.

### Alias de importación de RuleFactory

`RuleFactory::create(array $rule): Condition` se utiliza en el esquema anidado y la compilación de TimeDSL. Lee `type`, recurre a `rule` si falta, y lee los operandos **junto a ese nombre**. Por ejemplo:

```json
{"type": "contextEquals", "field": "ready", "value": true}
```

Esto genera `{"rule":"context_value","params":{"key":"ready","operator":"==","value":true}}`. Proporcionar los operandos únicamente dentro de `params` no es el contrato de entrada de este factory.

| Nombres del factory | Regla / operador generado |
|---|---|
| `contextValue`, `context_value` | `context_value`; requiere operador explícito |
| `contextEquals`, `context_equals` | `context_value`, `==` |
| `contextNotEquals`, `context_not_equals` | `context_value`, `!=` |
| `contextGreaterThan`, `context_greater_than` | `context_value`, `>` |
| `contextGreaterOrEqual`, `context_greater_or_equal`, `contextGreaterThanOrEqual`, `context_greater_than_or_equal` | `context_value`, `>=` |
| `contextLessThan`, `context_less_than` | `context_value`, `<` |
| `contextLessOrEqual`, `context_less_or_equal`, `contextLessThanOrEqual`, `context_less_than_or_equal` | `context_value`, `<=` |
| `contextIn`/`context_in`, `contextNotIn`/`context_not_in` | `in`, `not_in` respectivamente |
| `contextContains`/`context_contains`, `contextNotContains`/`context_not_contains` | `contains`, `not_contains` respectivamente |
| `contextExists`/`context_exists`, `contextNotExists`/`context_not_exists` | `exists`, `not_exists` respectivamente |
| `visitedNode`, `visited_node` | `visited_node` |
| `selectedEdge`, `selected_edge` | `selected_edge` |
| `time`, `timeCondition`, `time_condition` | `time` |
| `timeWindow`, `time_window` | `time_window` |
| `dateRange`, `date_range`; `timeRange`, `time_range` | `date_range`; `time_range` |
| `weekday`, `weekday_rule`, `weekday_rules` | `weekday` |
| `sessionAge`, `session_age` | `session_age` |
| `absolute`, `absolute_datetime`, `absolute_datetime_rule` | `absolute` |
| `cron`, `cron_expression` | `cron` |
| `custom`, `custom_rule` | `custom_rule` |
| `authz`, `authz_policy`, `authzPolicy`, `authzPolicies` | `authz_policy`, que **no es una regla del evaluador predeterminado** |

Los operandos de contexto del factory admiten `key`/`field`, `operator`/`op` y `value`. Un operador proporcionado a un alias específico de una comparación debe coincidir con su operador implícito. Los alias de existencia no requieren `value`; el factory emite null para un operando omitido.

Las demás correspondencias de operandos del factory son:

| Familia | Alias de operandos del factory |
|---|---|
| Historial | `nodeId`/`node`/`node_id`, o `edgeId`/`edge`/`edge_id`; los alias de indicadores booleanos enumerados arriba. |
| `time` | `operator`/`op`, `source`, `target`; `between` puede construir un objetivo ausente/null a partir de las cadenas `from` y `to`. |
| `time_window` | `start_date`/`startDate`/`from`; `end_date`/`endDate`/`to`; `start_time`/`startTime`; `end_time`/`endTime`; `weekdays`; `min_session_age`/`minSessionAge`/`min`; `max_session_age`/`maxSessionAge`/`max`; `window_id`. |
| `date_range`, `time_range` | Límites correspondientes en snake_case o `startDate`/`endDate`, `startTime`/`endTime`. |
| `session_age` | `min`/`min_session_age`/`minSessionAge`; alias correspondientes de `max`. |
| `absolute` | `after`/`start_date`/`startDate`; `before`/`end_date`/`endDate`; `equals`. |
| `cron` | `expression`/`cron`. |
| `custom_rule` | `handler`, `args` y `sandbox_context` opcionales estos últimos. |
| Normalización de autorización | `policy` (alternativas `policy_id`, `policyId`, `id`) o `policies`; `roles`, `actions`, `resource`, `effect`, `conditions` opcionales. Una extensión debe implementar su significado. |

`weekday` utiliza `weekdays` directamente. El factory admite `version` opcional o el antiguo `rule.version` como cadena semver numérica no vacía ni compuesta solo por espacios. Los alias reconocidos que se comprueban como grupo deben coincidir; el factory copia los operandos admitidos, mientras que la validación posterior de reglas establece su validez semántica.

No hay casos del factory para `date_equals`, `date_before` ni `date_after`: utiliza su forma canónica de condición o la familia `absolute` del factory. A la inversa, generar `authz_policy` no instala una implementación de autorización. Su importación estricta y su uso en ejecución requieren la extensión correspondiente. No copies alias del factory directamente a campos canónicos `rule` suponiendo que el evaluador los traducirá.
