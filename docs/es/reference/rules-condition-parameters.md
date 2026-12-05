---
title: "Reglas integradas y parámetros de condiciones"
description: "Consulta los nombres del evaluador predeterminado, los tipos de parámetros, los aliases, las comparaciones y los errores."
---

Una condición asocia un nombre de regla y sus parámetros a una arista. La regla consulta el contexto de sesión, el historial de navegación o el instante de evaluación y devuelve si la condición se cumple. Las condiciones de una misma arista forman un AND ordenado: todas deben cumplirse para aceptar la elección.

El `ConditionEvaluator` predeterminado registra los **15 nombres** del catálogo siguiente. Son los nombres para objetos `Condition` canónicos, registros `conditions` de un grafo plano y la forma `when condition` de FlowDSL. `RuleFactory` acepta otro conjunto de aliases de importación, documentado después; esos aliases no se convierten automáticamente en nombres de regla del runtime.

## Contratos de condición y resultado

Una condición de grafo plano tiene esta forma. Pertenece al array `conditions` de un grafo completo:

```json
{
  "edge_id": 10,
  "rule": "context_value",
  "params": {"key": "ready", "operator": "==", "value": true},
  "version": "1.0.0"
}
```

El `edge_id` exterior identifica la elección que se comprueba. `params` pertenece a la regla seleccionada; `version` es opcional y tiene una comprobación de compatibilidad separada. El [esquema de grafo](https://docs.execkernel.org/es/reference/graph-schema/) recoge los requisitos del registro.

En la interfaz de regla, la operación es:

```php
public function evaluate(
    array $params,
    Edge $edge,
    SessionState $state,
    ?DateTimeImmutable $now = null,
): ConditionEvaluationResult;
```

Es una firma, no un programa independiente. `Edge` es la elección candidata, `SessionState` es el estado utilizado y `$now` es el instante explícito que pasa el evaluador. Las reglas temporales lo requieren. `ConditionEvaluationResult` contiene `allowed: bool`, los campos nullable `rule`, `reason`, `ekCode` y un array `context`. Un resultado false normal es distinto de una regla inválida que lanza una excepción.

En las reglas integradas, la validación rechaza claves desconocidas, valores obligatorios ausentes, tipos incorrectos y aliases contradictorios. Normaliza una copia local para evaluar; no reescribe los parámetros declarados del grafo. Los parámetros son arrays declarativos: escalares, null y arrays anidados, sin objetos PHP ni referencias recursivas.

## Reglas de contexto e historial

| Regla | Parámetros obligatorios | Opcionales y valores por defecto | Significado |
|---|---|---|---|
| `context_value` | `key`: cadena con contenido; `operator`: cadena admitida; `value`: obligatorio salvo en operadores de existencia | `op` es alias de `operator`; no hay operador de comparación por defecto | Compara la clave exacta de contexto con el operando. No recorre rutas con puntos. |
| `visited_node` | `node_id`: entero | `must_be_visited`: booleano, true por defecto | Comprueba si el historial de nodos contiene ese ID en cualquier posición. La raíz inicial ya cuenta como visitada. |
| `selected_edge` | `edge_id`: entero | `must_be_used`: booleano, true por defecto | Comprueba si el historial contiene esa arista aceptada anteriormente. |

En `visited_node`, `nodeId` es alias de `node_id`; `mustBeVisited` y `expected` lo son de `must_be_visited`. En `selected_edge`, `edgeId` es alias de `edge_id`; `mustBeUsed` y `expected` lo son de `must_be_used`. Los aliases suministrados deben coincidir en valor y tipo.

Las reglas de historial comprueban presencia, no cantidad, orden ni antigüedad. Un flag false exige ausencia. La evaluación ocurre antes de añadir la arista candidata y su destino al historial: una regla que exija haber elegido la arista actual no acepta su primer uso. [Reglas basadas en contexto e historial](https://docs.execkernel.org/es/execution/context-history-rules/) desarrolla esta distinción.

### Operadores de contexto

Todas las comparaciones salvo `not_exists` requieren que la clave exista. En particular, una clave ausente no satisface `!=`, `not_in` ni `not_contains`.

| Operador | Contrato del operando | Coincidencia |
|---|---|---|
| `exists` | No necesita `value` | La clave existe. |
| `not_exists` | No necesita `value` | La clave no existe. |
| `==`, `!=` | Cualquier valor declarativo | Igualdad/desigualdad estricta de PHP: importan el valor y el tipo. |
| `>`, `>=`, `<`, `<=` | Valor numérico finito o cadena numérica | Comparación numérica; el valor actual también debe ser numérico y finito. Un valor actual no numérico bloquea. |
| `in`, `not_in` | Lista, incluso vacía | Pertenencia/no pertenencia estricta del valor actual a `value`. Un mapa asociativo no es una lista de operandos válida. |
| `contains`, `not_contains` | Valor declarativo | Si el valor actual es un array, pertenencia estricta del operando a ese array. Si es cadena, búsqueda de subcadena que distingue mayúsculas, con un operando cadena. |

Con otros tipos actuales, `contains` devuelve false y `not_contains`, true, siempre que la clave exista. Lo mismo ocurre con una cadena actual y un operando de otro tipo. La cadena vacía es subcadena de cualquier cadena.

El contexto de sesión impone su propio contrato antes de evaluar: **rechaza valores null** y los arrays requieren una política del core con `allowArrays: true`. La API HTTP desplegable sólo acepta valores escalares de contexto. Un operando null es un dato declarativo válido de regla, pero no hace que una clave ausente compare igual a null.

Estos casos utilizan la clave de contexto `x`:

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
| `{"x": null}` | Cualquier regla | Contexto inválido, rechazado antes de evaluar |

Los [casos de contexto completos](../../examples/reference/rules-condition-parameters/context-cases.json) incluyen los parámetros de las condiciones, los motivos de fallo normal y el diagnóstico del null rechazado.

## Reglas temporales

Las reglas temporales utilizan la zona del evaluador, UTC por defecto, para fechas del calendario, horas y días de la semana. El motor aporta el instante de evaluación. Un límite omitido deja ese lado sin restringir, pero un rango o ventana requiere al menos una restricción real.

| Regla | Parámetros | Semántica y valores por defecto |
|---|---|---|
| `date_equals` | `value` cadena obligatorio; aliases `date`, `datetime` | Mismo día local para una fecha sin hora, o mismo instante para un objetivo absoluto. |
| `date_before` | Mismo contrato de parámetros | Inclusivo: el día/instante actual es menor o igual al objetivo. |
| `date_after` | Mismo contrato de parámetros | Inclusivo: el día/instante actual es mayor o igual al objetivo. |
| `absolute` | Al menos una cadena `after`, `before` o `equals` | Conjunción de las comparaciones correspondientes de fecha. Los límites son inclusivos. |
| `date_range` | Al menos `start_date` o `end_date` | Fechas válidas `YYYY-MM-DD`, inclusivas. Si existen ambas, el inicio no puede superar el final. |
| `time_range` | Al menos `start_time` o `end_time` | Horas locales válidas `HH:MM`. Incluye los minutos completos. Sin inicio/final utiliza 00:00/23:59; inicio mayor que final cruza medianoche. Límites iguales seleccionan un minuto. |
| `weekday` | `weekdays`: lista no vacía de nombres completos en inglés | De `monday` a `sunday`, sin distinguir mayúsculas. Utiliza el día local observado. |
| `session_age` | Al menos `min` o `max`, enteros | Segundos no negativos desde `createdAt`, inclusivos. Aliases: `min_session_age`, `max_session_age`. Min no puede superar max; una creación futura bloquea. |
| `time_window` | Al menos `start_date`, `end_date`, `start_time`, `end_time`, `weekdays`, `min_session_age` o `max_session_age` | Todas las restricciones deben cumplirse, con las reglas anteriores. `window_id` es una cadena opcional con contenido que identifica la ventana en las observaciones; no es una restricción por sí misma. |
| `cron` | `expression`: cadena cron válida | Predicado sobre el minuto local actual. Los segundos no distinguen coincidencias dentro del minuto. No programa una operación. |
| `time` | `operator`, `source`, `target` | Comparación de instantes o edad transcurrida con una fuente, descrita a continuación. |

Los objetivos cadena de la familia de fechas admiten una fecha del calendario válida, una fecha-hora absoluta o una cadena canónica de segundos Unix con signo. Un `value` que sólo contiene fecha compara **días locales completos**. Una fecha-hora absoluta sin offset debe resolver sin ambigüedad en la zona de evaluación; una hora local repetida o inexistente es inválida. Los offsets explícitos identifican instantes.

En `time_window`, los campos opcionales no pueden suministrarse como null en lugar de un límite válido. `weekdays` utiliza nombres completos en los parámetros; TimeDSL traduce sus nombres abreviados. La [referencia de TimeDSL](https://docs.execkernel.org/es/reference/timedsl-syntax/) recoge la gramática, resultados en fronteras fijas y casos de cambio de horario.

### La regla `time`

`source` es exactamente `now`, `session_start`, `last_transition` o `context[KEY]`. La forma de contexto lee la clave exacta tras quitar espacios en sus extremos. Si el valor no resuelve a una fecha-hora, devuelve un bloqueo con motivo `time_source_unresolved`.

| `operator` | `target` | Comparación |
|---|---|---|
| `before` | Fecha/hora absoluta o segundos Unix como entero/cadena | La fuente es estrictamente anterior al objetivo. La igualdad falla. |
| `after` | Lo mismo | La fuente es estrictamente posterior al objetivo. La igualdad falla. |
| `between` | Lista de exactamente dos objetivos absolutos resolubles | Inicio y final inclusivos. El orden se comprueba con la zona de evaluación real. |
| `older_than` | Segundos enteros no negativos o cadena decimal canónica | `now - source > target`; la igualdad falla. |
| `younger_than` | Lo mismo | `now - source < target`; la igualdad falla. |

Las cadenas de duración expresan segundos, como `"60"`, no `"1m"`, fracciones decimales ni ceros iniciales redundantes. Un objetivo sin hora en `time` resuelve a la medianoche local; no compara un día completo. El helper de fecha-hora también admite directamente un `DateTimeImmutable`; los objetos PHP no son parámetros declarativos de `Condition`.

Este fragmento de parámetros describe un plazo estricto:

```json
{
  "operator": "before",
  "source": "now",
  "target": "2026-12-10T12:15:00+01:00"
}
```

Falla exactamente en ese instante. En comparación, `time_range` con `end_time: "12:15"` incluye las 12:15:59, y `absolute` con un objetivo `before` incluye la igualdad. Elige la regla cuya frontera necesita tu aplicación.

## Reglas personalizadas y registradas

La decimoquinta regla integrada es `custom_rule`. Requiere `handler` como cadena con contenido; `args` y `sandbox_context` son arrays opcionales con valor por defecto `[]`. El nombre del handler debe estar registrado en el mapa `customRules` del evaluador y su ejecución necesita un driver de sandbox.

El wrapper pasa al driver el contexto actual, la arista candidata, el nodo actual, el timestamp de evaluación, los argumentos y el contexto del sandbox. Un resultado false del handler es un bloqueo normal; un driver ausente o un fallo de ejecución es un error. [Evaluación de reglas personalizadas](https://docs.execkernel.org/es/execution/custom-rule-evaluation/) desarrolla el contrato de integración.

Otra forma de extensión PHP implementa `RuleInterface`, publica su nombre mediante `getType(): string` y devuelve `ConditionEvaluationResult`. Los tipos externos registrados definen su propio esquema de parámetros. El registro no puede sustituir una regla integrada ni otro nombre registrado, ni realizarse durante una operación del runtime. Véase [Manifiestos de plugins y contratos de extensión](https://docs.execkernel.org/es/reference/plugin-extension-contracts/).

## Aliases de importación de RuleFactory

`RuleFactory::create(array $rule): Condition` se utiliza en el esquema anidado y en la compilación de TimeDSL. Lee `type`, con `rule` como alternativa, y los operandos **al mismo nivel que el nombre**. Por ejemplo:

```json
{"type": "contextEquals", "field": "ready", "value": true}
```

Produce `{"rule":"context_value","params":{"key":"ready","operator":"==","value":true}}`. Suministrar los operandos únicamente dentro de `params` no cumple el contrato de entrada de esta factoría.

| Nombres de la factoría | Regla y operador emitidos |
|---|---|
| `contextValue`, `context_value` | `context_value`; operador explícito obligatorio |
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

Los operandos de contexto aceptan `key`/`field`, `operator`/`op` y `value`. Un operador suministrado a un alias de comparación específica debe coincidir con el operador que implica. Los aliases de existencia no requieren `value`; la factoría emite null si se omite.

Las demás correspondencias de operandos de la factoría son:

| Familia | Aliases de operandos de la factoría |
|---|---|
| Historial | `nodeId`/`node`/`node_id`, o `edgeId`/`edge`/`edge_id`; los aliases de flags booleanos indicados arriba. |
| `time` | `operator`/`op`, `source`, `target`; `between` puede construir un target ausente/null con las cadenas `from` y `to`. |
| `time_window` | `start_date`/`startDate`/`from`; `end_date`/`endDate`/`to`; `start_time`/`startTime`; `end_time`/`endTime`; `weekdays`; `min_session_age`/`minSessionAge`/`min`; `max_session_age`/`maxSessionAge`/`max`; `window_id`. |
| `date_range`, `time_range` | Sus límites snake_case o `startDate`/`endDate`, `startTime`/`endTime`. |
| `session_age` | `min`/`min_session_age`/`minSessionAge`; los aliases equivalentes de `max`. |
| `absolute` | `after`/`start_date`/`startDate`; `before`/`end_date`/`endDate`; `equals`. |
| `cron` | `expression`/`cron`. |
| `custom_rule` | `handler`, `args` opcional y `sandbox_context` opcional. |
| Normalización de autorización | `policy` (alternativas `policy_id`, `policyId`, `id`) o `policies`; `roles`, `actions`, `resource`, `effect`, `conditions` opcionales. Una extensión debe implementar su significado. |

`weekday` utiliza directamente `weekdays`. La factoría admite `version` o el antiguo `rule.version` como cadena semver numérica no vacía. Los aliases reconocidos que se comprueban como grupo deben coincidir; la factoría copia los operandos admitidos y la validación posterior determina su validez semántica.

La factoría no tiene casos para `date_equals`, `date_before` ni `date_after`: utiliza sus condiciones canónicas o la familia `absolute` de la factoría. Por otra parte, producir `authz_policy` no instala una implementación de autorización. Su importación estricta y su uso en ejecución necesitan la extensión correspondiente. No copies aliases de la factoría a campos `rule` canónicos suponiendo que el evaluador los traducirá.

## Consulta, ejecución y errores

Una consulta de payload evalúa las reglas integradas sin ejecutar handlers personalizados ni implementaciones externas registradas. Estas reglas normalmente permanecen `pending`; una condición integrada cuyo resultado sea false puede bloquear la arista. Los parámetros inválidos, un tipo desconocido o un handler personalizado sin registrar son errores conocidos y bloquean la consulta en lugar de quedar pendientes. La ausencia del driver de sandbox se descubre al ejecutar la regla personalizada; una consulta pendiente no demuestra que exista.

La elección real valida todos los contratos de las condiciones antes de ejecutar sus implementaciones, después evalúa en orden y se detiene ante un resultado false. La aplicación debe seguir llamando a `choose()`; la disponibilidad mostrada no reserva la arista. Véase [Evaluación de condiciones y disponibilidad de aristas](https://docs.execkernel.org/es/execution/condition-evaluation/).

| Situación | Resultado o diagnóstico de la regla |
|---|---|
| Condición válida satisfecha | `allowed: true` |
| Comparación de contexto fallida con clave existente | `context_value_failed`, `EK-RULE-003` |
| Comparación de contexto fallida con clave ausente | `context_value_failed`, `EK-SESSION-003` |
| Requisito de historial incumplido | `visited_node_failed` o `selected_edge_failed`, `EK-RULE-003` |
| Restricción temporal válida incumplida | Motivo específico de la regla, `EK-TIME-001` |
| Tipo no disponible en el evaluador | `UnknownRuleTypeException`, `EK-RULE-001` |
| Parámetro integrado inválido | `InvalidRuleFormatException`, `EK-RULE-002`, con `rule`, `field`, `reason` |
| Rango temporal incoherente | `TemporalValidationException`, `EK-VALIDATION-001` |
| Nombre no admitido por la factoría | `ImporterUnsupportedRuleException`, `EK-IMPORT-003` |
| Operando ausente/mal formado o conflicto de aliases comprobados por la factoría | `ImporterMalformedSchemaException`, `EK-IMPORT-005` |

La carga estricta puede envolver un error de parámetro en `EK-GRAPH-040` y después en una excepción de estructura del loader. La carga flexible registra advertencias sobre esos defectos, pero no hace ejecutable la regla inválida. Una consulta expone el motivo seguro de disponibilidad `condition_evaluation_error`. El rechazo de navegación y las correspondencias SDK/HTTP tienen sus propios contratos envolventes en [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/).
