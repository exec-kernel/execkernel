---
title: Contratos de exportación de estado y replay
description: StateExport, trazas de depuración completas, ventanas de inspección, entradas de replay, niveles de evidencia y resultados de divergencia.
---

Formatos y firmas de `ExecKernel\Application\StateExport\StateExporter` y `ExecKernel\Replay`. Consulta [Replay y exportación de estado](https://docs.execkernel.org/es/guides/replay-and-export/) para los procedimientos de captura y comparación.

## Formatos de artefactos

| Artefacto | Evidencia | Operación admitida |
| --- | --- | --- |
| StateExport, `export_version: "1.0.0"` | Nodo/contexto actual, ID de nodos visitados e ID de aristas recorridas; cronología y configuración temporal opcionales proporcionadas. | Inspección. Con un reloj fijo explícito y un recorrido completo, construcción de un escenario de reevaluación. No recupera valores de contexto anteriores. |
| Traza de depuración, `version: "1.0"`, `export_scope: "full_trace"` | Estado inicial, pasos consecutivos con disponibilidad, resultados de condiciones, cambios de contexto e instantes; límite final opcional. | Reconstrucción estricta y selección de un intervalo de comparación con su prefijo real. |
| Exportación de depuración con `export_scope: "inspection_window"` | Pasos originales seleccionados más metadatos de ventana. Sus límites inicial y final siguen perteneciendo a la traza de origen completa. | Inspección de ese fragmento. Se rechaza como una nueva traza completa. |
| `ReplayRequest` | Entrada tipada, modo seleccionado, referencias de grafo, evidencia inicial y objetos `ReplayStep`. | `ReplayEngine::replay(): ReplayResult`. |
| `ReplayResult` | Estado reconstruido o reevaluado, etiqueta de evidencia, historial e informe de divergencias. | Interpretación de lo comprobado, intentado y comparado. Es un objeto de resultado PHP, no un esquema de respuesta HTTP. |

Artefactos de ejemplo: [StateExport](https://docs.execkernel.org/examples/reference/state-export-replay-export.json), [traza completa](https://docs.execkernel.org/examples/reference/state-export-replay-trace.json), [ventana de inspección](https://docs.execkernel.org/examples/reference/state-export-replay-window.json), [propiedades de resultado](https://docs.execkernel.org/examples/reference/state-export-replay-result.json). La traza registra explícitamente dos pasos (10 → 20 → 30, aristas 101 y 102); sus instantes y cambios de contexto no se deducen de la exportación.

## StateExporter

Constructor (todos opcionales):

```php
new StateExporter(
    ?array $timeline = null,
    ?array $contextPolicy = null,
    ?array $timeSnapshot = null,
    ?string $engineVersion = null,
    ?string $sessionId = null,
);
```

`export(Graph $graph, SessionState $sessionState, string $lang): array` devuelve la estructura siguiente. `exportAsJson(...): string` serializa esa misma estructura. La exportación comprueba el código de grafo del estado y la existencia de su nodo actual en el grafo; quien realiza la llamada debe proporcionar la revisión prevista.

| Campo | Tipo y origen |
| --- | --- |
| `export_version` | Literal `"1.0.0"`. |
| `graph_code` | Código canónico del grafo. |
| `flow_id` | Identidad numérica del estado, o null. |
| `current.node_id` | ID entero del nodo actual. |
| `current.is_terminal` | Booleano procedente del nodo del grafo. |
| `current.available_edges` | ID enteros de aristas salientes estructurales. Este exportador no evalúa las condiciones para filtrarlas. |
| `current.metadata` | `title`, `subtitle` y `description` opcionales. La búsqueda de idioma utiliza el solicitado, después el predeterminado del grafo y, finalmente, la primera entrada de metadatos. |
| `history.visited_nodes` | ID enteros de nodos ordenados. |
| `history.used_edges` | ID enteros de aristas ordenados. |
| `history.timeline` | Array opcional cuyas entradas deben ser arrays. Conserva las claves y normaliza el `ts` de cada entrada cuando está presente. El exportador no sintetiza el historial de cada paso. |
| `context.values` | Mapa de contexto actual del estado. |
| `session_id` | Se incluye cuando se proporciona al exportador. |
| `versions` | Mapa no vacío opcional de `engine_version`, `graph_version`, `dsl_version` y `schema_version`. La versión del motor procede del exportador; las versiones del grafo/DSL prefieren los valores del estado a los del grafo. |
| `time_snapshot` | Mapa opcional proporcionado; su `timestamp` se normaliza a un instante entero. |
| `context_policy` | Mapa opcional proporcionado; su `expires_at` se normaliza cuando está presente. |

La exportación con reloj fijo utilizada en el ejemplo contiene:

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

Este documento indica que el contexto final tiene `reviewed: true`. Las dos listas de historial no indican cuándo cambió ese valor.

## Traza de depuración completa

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

Valida y normaliza un origen completo antes de seleccionar cualquier ventana. Un `version` proporcionado debe ser `"1.0"`. La entrada `export_scope` debe estar ausente o ser `full_trace`, y se rechaza un origen con `window`.

| Ubicación | Evidencia obligatoria o restricción |
| --- | --- |
| Identidad de raíz/sesión | `graph_code`, `flow_id`, `graph_version`, `dsl_version`, `engine_version` y la identidad de sesión se resuelven entre las representaciones de raíz y sesión. Se rechazan las declaraciones en conflicto. La identidad de sesión debe resolverse a un ID no vacío. |
| `session.initial_min_state` | Array que contiene `node_id` entero, mapa de contexto `context` y un `timestamp` explícito. |
| `session.steps` | Lista de objetos de paso consecutivos con los campos siguientes. |
| `session.final` | Límite registrado opcional. Cuando se proporciona, su nodo y cualquier evidencia de contexto, instante o terminal proporcionada deben coincidir con la reconstrucción. |
| Salida normalizada | `version: "1.0"` y `export_scope: "full_trace"`, salvo que se haya solicitado una ventana. |

Los nombres de campos de pasos JSON corresponden a las propiedades PHP de `ReplayStep` de la siguiente manera:

| Campo de traza | Propiedad PHP | Evidencia estricta |
| --- | --- | --- |
| `step_number` | `stepNumber: int` | Número consecutivo, comenzando por el `firstStepNumber` de la petición. |
| `node_before` | `nodeBefore: int` | Debe ser igual al nodo reconstruido anterior. |
| `node_after` | `nodeAfter: int` | Destino registrado. |
| `selected_edge` | `selectedEdge: ?int` | La reconstrucción estricta requiere una arista seleccionada y una transición correcta. |
| `available_edges` | `availableEdges: ?array` | Lista de ID enteros distintos que contiene la arista seleccionada. |
| `context_diff` | `contextDiff: array` | Cambios de contexto declarativos aplicados mediante sustitución superficial. |
| `timestamp` | `timestamp: ?int` | Instante explícito no decreciente. |
| `evaluated_conditions` | `evaluatedConditions: ?array` | Lista de resultados registrados; una lista vacía es válida para una arista sin condiciones. |
| `edge_block_reason` | `edgeBlockReason: ?string` | Token opcional. Un paso bloqueado no puede servir como transición estricta correcta. |

Un resultado de condición tiene `edge_id` entero, un nombre de regla `rule` con letras minúsculas, dígitos o guiones bajos, `result` booleano y un array `details` opcional. Una arista disponible no puede contener un resultado de rechazo registrado. Un grafo histórico permite comprobar además los extremos de arista y la secuencia de condiciones registrada.

El constructor PHP permite valores predeterminados null para `availableEdges`, `timestamp` y `evaluatedConditions`, con `contextDiff = []` y `edgeBlockReason = null`. Esos valores predeterminados admiten distintos modos de petición; no aportan evidencia estricta ausente.

La normalización de instantes de traza admite un entero, una cadena decimal canónica o un instante ISO 8601 explícito con zona horaria y segundos completos. El tiempo relativo y los instantes locales ambiguos no establecen evidencia de replay.

### Ventanas de inspección

Los selectores empiezan en cero y son inclusivos. `step` selecciona un paso y no se puede combinar con ninguno de los argumentos de intervalo. Si falta el inicio del intervalo, vale 0; si falta el fin, se selecciona el último paso. Se rechazan selectores negativos, invertidos y fuera de rango.

Una selección del paso 1 del ejemplo añade:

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

El fragmento anterior describe los campos modificados del envoltorio. El [documento de ventana completo](https://docs.execkernel.org/examples/reference/state-export-replay-window.json) conserva el estado inicial y final del origen y solo recorta `session.steps`. Su único paso empieza en el nodo 20, mientras que su estado inicial de origen es el nodo 10. Por tanto, el replay de un intervalo seleccionado empieza con la traza completa y reconstruye el prefijo mediante `ReplayScenario`.

## ReplayMode y ReplayRequest

`ReplayMode::STRICT` tiene valor `strict`. `ReplayMode::REEVALUATION` tiene valor `reeval`.

| Propiedad | Estricto | Reevaluación |
| --- | --- | --- |
| Significado | Reconstruye las transiciones registradas y valida su coherencia. | Aplica las elecciones seleccionadas frente a un grafo de destino y compara la evidencia registrada cuando está disponible. |
| Grafo | Grafo histórico opcional para comprobaciones estructurales. | Grafo de destino obligatorio. |
| Ejecución de reglas | Sin evaluación de condiciones en vivo. | Se evalúan las condiciones del destino en las aristas seleccionadas. |
| Nivel de evidencia | `trace_consistency` sin grafo histórico; `graph_consistency` con él. | `counterfactual`. La evidencia de origen sigue identificada por separado en `sourceMetadata`. |
| Entrada ausente o incoherente | Se rechaza como evidencia de replay no válida. | Se rechaza la entrada no válida; un intento de comparación válido puede informar de divergencias. |
| Efectos externos | La reconstrucción no invoca efectos de navegación. | Se utiliza un navegador de replay aislado; habilitar efectos o webhooks se rechaza. |

`ReplayRequest` requiere `mode: ReplayMode`, `initialNodeId: int`, `initialContext: array`, `initialTimestamp: int` y `steps: ReplayStep[]`. Los demás campos de su constructor son:

| Campo | Tipo | Valor predeterminado y uso |
| --- | --- | --- |
| `graph` | `?Graph` | Null; grafo histórico en modo estricto, destino en reevaluación. |
| `graphCode`, `graphVersion`, `dslVersion` | `?string` | Null; afirmaciones de identidad explícitas. |
| `flowId` | `?int` | Null; identidad numérica. El código de grafo tiene prioridad para la identidad del destino. |
| `engineVersion` | `?string` | Null; la reevaluación exige igualdad con la versión configurada del motor de replay cuando se proporciona. |
| `allowSideEffects`, `allowWebhooks` | `?bool` | Null; la reevaluación rechaza que cualquiera de los valores sea `true`. |
| `recordedFinal` | `?array` | Null; evidencia del límite registrado para validación o comparación. |
| `expectedTerminal` | `?bool` | `true` en construcción directa. Los factories de escenarios utilizan null, lo que permite que un intervalo válido termine antes de un nodo terminal. |
| `firstStepNumber` | `int` | 0; número del primer paso del intervalo seleccionado. |
| `initialHistory` | `?array` | Null; prefijo `nodes` y `edges` al comenzar después del inicio del origen. |
| `createdAt`, `lastTransitionAt` | `?int` | Null; origen temporal de la sesión y última transición en el límite seleccionado. |
| `fixedEvaluationTimestamp` | `?int` | Null; reloj fijo para un escenario de exportación de estado. |
| `sourceMetadata` | `array` | `[]`; procedencia, evidencia de origen y ámbito de comparación. |

`ReplayRequest` copia arrays declarativos, requiere una lista de objetos `ReplayStep` y tokens de identidad válidos. Constructor: `new ReplayEngine(Navigator $navigator, string $engineVersion = '1.0.0')`; la versión es explícita, no se deduce de un paquete.

### Requisitos de prefijo y tiempo

Un prefijo contiene listas de nodos y aristas enteros, con un nodo más que aristas. Su número de aristas debe coincidir con `firstStepNumber` y su último nodo debe coincidir con `initialNodeId`. Un grafo histórico puede comprobar esas conexiones durante la reconstrucción.

La reevaluación con un prefijo requiere además un recorrido válido desde la raíz del destino, sin una arista repetida ni un nodo terminal anterior, y límites temporales coherentes: `createdAt ≤ lastTransitionAt ≤ initialTimestamp`. Sin prefijo, una petición de reevaluación debe comenzar en la raíz del destino con número de paso 0.

Cada paso reevaluado utiliza su instante explícito o el reloj fijo de la petición. El tiempo no puede retroceder. Con un reloj fijo, los instantes de paso proporcionados deben coincidir con él. Estas reglas impiden que el reloj actual sustituya silenciosamente el tiempo registrado.

## ReplayScenario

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

Valida la traza completa antes de la selección. Límites inclusivos desde cero; reconstruye el estado/historial/tiempos del prefijo y conserva los números de paso originales.

Estricto: se rechazan las sustituciones; cualquier destino debe ser el mismo objeto que historicalGraph. Reevaluación: destino obligatorio, historicalGraph opcional para verificar el origen.

Las sustituciones reemplazan claves de contexto reconstruidas en el límite seleccionado. Los cambios registrados posteriores pueden reemplazarlas de nuevo. `sourceMetadata` registra las claves sustituidas y el hash de origen.

`fromStateExport` admite en su lugar:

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

Los escenarios de exportación de estado requieren `history.visited_nodes`, `history.used_edges`, valores de contexto, `time_snapshot.mode: fixed` e instante. El inicio debe ser 0 (`state_scenario_prefix_unavailable` de lo contrario); el fin puede limitar el recorrido. El contexto exportado pasa a ser la entrada inicial del escenario.

El origen se marca con `source_kind: state_export_scenario`, `source_evidence_level: scenario_only` y `comparison_scope: scenario_path_only`. No tiene un límite histórico final registrado. El mapa anidado `versions` de la exportación es metadato descriptivo; este factory lee afirmaciones opcionales de versión de origen de las claves de primer nivel en lugar de descomponer ese mapa. El grafo de destino y el argumento explícito de versión del motor proporcionan las afirmaciones de destino.

## Límites y divergencias de reevaluación

La reevaluación admite condiciones integradas deterministas en las aristas seleccionadas. Un `custom_rule` o una familia de reglas no admitida en esas aristas produce un error de regla no determinista. El navegador de replay aísla los callbacks de ejecución; `allowSideEffects: true` o `allowWebhooks: true` se rechaza con motivo `replay_effects_forbidden`.

Ámbito de comparación: aristas seleccionadas, resultados registrados y límite seleccionado, no equivalencia de recorridos no seleccionados.

| Tipo de divergencia | Significado |
| --- | --- |
| `edge_missing` | Una arista seleccionada está ausente del destino. |
| `edge_source_mismatch` | La arista ya no empieza en el nodo de destino actual. |
| `terminal_before_step` | El destino ya es terminal antes de la siguiente transición seleccionada. |
| `edge_blocked` | La evaluación del destino rechaza la arista seleccionada. |
| `node_after_mismatch` | Una transición de destino completada alcanza un nodo distinto. |
| `rule_order_mismatch` | El orden de las condiciones registradas y efectivas de la arista seleccionada difiere. |
| `rule_missing` | Una ocurrencia de condición registrada no tiene equivalente en el destino. |
| `rule_outcome_mismatch` | El resultado de condición o los detalles comparados difieren. |
| `rule_unexpected` | El destino produjo una ocurrencia adicional de condición. |
| `final_context_mismatch` | Una comparación completa alcanza un contexto final distinto. |
| `terminal_mismatch` | La evidencia terminal difiere en el límite comparado. |

Las ocurrencias de reglas se emparejan en orden, incluidas las familias de reglas repetidas. El detalle temporal `duration_ms` se excluye de la comparación de resultados; los tipos de valor y demás detalles comparados conservan su significado. Las detenciones estructurales y aristas bloqueadas pueden terminar el recorrido intentado. Una discrepancia de destino conserva el estado de destino alcanzado por esa transición completada.

## ReplayResult

| Propiedad | Tipo e interpretación |
| --- | --- |
| `mode` | `ReplayMode`; su valor de cadena es `strict` o `reeval`. |
| `finalNodeId`, `finalContext` | Nodo/contexto reconstruido o efectivamente alcanzado en el destino. |
| `steps` | Pasos seleccionados de la petición. No es un registro que afirme que se hayan ejecutado todos los pasos seleccionados. |
| `divergenceReport.divergences` | Lista de objetos `ReplayDivergence`. Cada uno tiene `stepNumber`, `type`, `expected`, `actual` y `details`. |
| `evidenceLevel` | Cadena que admite null: `trace_consistency`, `graph_consistency` o `counterfactual` para estas vías del motor. |
| `terminalVerified` | Booleano que admite null que describe el estado terminal comprobado; sin grafo histórico, la reconstrucción estricta no puede establecerlo. |
| `finalTimestamp` | Instante entero que admite null en el límite del resultado. |
| `recordedFinal` | Límite registrado que admite null; los resultados estrictos lo conservan. |
| `reconstructedHistory` | Historial `nodes`/`edges` que admite null, incluido un prefijo reconstruido. La reevaluación informa del recorrido alcanzado en el destino. |
| `sourceMetadata` | Tipo/hash de origen, identidades de origen, ventana, nivel de evidencia de origen, claves sustituidas y ámbito de comparación cuando se construye mediante un factory de escenarios. |
| `targetGraphCode`, `targetGraphVersion`, `targetDslVersion`, `targetEngineVersion` | Identidades de destino que admiten null, rellenadas por la reevaluación. |
| `attemptedStepCount`, `completedStepCount` | Recuentos enteros que admiten null. Una arista bloqueada durante la navegación se intenta, pero no se completa. Las detenciones estructurales anteriores a la navegación no cuentan como intentos. |
| `timeBasis` | Admite null; la reevaluación utiliza `explicit_steps` o `fixed_scenario`. |
| `historicalComparisonComplete` | Booleano que admite null. Un valor false puede reflejar ausencia de evidencia de comparación o una detención anticipada; un escenario de exportación de estado no puede establecer una comparación histórica completa. Los resultados estrictos dejan este campo de reevaluación en null. |
| `stopReason` | Motivo de divergencia que detuvo el recorrido seleccionado; admite null. |

Ejemplo: el replay estricto de [1, 1] con grafo histórico produce nodo 30, historial [10, 20, 30], `graph_consistency` y ninguna divergencia. La revisión de destino 1.1.0 alcanza el nodo 40:

```json
{
  "stepNumber": 1,
  "type": "node_after_mismatch",
  "expected": 30,
  "actual": 40,
  "details": {"edge_id": 102}
}
```

Resultado: `finalNodeId: 40`, intentados/completados 1/1, `counterfactual`, `stopReason: node_after_mismatch`, `historicalComparisonComplete: false`. [Ejemplo de resultado completo](https://docs.execkernel.org/examples/reference/state-export-replay-result.json).

## Middleware de replay y puertos obligatorios

El adaptador HTTP de replay embebido es distinto del servicio HTTP independiente. Utiliza los [objetos de petición y respuesta de Core](https://docs.execkernel.org/es/reference/core-http-replay-middleware/#objetos-de-petición-y-respuesta) y su propio almacén de evidencia. No tiene un validador automático de versiones SDK/API.

`ReplayHttpMiddleware` tiene el siguiente constructor:

| Parámetro | Tipo y valor predeterminado |
| --- | --- |
| `replayEngine` | `ExecKernel\Replay\ReplayEngine` obligatorio. |
| `sessionStore` | `ExecKernel\Application\Api\Replay\ReplaySessionStoreInterface` obligatorio. |
| `graphLoader` | `GraphLoaderInterface` obligatorio. |
| `engine` | `ExecKernel` de Core obligatorio. |
| `graphCodeResolver` | `?GraphCodeResolverInterface = null`. |
| `responses` | `?ReplayHttpResponseFactory = null`. |
| `validator` | `?ReplayRequestValidator = null`. |
| `exporter` | `?DebugReplayExporter = null`. |

Su entrada pública es `handle(HttpRequest $request): HttpResponse`. El almacén de evidencia es una interfaz distinta del almacén de sesiones de ejecución:

```php
loadDebugReplayTrace(string $sessionId): ?array
loadStateExport(string $sessionId): ?array
saveComparisonReport(string $sessionId, array $report): void
loadComparisonReport(string $sessionId): ?array
```

La implementación del almacén de evidencia/informes es responsable de la durabilidad, concurrencia y retención. `GraphCodeResolverInterface::resolveGraphCode(int $flowId): string` resuelve un destino numérico.

El replay estricto reconstruye la traza sin cargar un grafo de destino. Mediante este middleware no dispone de un objeto de grafo histórico, por lo que el nivel de evidencia es `trace_consistency` y la verificación terminal puede ser null. La reevaluación carga el destino seleccionado y lo comprueba frente a la identidad solicitada. Ninguna operación actualiza una sesión en ejecución. La comparación escribe además un informe y requiere una lectura posterior exacta, incluido su ID de informe único, antes de confirmar el éxito.

## Rutas y selectores de replay

| Método y ruta | Operación |
| --- | --- |
| `GET /api/replay/{session_id}` | Exportar una traza completa o una ventana de inspección. Solo query; se rechaza un cuerpo no vacío. |
| `POST /api/replay/session/{session_id}` | Reproducir el origen almacenado completo. Solo cuerpo; se rechazan los campos de query y selectores de intervalo. |
| `POST /api/replay/partial` | Reproducir una ventana inclusiva seleccionada. Requiere `session_id`, `start_step` y `end_step` en el cuerpo. |
| `POST /api/replay/compare` | Reevaluar frente a un destino y confirmar un informe de comparación. Requiere `session_id` en el cuerpo. |

Un ID de ruta debe ocupar un segmento. Un `session_id` proporcionado en cuerpo/query junto a la ruta debe coincidir. Replay utiliza el valor de ruta proporcionado en `HttpRequest`; el host controla cualquier decodificación de URL previa. Las rutas/métodos desconocidos producen un error de petición mal formada.

### Query de exportación

| Campo | Valor admitido |
| --- | --- |
| `step` | Un entero no negativo representable o una cadena de dígitos decimales. |
| `range` | Cadena `start-end`; los límites son inclusivos y no negativos, y el inicio no debe superar el fin. |
| `mode` | Cadena `strict` o `reeval` opcional. Se valida, pero no ejecuta replay ni cambia la operación de exportación. |

`step` y `range` son mutuamente excluyentes. Export rechaza los selectores de ejecución `start_step`, `end_step` y `replay_mode`. Valida la traza completa antes de seleccionar registros. Un resultado filtrado tiene `export_scope: "inspection_window"` y metadatos de ventana; es una vista de inspección, no una traza ejecutable independiente. El resultado sin filtrar tiene `export_scope: "full_trace"`.

### Cuerpo de ejecución

| Campo | Tipo, valor predeterminado y significado |
| --- | --- |
| `replay_mode` | `strict` por defecto para session/partial. Compare utiliza siempre `reeval` y rechaza otro valor explícito. |
| `source_kind` | `debug_trace` por defecto; `state_export_scenario` requiere reevaluación. |
| `graph_code` | Selector de destino de cadena no vacía opcional. En reevaluación prevalece sobre un `flow_id` explícito. |
| `flow_id` | Entero JSON opcional. Se utiliza mediante el resolver cuando ningún código de grafo explícito selecciona el destino. |
| `graph_version`, `dsl_version`, `engine_version` | Cadenas de identidad no vacías opcionales. En modo estricto, los valores proporcionados deben coincidir con el origen histórico; en reevaluación, las identidades de grafo/DSL se comprueban frente al destino cargado. |
| `start_step`, `end_step` | Enteros no negativos o cadenas de dígitos decimales opcionales. Ambos obligatorios para partial; prohibidos en la ruta de sesión completa; opcionales en compare. |
| `overrides` | Objeto con solo `context` opcional. Las sustituciones de contexto utilizan claves de cadena; contexto omitido/null significa sin sustituciones. Una sustitución no vacía se rechaza en modo estricto. |
| `allow_side_effects`, `allow_webhooks` | Booleanos opcionales o null. True se rechaza en este límite HTTP. Omitirlos, null o false no habilita efectos. |

La ejecución rechaza los selectores de exportación `step`, `range` y `mode`. Los demás campos no especificados no son un contrato de extensión admitido; el validador no es un mecanismo general de rechazo de campos desconocidos.

Para la reevaluación, la selección de destino utiliza un código de grafo explícito, en su defecto un ID numérico de flujo explícito mediante el resolver y, finalmente, la identidad de grafo histórica. El modo estricto comprueba la identidad histórica en lugar de cargar un destino. Un escenario de exportación de estado requiere también evidencia de escenario con reloj fijo y una ventana que empiece en cero; no puede aportar un prefijo histórico ausente.

## Ejemplos de petición y campos devueltos

Los ejemplos utilizan el escenario expense-review de [Replay y exportación de estado](https://docs.execkernel.org/es/guides/replay-and-export/): sesión `expense-example`, aristas 101 (10 → 20) y 102 (20 → 30), importe final 120. Carga la [traza registrada de ejemplo](https://docs.execkernel.org/examples/state/evidence-trace.json) en el almacén de evidencia y la [definición de grafo](https://docs.execkernel.org/examples/guides/evidence-expense-graph.json) para la reevaluación. El ejemplo conserva su etiqueta de ejecución original.

| Operación | Datos mínimos de petición para esa evidencia |
| --- | --- |
| Exportar segundo paso | `GET /api/replay/expense-example?range=1-1` con cuerpo vacío. |
| Replay estricto completo | `POST /api/replay/session/expense-example` con `{"replay_mode":"strict"}`. |
| Replay estricto parcial | `POST /api/replay/partial` con `{"session_id":"expense-example","start_step":1,"end_step":1}`. |
| Comparar destino original | `POST /api/replay/compare` con `{"session_id":"expense-example","graph_code":"expense-review","engine_version":"0.2.0","allow_side_effects":false,"allow_webhooks":false}`. |

Export devuelve `{trace_id, replay}`. La ejecución devuelve estos campos:

| Grupo | Campos y significado |
| --- | --- |
| Siempre | `trace_id: string`, `session_id: string`, `mode: string`, `final_node_id: int`, `final_context: array`, `steps: list`, `divergences: list`, `has_divergences: bool`. |
| Resultado de evidencia | Cuando existe un nivel de evidencia: `evidence_level`, `terminal_verified` y `final_timestamp` que admiten null, `reconstructed_history` que admite null. |
| Reevaluación de destino | Cuando existe un destino: `target_graph_code`, versiones de grafo/DSL/motor de destino que admiten null, `attempted_step_count`, `completed_step_count`, `time_basis`, `historical_comparison_complete` y `stop_reason` que admite null. |
| Comparación confirmada | `report_id: string` y `report_write_confirmed: true`. |
| Metadatos de origen | `source_kind`, `source_hash`, campos de grafo/flujo/versión de origen, `window`, `source_step_count`, `source_evidence_level`, `override_keys`, `comparison_scope` y `uncompared_alternative_outcomes`. |

Un registro de paso contiene `step_number`, `node_before`, `node_after`, `selected_edge`, `available_edges`, `context_diff`, `timestamp` y `evaluated_conditions`. Una divergencia contiene `step_number`, `type`, `expected`, `actual` y `details`.

Ejemplo estricto: nodo 30, contexto `{"amount":120}`, sin divergencia, `trace_consistency`, `terminal_verified: null`. El replay del paso 1 reconstruye el prefijo. Compare utiliza `reeval` y confirma el informe almacenado. HTTP 200 puede contener divergencias o una detención anticipada.

Descarga los [intercambios HTTP completos de Core](https://docs.execkernel.org/examples/reference/core-http-exchanges.json) para replay/export/compare, operaciones de ejecución y errores. Los ejemplos registrados conservan sus versiones, ID e instantes originales.

## Errores HTTP de replay

Errores de Core: `error.ek_code`, mensaje de catálogo, severidad, contexto filtrado, sugerencia que admite null, estado HTTP e ID de traza. Ejemplo de intervalo no válido en la ruta de sesión completa:

```json
{
  "error": {
    "ek_code": "EK-API-001",
    "message": "Invalid request.",
    "severity": "BLOCKER",
    "context": [],
    "hint": null,
    "http": 400,
    "trace_id": "3f930e212f99f985"
  },
  "trace_id": "3f930e212f99f985",
  "session_id": "expense-example"
}
```

| Fallo | Código/estado habitual |
| --- | --- |
| Entrada o selector de replay mal formado | `EK-API-001` / 400. |
| Campo obligatorio de replay ausente | `EK-API-002` / 400. |
| Evidencia de replay ausente/incoherente o efectos de replay prohibidos | `EK-REPLAY-001` / 400. |
| Escritura de informe de comparación sin confirmar | `EK-SYS-002` / 500, con `report_write_confirmed: false` en el contexto de error. |

`ErrorHttpMapper` utiliza su mapa explícito y después el estado HTTP válido de la excepción de dominio; `EK-SYS-*` y `EK-INT-*` son errores de servidor. Los demás objetos lanzables se asignan a 500. Los errores de replay utilizan mensajes de catálogo y no se despachan mediante los observadores del motor en ejecución.

Replay genera un ID de traza nuevo en lugar de adoptar cabeceras de traza entrantes. Utiliza [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/) al interpretar fallos entre superficies.
