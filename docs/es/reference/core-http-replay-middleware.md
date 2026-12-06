---
title: "Contratos del middleware HTTP y de replay del core"
description: "Consulta los adaptadores HTTP y de replay independientes de framework del core, sus puertos, rutas, validadores, respuestas y diferencias con la API independiente."
---

El paquete core incluye adaptadores HTTP que tu aplicación PHP puede montar alrededor del motor. `ExecKernelHttpMiddleware` gestiona operaciones de sesiones activas; `ReplayHttpMiddleware` lee evidencia histórica y la reconstruye o reevalúa. Reciben el `HttpRequest` ligero del core y devuelven objetos `HttpResponse`.

Son componentes que compones dentro de una aplicación host. La [API HTTP independiente](https://docs.execkernel.org/es/reference/http-api-endpoints/) es otra aplicación Slim, con rutas, DTOs, persistencia y acceso de despliegue propios.

## Identificar primero la superficie

| Superficie | Rutas o entrada invocable | Responsabilidades del host |
| --- | --- | --- |
| Middleware HTTP del core | Start, next/navigate, resume y delete bajo `/execkernel/session`. | Motor, cargador de grafos, almacén de sesiones del core, adaptación HTTP y acceso. |
| Middleware de replay del core | Exportación, replay completo, parcial y comparación bajo `/api/replay`. | Motor de replay, almacén de evidencias/informes, cargador y resolver opcional de ID numérico. |
| API independiente | Seis operaciones de sesión/grafo, incluidas inspect y status. | Su propia aplicación y despliegue configurados. Consulta su referencia. |
| Controlador de escenarios del core | `ExecKernelController::handleNext(array $payload): array`. | Archivos explícitos de escenarios de benchmark y almacén. El método no registra una ruta HTTP. |

`Application/api/public/index.php` del core es una entrada de fixture: carga el bootstrap de pruebas y un grafo de benchmark, construye un almacén en memoria nuevo y delega en el middleware de sesiones. No monta replay ni proporciona un servicio persistente de producción. La composición de rutas y la vida del almacén corresponden al host que integra estos componentes.

## Objetos de petición y respuesta

Ambos están en `ExecKernel\Application\Api\Middleware`.

| Tipo | Constructor y métodos |
| --- | --- |
| `HttpRequest` | `__construct(string $method, string $path, array $body = [], array $query = [], array $headers = [])`. Getters: `getMethod(): string`, `getPath(): string`, `getBody(): array`, `getQuery(): array` y `getHeaders(): array`. |
| `HttpResponse` | `__construct(int $status, array $body)`. Getters: `getStatus(): int`, `getBody(): array` y `getHeaders(): array`; serialización: `toJson(): string`. |

Los adaptadores son independientes de framework y no implementan middleware PSR-15. Tu host interpreta la petición HTTP real, valida su representación JSON y proporciona arrays decodificados de cuerpo/query/cabeceras. El DTO no decodifica JSON ni detecta claves duplicadas en el texto original. Escribe la respuesta con el estado, las cabeceras y el cuerpo JSON devueltos.

`HttpResponse` proporciona `Content-Type: application/json` y, si el cuerpo contiene `trace_id`, `X-Trace-Id`. Sustituye trazas inválidas. `toJson()` conserva números fraccionarios y lanza una excepción si falla la codificación JSON.

## Dependencias del middleware de sesiones

`ExecKernelHttpMiddleware` recibe estos parámetros del constructor, en orden:

| Parámetro | Tipo y valor por defecto |
| --- | --- |
| `engine` | `ExecKernel` del core obligatorio. |
| `loader` | `GraphLoaderInterface` obligatorio. |
| `sessionStore` | `SessionStoreInterface` del core obligatorio. |
| `normalizer` | `HttpRequestNormalizer = new HttpRequestNormalizer()`. |
| `validator` | `FlowRequestValidator = new FlowRequestValidator()`. |
| `responses` | `?FlowHttpResponseFactory = null`; construye la factoría estándar con motor y `ErrorHttpMapper`. |
| `versionValidator` | `?SdkApiCompatibilityValidator = null`. |
| `logger` | `?ExecKernelLoggerInterface = null`; por defecto, logger nulo. |
| `metricsCollector` | `?MetricsAdapterInterface = null`; por defecto, colector nulo. |

La entrada de despacho es `handle(HttpRequest $request): HttpResponse`. Los métodos públicos `start`, `next`, `resume` y `destroy` tienen la misma firma de petición/respuesta. Las llamadas directas a start/next/resume validan su payload, pero no realizan el despacho por ruta/método de `handle`; el host debe enrutarlas correctamente. Destroy directo sigue normalizando y comprobando la ruta de borrado.

### Rutas y campos de sesiones

`handle` normaliza mayúsculas del método y barras finales, y despacha:

| Método y ruta | Campos consumidos |
| --- | --- |
| `POST /execkernel/session/start` | `flow` obligatorio; `context`, `lang`, `session_id` y `timestamp` opcionales. |
| `POST /execkernel/session/next` | `session_id` y `edge_id` obligatorios; `context` y `timestamp` opcionales. |
| `POST /execkernel/session/navigate` | Alias de next con los mismos campos. |
| `POST /execkernel/session/resume` | `session_id` obligatorio; `lang` y `timestamp` opcionales. |
| `DELETE /execkernel/session/{session_id}` | ID de ruta; si hay ID en el cuerpo, debe coincidir. |

| Campo | Regla de entrada |
| --- | --- |
| `flow` | String o entero; un string debe ser no vacío al comprobarlo tras recortar espacios. El validador no impone la regla de entero positivo de la API independiente. El cargador debe resolverlo. |
| `session_id` | String no vacío sin espacios iniciales/finales. Start permite omitirlo o usar null y genera `bin2hex(random_bytes(10))`. |
| `edge_id` | Entero PHP de la petición decodificada; rechaza strings numéricos. |
| `context` | Array PHP; por defecto `[]`. La política del motor valida después claves, valores y límites. Null explícito es inválido. |
| `lang` | String o null opcional. Start/resume utilizan idioma explícito, idioma por defecto del grafo o primer idioma permitido. |
| `timestamp` | Entero o null opcional. Con null el motor proporciona su tiempo; sigue aplicando sus reglas de estado/tiempo. |

Next carga la sesión guardada y utiliza el idioma por defecto/primer permitido del grafo; no consume `lang` ni persiste el idioma de presentación de start. Resume regenera la presentación sin escribir otro estado. Se diferencia de la API independiente, que guarda el idioma de inicio en su snapshot.

Delete decodifica su único segmento de ruta con `rawurldecode`, rechaza escapes de porcentaje mal formados e identidades contradictorias en el cuerpo y llama al borrado del almacén. Métodos/rutas desconocidos producen un error de entrada, HTTP 400 / `EK-INPUT-400`. Aquí no hay rutas inspect ni status.

### Respuestas y persistencia de sesiones

| Operación | Cuerpo correcto, HTTP 200 |
| --- | --- |
| Start / next / navigate | `session_id`, `state`, `payload`, `trace_id` y booleano `persisted`. |
| Resume | `session_id`, `state`, `payload` y `trace_id`. |
| Delete | `session_id`, `deleted: true` y `trace_id`. |

Se utilizan los almacenes condicionales del core cuando declaran soporte: start crea si no existe y next guarda con el hash del estado cargado por el middleware. Los campos de estado o revisión esperada enviados por el cliente no sustituyen ese estado guardado.

Un almacén puede declarar `persisted: false`. El middleware devuelve ese indicador con el resultado calculado y descarta los eventos diferidos de éxito. Si la escritura se confirma, comprueba el contenido del estado devuelto y publica esos eventos. Las excepciones o resultados de guardado incoherentes producen errores de dependencia. Ambos SDK rechazan una respuesta remota que declare expresamente persistencia sin confirmar.

El middleware toma primero la traza de un `traceparent` válido de versión 00, después de `X-Trace-Id` y, si no hay ninguno válido, genera una. Contiene fallos de logger y métricas. El propio middleware no añade autenticación ni limitador de peticiones.

### Declaraciones de versión SDK/API

El validador opcional lee `X-ExecKernel-Api-Version` o `X-Api-Version`, y `X-ExecKernel-Sdk-Version` o `X-Sdk-Version`. También lee `api_version` y `sdk_version` del cuerpo. Declaraciones contradictorias o mal formadas son errores de entrada. Cuando existen ambas versiones, comprueba la matriz; una pareja incompatible produce `EK-VERSION-100`, HTTP 400.

Reconocer un prefijo de versión en el validador no registra una ruta versionada en el normalizador. Los SDK suministrados no envían esas declaraciones automáticamente. Replay no utiliza ese validador; sus campos de versión identifican evidencia histórica o el grafo objetivo. Consulta [Matriz de compatibilidad de versiones](https://docs.execkernel.org/es/reference/version-compatibility/).

## Middleware de replay y puertos requeridos

`ReplayHttpMiddleware` tiene este constructor:

| Parámetro | Tipo y valor por defecto |
| --- | --- |
| `replayEngine` | `ExecKernel\Replay\ReplayEngine` obligatorio. |
| `sessionStore` | `ExecKernel\Application\Api\Replay\ReplaySessionStoreInterface` obligatorio. |
| `graphLoader` | `GraphLoaderInterface` obligatorio. |
| `engine` | `ExecKernel` del core obligatorio para compatibilidad del constructor/factoría de respuestas por defecto. |
| `graphCodeResolver` | `?GraphCodeResolverInterface = null`. |
| `responses` | `?ReplayHttpResponseFactory = null`. |
| `validator` | `?ReplayRequestValidator = null`. |
| `exporter` | `?DebugReplayExporter = null`. |

Su entrada pública es `handle(HttpRequest $request): HttpResponse`. El almacén de evidencias es una interfaz diferente de la de sesiones activas:

```php
loadDebugReplayTrace(string $sessionId): ?array
loadStateExport(string $sessionId): ?array
saveComparisonReport(string $sessionId, array $report): void
loadComparisonReport(string $sessionId): ?array
```

Son firmas de interfaz. Tu implementación proporciona evidencia histórica, guarda informes de comparación y se encarga de su durabilidad, concurrencia y retención. `GraphCodeResolverInterface::resolveGraphCode(int $flowId): string` resuelve un selector numérico del objetivo cuando la reevaluación lo necesita.

El replay estricto reconstruye la traza sin cargar un grafo objetivo. A través de este middleware no dispone de un objeto de grafo histórico, por lo que su nivel de evidencia es `trace_consistency` y la verificación terminal puede ser null. La reevaluación carga el objetivo y comprueba su identidad. Ninguna actualiza una sesión activa. La comparación también escribe un informe y exige releerlo exactamente, incluido su ID único, antes de confirmar el éxito.

## Rutas y selectores de replay

| Método y ruta | Operación |
| --- | --- |
| `GET /api/replay/{session_id}` | Exporta una traza completa o una ventana de inspección. Sólo query; rechaza un cuerpo no vacío. |
| `POST /api/replay/session/{session_id}` | Ejecuta replay de toda la fuente guardada. Sólo cuerpo; rechaza query y selectores de rango. |
| `POST /api/replay/partial` | Ejecuta una ventana inclusiva. Requiere `session_id`, `start_step` y `end_step` en el cuerpo. |
| `POST /api/replay/compare` | Reevalúa contra un objetivo y confirma un informe. Requiere `session_id` en el cuerpo. |

El ID de ruta debe ocupar un solo segmento. Si se proporciona también `session_id` en cuerpo/query, debe coincidir. Replay utiliza el valor de ruta entregado en `HttpRequest`; el host controla cualquier decodificación URL anterior. Rutas/métodos desconocidos producen un error de petición mal formada.

### Query de exportación

| Campo | Valor admitido |
| --- | --- |
| `step` | Un entero representable no negativo o string de dígitos decimales. |
| `range` | String `start-end`; límites inclusivos no negativos y comienzo no mayor que final. |
| `mode` | String opcional `strict` o `reeval`. Se valida, pero no ejecuta replay ni cambia la exportación. |

`step` y `range` son mutuamente excluyentes. Exportar rechaza los selectores de ejecución `start_step`, `end_step` y `replay_mode`. Valida la traza completa antes de seleccionar registros. El resultado filtrado tiene `export_scope: "inspection_window"` y metadatos de ventana; es una vista de inspección, no una traza ejecutable independiente. Sin filtro, devuelve `export_scope: "full_trace"`.

### Cuerpo de ejecución

| Campo | Tipo, valor por defecto y significado |
| --- | --- |
| `replay_mode` | `strict` por defecto en session/partial. Compare utiliza siempre `reeval` y rechaza otro valor explícito. |
| `source_kind` | `debug_trace` por defecto; `state_export_scenario` requiere reevaluación. |
| `graph_code` | Selector string opcional no vacío del objetivo. En reevaluación tiene prioridad sobre un `flow_id` explícito. |
| `flow_id` | Entero JSON opcional. Se utiliza mediante el resolver cuando no hay código de grafo explícito. |
| `graph_version`, `dsl_version`, `engine_version` | Strings opcionales no vacíos de identidad. En strict deben coincidir con la fuente histórica; en reevaluación se comprueban grafo/DSL contra el objetivo cargado. |
| `start_step`, `end_step` | Enteros no negativos o strings de dígitos decimales opcionales. Ambos obligatorios en partial, prohibidos en session completo y opcionales en compare. |
| `overrides` | Objeto que sólo admite `context` opcional. Las claves del contexto son strings; contexto omitido/null implica no sobrescribir. Strict rechaza una sobrescritura no vacía. |
| `allow_side_effects`, `allow_webhooks` | Booleanos o null opcionales. Esta entrada HTTP rechaza true. Omitir, null o false no habilita efectos. |

La ejecución rechaza los selectores de exportación `step`, `range` y `mode`. Otros campos no especificados no son un contrato de extensión admitido; el validador no es un mecanismo general de rechazo de todos los campos desconocidos.

La reevaluación selecciona código de grafo explícito, después ID numérico explícito mediante resolver y después identidad histórica del grafo. Strict comprueba la identidad histórica sin cargar objetivo. Un escenario desde exportación de estado también exige evidencia de reloj fijo y una ventana que comience en cero; no puede aportar un prefijo histórico inexistente.

[Contratos de exportación de estado y replay](https://docs.execkernel.org/es/reference/state-export-replay/) define formatos de fuente, reconstrucción de prefijos, evaluación objetivo y significado de divergencia.

## Ejemplos de petición y campos devueltos

Los ejemplos retoman la evidencia **expense-review** de [Replay](https://docs.execkernel.org/es/state/replay/): la sesión `expense-example` tiene dos elecciones registradas, `101` del nodo `10` al `20` y `102` hacia el terminal `30`. El importe final registrado es `120`. El almacén de replay del host debe devolver previamente esa [traza](https://docs.execkernel.org/examples/state/evidence-trace.json); la reevaluación carga su [definición de grafo](https://docs.execkernel.org/examples/state/evidence-expense-graph.json).

| Operación | Datos mínimos para esa evidencia |
| --- | --- |
| Exportar el segundo paso | `GET /api/replay/expense-example?range=1-1` con cuerpo vacío. |
| Replay estricto completo | `POST /api/replay/session/expense-example` con `{"replay_mode":"strict"}`. |
| Replay estricto parcial | `POST /api/replay/partial` con `{"session_id":"expense-example","start_step":1,"end_step":1}`. |
| Comparar el objetivo original | `POST /api/replay/compare` con `{"session_id":"expense-example","graph_code":"expense-review","engine_version":"0.2.0","allow_side_effects":false,"allow_webhooks":false}`. |

La exportación devuelve `{trace_id, replay}`. La ejecución devuelve:

| Grupo | Campos y significado |
| --- | --- |
| Siempre | `trace_id: string`, `session_id: string`, `mode: string`, `final_node_id: int`, `final_context: array`, `steps: list`, `divergences: list` y `has_divergences: bool`. |
| Resultado de evidencia | Si hay nivel de evidencia: `evidence_level`, `terminal_verified` y `final_timestamp` anulables, y `reconstructed_history` anulable. |
| Reevaluación objetivo | Si hay objetivo: `target_graph_code`, versiones de grafo/DSL/motor objetivo anulables, `attempted_step_count`, `completed_step_count`, `time_basis`, `historical_comparison_complete` y `stop_reason` anulable. |
| Comparación confirmada | `report_id: string` y `report_write_confirmed: true`. |
| Metadatos de fuente | `source_kind`, `source_hash`, identidad/versiones de grafo/flow fuente, `window`, `source_step_count`, `source_evidence_level`, `override_keys`, `comparison_scope` y `uncompared_alternative_outcomes`. |

Cada paso contiene `step_number`, `node_before`, `node_after`, `selected_edge`, `available_edges`, `context_diff`, `timestamp` y `evaluated_conditions`. Una divergencia contiene `step_number`, `type`, `expected`, `actual` y `details`.

En el ejemplo estricto completo, el resultado es nodo `30`, contexto final `{"amount":120}`, ninguna divergencia, nivel `trace_consistency` y `terminal_verified: null`. El replay parcial del paso 1 devuelve el mismo nodo final y reconstruye el historial del prefijo. Compare utiliza `reeval` y devuelve metadatos objetivo y un informe confirmado. Un 200 puede contener divergencias o una parada anticipada; consulta los campos del resultado en lugar de interpretar éxito HTTP como equivalencia.

Los [intercambios completos de HTTP del core](https://docs.execkernel.org/examples/reference/core-http-exchanges.json) incluyen respuestas completas de esas cuatro operaciones y de start/next/resume/navigate/delete, además de peticiones rechazadas. Los ejemplos de sesión activa utilizan el mismo grafo con su sesión `core-reference` y timestamps explícitos; no sobrescriben la traza histórica.

## Contrato de error del core

Las respuestas del core conservan el código del dominio en `error.ek_code`. También devuelven mensaje de catálogo, severidad, contexto filtrado, hint anulable, estado HTTP e ID de traza. Por ejemplo, añadir selectores de rango a la ruta de replay completo devuelve:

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
| Validación de ruta/entrada de sesiones | `EK-INPUT-400` / 400. |
| Entrada o selector de replay mal formado | `EK-API-001` / 400. |
| Campo requerido de replay ausente | `EK-API-002` / 400. |
| Evidencia ausente/incoherente o efectos prohibidos en replay | `EK-REPLAY-001` / 400. |
| Pareja SDK/API declarada incompatible en middleware de sesiones | `EK-VERSION-100` / 400. |
| Escritura de informe sin confirmar | `EK-SYS-002` / 500, con `report_write_confirmed: false` en el contexto de error. |

`ErrorHttpMapper` aplica su mapa explícito y después el estado HTTP válido de la excepción del dominio; `EK-SYS-*` y `EK-INT-*` son errores de servidor. Otros throwables se convierten en 500. Los errores de sesiones utilizan la conversión del motor con datos públicos filtrados. Los errores de replay se construyen sólo desde el catálogo y no se despachan mediante observadores del motor activo.

Replay genera una traza nueva en lugar de adoptar cabeceras de entrada. La API independiente utiliza otro envelope, `error.code/message/details`, y conserva códigos funcionales conocidos del dominio con mensajes públicos fijos. Consulta [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/) para interpretar fallos entre superficies.

## Controlador de escenarios conservado en el core

`ExecKernel\Application\Api\Controllers\ExecKernelController` recibe `ExecKernel $engine`, `string $projectRoot` y `SessionStoreInterface $sessionStore` del core. Su `handleNext(array $payload): array` devuelve `{status, body}` y carga únicamente escenarios de benchmark `S1`–`S5` desde la raíz proporcionada.

Su `ExecKernelRequest::fromArray` separado consume `session`, `edge`, `scenario`, `lang` y `timestamp` obligatorios, además de `persist: bool = false`. Convierte a enteros los valores numéricos de edge/timestamp, a diferencia de los campos enteros estrictos del middleware de sesiones. Puede iniciar un estado ausente y elegir una arista en la misma llamada, devolviendo `{session, payload}`. Este controlador y sus datos de escenarios forman otro contrato de adaptador, no otra ruta de la API independiente ni una forma alternativa de escribir `/execkernel/session/next`.
