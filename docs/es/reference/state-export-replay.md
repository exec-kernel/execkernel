---
title: Contratos de exportación de estado y replay
description: StateExport, trazas de debug completas, ventanas de inspección, entradas de replay, niveles de evidencia y resultados de divergencia.
---

Elige el artefacto según la evidencia que contiene. Una exportación de estado describe la sesión y su recorrido registrado. Una traza de debug completa aporta evidencia por paso para reconstruirla. La reevaluación compara elecciones históricas seleccionadas con un grafo destino bajo un tiempo controlado.

Esta referencia cubre `ExecKernel\Application\StateExport\StateExporter` y los tipos de `ExecKernel\Replay`. El procedimiento de diagnóstico se explica en [Replay determinista, comparativo y parcial](https://docs.execkernel.org/es/state/replay/).

## Artefacto y operación admitida

| Artefacto | Evidencia | Operación admitida |
| --- | --- | --- |
| StateExport, `export_version: "1.0.0"` | Nodo y contexto actuales, IDs de nodos visitados y aristas usadas; timeline y configuración temporal opcionales aportados. | Inspección. Con un reloj fijo explícito y un recorrido completo, construcción de un escenario de reevaluación. No recupera valores de contexto anteriores. |
| Traza de debug, `version: "1.0"`, `export_scope: "full_trace"` | Estado inicial, pasos consecutivos con disponibilidad, resultados de condiciones, cambios de contexto y tiempos; límite final opcional. | Reconstrucción estricta y selección de un intervalo de comparación con su prefijo real. |
| Exportación de debug con `export_scope: "inspection_window"` | Pasos originales seleccionados y metadatos de ventana. Sus límites inicial y final siguen perteneciendo a la traza de origen completa. | Inspección de ese segmento. Se rechaza como nueva traza completa. |
| `ReplayRequest` | Entrada tipada, modo, referencias a grafos, evidencia inicial y objetos `ReplayStep`. | `ReplayEngine::replay(): ReplayResult`. |
| `ReplayResult` | Estado reconstruido o reevaluado, nivel de evidencia, historial e informe de divergencias. | Interpretación de lo comprobado, intentado y comparado. Es un objeto de resultado PHP, no un schema de respuesta HTTP. |

Descarga [un StateExport](../../examples/reference/state-export-replay-export.json), [la traza de debug completa](../../examples/reference/state-export-replay-trace.json), [su ventana de inspección](../../examples/reference/state-export-replay-window.json) y [los ejemplos de propiedades del resultado](../../examples/reference/state-export-replay-result.json). La traza es un fixture explícito de dos pasos: `10 → 20 → 30` mediante las aristas `101` y `102`. Sus tiempos y cambios de contexto son evidencia declarada, no historia inferida de la exportación final.

## StateExporter

El constructor admite cinco valores opcionales, todos con null por defecto:

```php
new StateExporter(
    ?array $timeline = null,
    ?array $contextPolicy = null,
    ?array $timeSnapshot = null,
    ?string $engineVersion = null,
    ?string $sessionId = null,
);
```

`export(Graph $graph, SessionState $sessionState, string $lang): array` devuelve la estructura siguiente. `exportAsJson(...): string` serializa esa misma estructura. La exportación comprueba el código de grafo del estado y la existencia del nodo actual en el grafo; quien la invoca debe aportar la revisión deseada.

| Campo | Tipo y origen |
| --- | --- |
| `export_version` | Literal `"1.0.0"`. |
| `graph_code` | Código canónico del grafo. |
| `flow_id` | Identidad numérica del estado, o null. |
| `current.node_id` | ID entero del nodo actual. |
| `current.is_terminal` | Booleano obtenido del nodo del grafo. |
| `current.available_edges` | IDs enteros de las aristas salientes estructurales. Este exportador no evalúa condiciones para filtrarlas. |
| `current.metadata` | `title`, `subtitle` y `description` opcionales. La búsqueda de idioma usa el solicitado, después el predeterminado del grafo y después la primera entrada de metadatos. |
| `history.visited_nodes` | IDs enteros ordenados de nodos. |
| `history.used_edges` | IDs enteros ordenados de aristas. |
| `history.timeline` | Array opcional; cada entrada debe ser un array. Conserva las claves y normaliza el campo `ts` de cada entrada cuando existe. El exportador no sintetiza historia por paso. |
| `context.values` | Mapa de contexto actual del estado. |
| `session_id` | Se incluye cuando se aporta al exportador. |
| `versions` | Mapa opcional no vacío de `engine_version`, `graph_version`, `dsl_version` y `schema_version`. La versión de motor procede del exportador; las de grafo/DSL prefieren los valores del estado sobre los del grafo. |
| `time_snapshot` | Mapa opcional aportado; su `timestamp` se normaliza a un instante entero. |
| `context_policy` | Mapa opcional aportado; se normaliza `expires_at` cuando existe. |

La exportación con reloj fijo del ejemplo contiene:

```json
{
  "export_version": "1.0.0",
  "graph_code": "replay-contract",
  "flow_id": 7,
  "current": {
    "node_id": 30,
    "is_terminal": true,
    "available_edges": []
  },
  "history": {
    "visited_nodes": [10, 20, 30],
    "used_edges": [101, 102]
  },
  "context": {"values": {"reviewed": true}},
  "session_id": "replay-session",
  "versions": {
    "engine_version": "1.0.0",
    "graph_version": "1.0.0",
    "dsl_version": "1.0",
    "schema_version": "1.0"
  },
  "time_snapshot": {"mode": "fixed", "timestamp": 1767225600}
}
```

El documento indica que el contexto final tiene `reviewed: true`. Las dos listas de historial no indican cuándo cambió ese valor.

## Traza de debug completa

`DebugReplayExporter` expone:

```php
export(
    array $payload,
    ?int $step = null,
    ?int $rangeStart = null,
    ?int $rangeEnd = null,
): array

exportAsJson(
    array $payload,
    ?int $step = null,
    ?int $rangeStart = null,
    ?int $rangeEnd = null,
): string
```

Valida y normaliza un origen completo antes de seleccionar una ventana. Si se aporta `version`, debe ser `"1.0"`. `export_scope` de entrada debe estar ausente o ser `full_trace`, y se rechaza un origen con `window`.

| Ubicación | Evidencia obligatoria o restricción |
| --- | --- |
| Identidad raíz/sesión | `graph_code`, `flow_id`, `graph_version`, `dsl_version`, `engine_version` y la identidad de sesión se resuelven entre las representaciones raíz y sesión. Se rechazan declaraciones en conflicto. Debe resolverse un ID de sesión no vacío. |
| `session.initial_min_state` | Array con `node_id` entero, mapa de contexto `context` y `timestamp` explícito. |
| `session.steps` | Lista de objetos de paso consecutivos con los campos siguientes. |
| `session.final` | Límite registrado opcional. Cuando existe, su nodo y la evidencia aportada de contexto, tiempo o terminal deben coincidir con la reconstrucción. |
| Salida normalizada | `version: "1.0"` y `export_scope: "full_trace"`, salvo si se solicitó una ventana. |

Los campos JSON de un paso se corresponden con las propiedades PHP de `ReplayStep`:

| Campo de traza | Propiedad PHP | Evidencia estricta |
| --- | --- | --- |
| `step_number` | `stepNumber: int` | Número consecutivo, empezando en `firstStepNumber` de la solicitud. |
| `node_before` | `nodeBefore: int` | Debe coincidir con el nodo reconstruido anterior. |
| `node_after` | `nodeAfter: int` | Destino registrado. |
| `selected_edge` | `selectedEdge: ?int` | La reconstrucción estricta requiere una arista seleccionada y una transición correcta. |
| `available_edges` | `availableEdges: ?array` | Lista de IDs enteros distintos que contiene la arista elegida. |
| `context_diff` | `contextDiff: array` | Cambios de contexto declarativos aplicados mediante sustitución superficial. |
| `timestamp` | `timestamp: ?int` | Instante explícito no decreciente. |
| `evaluated_conditions` | `evaluatedConditions: ?array` | Lista de resultados registrados; una lista vacía es válida para una arista sin condiciones. |
| `edge_block_reason` | `edgeBlockReason: ?string` | Token opcional. Un paso bloqueado no sirve como transición estricta correcta. |

Un resultado de condición tiene `edge_id` entero, nombre `rule` formado por letras minúsculas, dígitos o guiones bajos, `result` booleano y `details` opcional de tipo array. Una arista disponible no puede tener un resultado registrado de rechazo. Un grafo histórico permite verificar también los extremos de las aristas y la secuencia registrada de condiciones.

El constructor PHP admite null por defecto en `availableEdges`, `timestamp` y `evaluatedConditions`, junto con `contextDiff = []` y `edgeBlockReason = null`. Esos valores sirven para distintos modos de solicitud; no aportan la evidencia estricta que falte.

La normalización temporal de la traza acepta un entero, una cadena decimal canónica o un instante ISO 8601 explícito con zona horaria y segundos completos. El tiempo relativo y las fechas locales ambiguas no establecen evidencia de replay.

### Ventanas de inspección

Los selectores empiezan en cero y sus extremos son inclusivos. `step` selecciona un paso y no puede combinarse con ningún argumento de rango. Si falta el inicio del rango, se usa 0; si falta el final, se selecciona el último paso. Se rechazan selectores negativos, invertidos o fuera de rango.

Seleccionar el paso 1 del ejemplo añade:

```json
{
  "export_scope": "inspection_window",
  "window": {
    "start_step": 1,
    "end_step": 1,
    "source_step_count": 2
  }
}
```

El fragmento muestra los campos del envelope que cambian. El [documento completo de ventana](../../examples/reference/state-export-replay-window.json) conserva el estado inicial y final del origen y recorta sólo `session.steps`. Su único paso empieza en el nodo 20, mientras que el estado inicial de origen es el nodo 10. Por eso, el replay de un intervalo parte de la traza completa y reconstruye el prefijo mediante `ReplayScenario`.

## Modos y campos de solicitud

`ReplayMode::STRICT` tiene valor `strict`. `ReplayMode::REEVALUATION` tiene valor `reeval`.

| Propiedad | Estricto | Reevaluación |
| --- | --- | --- |
| Significado | Reconstruye las transiciones registradas y valida su coherencia. | Aplica elecciones seleccionadas sobre un grafo destino y compara la evidencia registrada disponible. |
| Grafo | Grafo histórico opcional para comprobaciones estructurales. | Grafo destino obligatorio. |
| Ejecución de reglas | No evalúa condiciones en vivo. | Evalúa las condiciones del destino en las aristas elegidas. |
| Nivel de evidencia | `trace_consistency` sin grafo histórico; `graph_consistency` con él. | `counterfactual`. La evidencia de origen queda identificada por separado en `sourceMetadata`. |
| Entrada ausente o incoherente | Se rechaza como evidencia de replay inválida. | La entrada inválida se rechaza; una comparación válida intentada puede informar de divergencias. |
| Efectos externos | La reconstrucción no invoca efectos de navegación. | Usa un navigator de replay aislado; se rechaza habilitar efectos o webhooks. |

`ReplayRequest` requiere `mode: ReplayMode`, `initialNodeId: int`, `initialContext: array`, `initialTimestamp: int` y `steps: ReplayStep[]`. Los demás campos del constructor son:

| Campo | Tipo | Valor predeterminado y uso |
| --- | --- | --- |
| `graph` | `?Graph` | null; grafo histórico en modo estricto, destino en reevaluación. |
| `graphCode`, `graphVersion`, `dslVersion` | `?string` | null; afirmaciones explícitas de identidad. |
| `flowId` | `?int` | null; identidad numérica. El código de grafo tiene precedencia para la identidad destino. |
| `engineVersion` | `?string` | null; cuando existe, la reevaluación exige que coincida con la versión configurada del motor de replay. |
| `allowSideEffects`, `allowWebhooks` | `?bool` | null; la reevaluación rechaza que cualquiera sea `true`. |
| `recordedFinal` | `?array` | null; evidencia del límite registrado para validar o comparar. |
| `expectedTerminal` | `?bool` | `true` al construir directamente. Las fábricas de escenarios usan null, por lo que un intervalo válido puede terminar antes de un nodo terminal. |
| `firstStepNumber` | `int` | 0; número del primer paso del intervalo. |
| `initialHistory` | `?array` | null; prefijo `nodes` y `edges` cuando se empieza después del inicio de origen. |
| `createdAt`, `lastTransitionAt` | `?int` | null; origen temporal de sesión y última transición en el límite seleccionado. |
| `fixedEvaluationTimestamp` | `?int` | null; reloj fijo de un escenario creado desde una exportación. |
| `sourceMetadata` | `array` | `[]`; procedencia, evidencia de origen y alcance de comparación. |

La solicitud copia arrays declarativos y requiere una lista de objetos `ReplayStep`. Las cadenas de identidad deben ser tokens válidos. El constructor del motor es `new ReplayEngine(Navigator $navigator, string $engineVersion = '1.0.0')`; ese valor predeterminado pertenece al constructor y no se infiere de una release del paquete.

### Requisitos de prefijo y tiempo

Un prefijo contiene listas de nodos y aristas enteros, con un nodo más que aristas. El número de aristas debe coincidir con `firstStepNumber` y el último nodo con `initialNodeId`. Un grafo histórico permite comprobar esas conexiones al reconstruir.

La reevaluación con prefijo requiere además un recorrido válido en el destino desde la raíz, sin repetir arista ni pasar antes por un terminal, y límites temporales coherentes: `createdAt ≤ lastTransitionAt ≤ initialTimestamp`. Sin prefijo, una solicitud de reevaluación debe empezar en la raíz destino con el paso número 0.

Cada paso reevaluado usa su timestamp explícito o el reloj fijo de la solicitud. El tiempo no puede retroceder. Con reloj fijo, los timestamps aportados en los pasos deben coincidir con él. Estas reglas impiden que el reloj actual sustituya silenciosamente al tiempo registrado.

## Construcción de un escenario desde evidencia

`ReplayScenario::fromTrace` tiene esta firma:

```php
fromTrace(
    array $source,
    ReplayMode $mode,
    ?Graph $target = null,
    ?Graph $historicalGraph = null,
    ?int $start = null,
    ?int $end = null,
    array $overrides = [],
    ?string $engineVersion = null,
    ?bool $allowSideEffects = null,
    ?bool $allowWebhooks = null,
): ReplayRequest
```

Primero normaliza y comprueba la traza completa. El intervalo usa extremos inclusivos desde cero, pero la fábrica reconstruye los pasos anteriores necesarios para establecer su estado inicial, historial y tiempos. La solicitud conserva los números originales de los pasos y el historial de prefijo.

En modo estricto se rechazan overrides de contexto. Si se aporta `target`, debe ser el mismo objeto que `historicalGraph`. En reevaluación, `target` es obligatorio; `historicalGraph` sigue siendo el grafo opcional con el que verificar la evidencia de origen. Aportar un destino no establece coherencia histórica.

Los `overrides` de reevaluación sustituyen claves del contexto reconstruido en el límite elegido. Los valores `context_diff` registrados en pasos posteriores pueden volver a sustituir esas claves. La fábrica registra las claves de override y el hash de origen en `sourceMetadata`.

`fromStateExport` acepta:

```php
fromStateExport(
    array $source,
    Graph $target,
    ?int $start = null,
    ?int $end = null,
    array $overrides = [],
    ?string $engineVersion = null,
    ?bool $allowSideEffects = null,
    ?bool $allowWebhooks = null,
): ReplayRequest
```

Esta fábrica requiere `history.visited_nodes`, `history.used_edges`, valores de contexto y `time_snapshot.mode: fixed` con timestamp explícito. Usa el contexto exportado como entrada del escenario al principio del recorrido. Como no existe contexto anterior, el inicio debe ser 0; se rechaza un inicio posterior con el motivo `state_scenario_prefix_unavailable`. Un límite final puede acotar el recorrido intentado.

El origen queda marcado como `source_kind: state_export_scenario`, `source_evidence_level: scenario_only` y `comparison_scope: scenario_path_only`. No dispone de límite final histórico registrado. El mapa anidado `versions` del export es metadato descriptivo; esta fábrica lee las afirmaciones opcionales de versión de origen en claves de nivel superior, sin desplegar ese mapa. El grafo destino y el argumento explícito de versión de motor aportan las afirmaciones del destino.

## Límites de reevaluación y divergencias

La reevaluación admite condiciones deterministas integradas en las aristas seleccionadas. Una `custom_rule` o familia no admitida en esas aristas provoca un error de regla no determinista. El navigator de replay aísla los callbacks runtime; se rechaza `allowSideEffects: true` o `allowWebhooks: true` con el motivo `replay_effects_forbidden`.

La comparación abarca las aristas elegidas, sus resultados de condiciones registrados y el límite seleccionado. No afirma que todas las aristas alternativas o todos los recorridos posibles conserven el comportamiento.

| Tipo de divergencia | Significado |
| --- | --- |
| `edge_missing` | Falta una arista seleccionada en el destino. |
| `edge_source_mismatch` | La arista ya no parte del nodo actual del destino. |
| `terminal_before_step` | El destino ya es terminal antes de la siguiente transición elegida. |
| `edge_blocked` | La evaluación destino rechaza la arista elegida. |
| `node_after_mismatch` | Una transición destino completada alcanza otro nodo. |
| `rule_order_mismatch` | Difiere el orden de las condiciones registradas y actuales de la arista elegida. |
| `rule_missing` | Una aparición de condición registrada no tiene equivalente en el destino. |
| `rule_outcome_mismatch` | Difiere el resultado de condición o los detalles comparados. |
| `rule_unexpected` | El destino produjo una aparición de condición adicional. |
| `final_context_mismatch` | Una comparación completa alcanza otro contexto final. |
| `terminal_mismatch` | Difiere la evidencia de terminal en el límite comparado. |

Las apariciones de reglas se emparejan por orden, incluidas familias repetidas. El detalle temporal `duration_ms` queda excluido de la comparación de resultados; los tipos de valor y los demás detalles comparados conservan su significado. Las paradas estructurales y las aristas bloqueadas pueden terminar el recorrido intentado. Una divergencia de destino conserva el estado destino alcanzado por esa transición completada.

## Interpretación de ReplayResult

| Propiedad | Tipo e interpretación |
| --- | --- |
| `mode` | `ReplayMode`; su valor de cadena es `strict` o `reeval`. |
| `finalNodeId`, `finalContext` | Nodo/contexto reconstruidos o alcanzados realmente en el destino. |
| `steps` | Pasos seleccionados de la solicitud. No es un registro que afirme que todos llegaron a ejecutarse. |
| `divergenceReport.divergences` | Lista de objetos `ReplayDivergence`. Cada uno tiene `stepNumber`, `type`, `expected`, `actual` y `details`. |
| `evidenceLevel` | Cadena nullable: `trace_consistency`, `graph_consistency` o `counterfactual` para estos caminos del motor. |
| `terminalVerified` | Booleano nullable que describe el estado terminal comprobado; sin grafo histórico, la reconstrucción estricta no puede establecerlo. |
| `finalTimestamp` | Instante entero nullable del límite de resultado. |
| `recordedFinal` | Límite registrado nullable; los resultados estrictos lo conservan. |
| `reconstructedHistory` | Historial `nodes`/`edges` nullable, incluido el prefijo reconstruido. La reevaluación informa del recorrido destino alcanzado. |
| `sourceMetadata` | Tipo/hash de origen, identidades de origen, ventana, nivel de evidencia de origen, claves de override y alcance de comparación cuando se construye mediante fábrica de escenarios. |
| `targetGraphCode`, `targetGraphVersion`, `targetDslVersion`, `targetEngineVersion` | Identidades destino nullable, informadas por la reevaluación. |
| `attemptedStepCount`, `completedStepCount` | Contadores enteros nullable. Una arista bloqueada durante la navegación se intenta pero no se completa. Las paradas estructurales anteriores a navegar no cuentan como intentos. |
| `timeBasis` | Nullable; la reevaluación usa `explicit_steps` o `fixed_scenario`. |
| `historicalComparisonComplete` | Booleano nullable. Un false puede deberse a evidencia de comparación ausente o parada anticipada; un escenario de StateExport no puede establecer una comparación histórica completa. Los resultados estrictos dejan en null este campo de reevaluación. |
| `stopReason` | Motivo de divergencia nullable que detuvo el recorrido seleccionado. |

En el ejemplo comprobado, el replay estricto del intervalo `[1, 1]` con el grafo histórico reconstruye el nodo 30, conserva el historial `[10, 20, 30]` e informa de `graph_consistency` sin divergencias. La reevaluación de la misma arista seleccionada contra la revisión `1.1.0` alcanza el nodo 40:

```json
{
  "stepNumber": 1,
  "type": "node_after_mismatch",
  "expected": 30,
  "actual": 40,
  "details": {"edge_id": 102}
}
```

Ese resultado tiene `finalNodeId: 40`, `attemptedStepCount: 1`, `completedStepCount: 1`, `evidenceLevel: counterfactual`, `stopReason: node_after_mismatch` y `historicalComparisonComplete: false`. El [ejemplo completo de propiedades de resultado](../../examples/reference/state-export-replay-result.json) contiene también el hash de origen, identidad destino, base temporal e historiales reconstruidos, para interpretar la divergencia junto con su evidencia.
