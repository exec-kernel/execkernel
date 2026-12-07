---
title: "Referencia del SDK JavaScript"
description: "Consulta las exportaciones JavaScript, las firmas TypeScript, los datos de Session, builders, eventos, el comportamiento del transporte fetch y las instantáneas del cliente."
---

`@execkernel/sdk` (CommonJS): entrada de ejecución `index.js`, tipos `index.d.ts`. `ExecKernelClient` llama al servicio; `Session` contiene el estado local y el payload normalizados. Consulta [Inicio rápido con JavaScript y TypeScript](https://docs.execkernel.org/es/getting-started/javascript-typescript-quickstart/) y [API HTTP](https://docs.execkernel.org/es/reference/http-api-endpoints/).

## Exportaciones del paquete

| Exportación de ejecución | Responsabilidad |
| --- | --- |
| `ExecKernelClient` | Inicia, recupera, inspecciona, consulta el estado y elimina sesiones; hereda `EventEmitter`. |
| `Session` | Datos locales de sesión, operaciones de inicio/selección e importación/exportación de instantáneas. |
| `HttpTransport` | Peticiones JSON mediante fetch nativo o proporcionado. |
| `EventEmitter` | Observadores de aplicación sin garantía de entrega. |
| `ExecKernelError` | Errores normalizados del SDK y remotos. |
| `ContextBuilder`, `EdgeChoiceBuilder` | Builders de entrada inmutables. |
| `PayloadTypeGuards` | Objeto con `isNodePayload` y `isTerminalPayload`. |
| `isNodePayload`, `isTerminalPayload` | Los mismos predicados exportados directamente. |

Los tipos exportados en la raíz son `NodePayload`, `TerminalPayload`, `Payload`, `SessionState`, `SessionHistory`, `SessionTimestamps`, `Context`, `ContextValue`, `BuilderContext`, `BuilderContextValue`, `GraphInspectResponse`, `SessionStatusResponse`, `JsonObject`, `JsonValue` y `DeepReadonly<T>`. La entrada declara también las interfaces de opciones, transporte, instantánea y petición/respuesta descritas más abajo.

`JsonValue` es un escalar, array u objeto JSON; `JsonObject` es `Record<string, JsonValue>`. `DeepReadonly<T>` expone recursivamente propiedades y arrays de solo lectura en TypeScript. Las comprobaciones en ejecución rechazan además números no finitos, enteros fuera del rango seguro, datos circulares, arrays dispersos, accesores y tipos de objeto no admitidos. Una anotación TypeScript no elude esas comprobaciones.

## Opciones del cliente

`new ExecKernelClient(options: ExecKernelClientOptions)` recibe:

| Opción | Tipo | Valor predeterminado y comportamiento |
| --- | --- | --- |
| `baseUrl` | `string` obligatorio | Raíz del servicio HTTP(S); se eliminan las barras finales. Se rechazan información de usuario, query, fragmento, espacios y caracteres de control. |
| `flowId` | `string` obligatorio | Identificador de grafo predeterminado para start e inspect; no debe estar vacío cuando se utiliza. |
| `apiKey` | `string` opcional | Si está presente, se envía como `Authorization: Bearer …`. |
| `fetchImpl` | `typeof fetch` opcional | Fetch global cuando está disponible. Se requiere una implementación de fetch. |
| `lang` | `string` opcional | Se incluye en peticiones de inicio/recuperación y se conserva en los datos locales de Session. |
| `correlationId` | `string \| null` opcional | Valor predeterminado `null`; se incluye como `X-Correlation-Id` cuando está presente. |

Una configuración de URL/fetch no válida puede lanzar `TypeError` durante la construcción. Son errores de configuración, anteriores a una operación asíncrona del SDK.

No se declara ningún rango `engines` de Node. Las declaraciones de tipos hacen referencia a los tipos de fetch.

## Métodos del cliente

Métodos del cliente:

| Método | Resultado y operación |
| --- | --- |
| `startSession(context?: Context): Promise<Session>` | El contexto toma el valor predeterminado `{}`. Inicia una sesión en el servidor y devuelve una Session con su respuesta validada. |
| `inspect(flowId?: string): Promise<GraphInspectResponse>` | Utiliza el identificador proporcionado o el `flowId` del cliente. Envía `{flow}` por POST a `/execkernel/graph/inspect`. |
| `status(sessionId: string): Promise<SessionStatusResponse>` | Realiza GET a `/execkernel/sessions/{encoded-id}/status` y valida cualquier identidad devuelta. |
| `destroy(sessionId: string): Promise<boolean>` | Realiza DELETE a `/execkernel/session/{encoded-id}`; resuelve si `deleted === true`. |
| `restoreSession(session: string \| SessionSnapshotPayload): Promise<Session>` | Utiliza recuperación remota para una referencia que solo contiene el ID; importa localmente cuando el objeto contiene `state` o `payload`. |

Para una cadena o un objeto que solo contiene metadatos de identidad, la recuperación envía por POST `session_id` y el idioma configurado en el **cliente** a `/execkernel/session/resume`. Una instantánea que contiene `state` o `payload` toma la vía de importación local y no realiza ninguna petición. En ambos casos la Session devuelta tiene el transporte y emisor del cliente.

Las respuestas remotas de inicio/selección/recuperación deben incluir un ID de sesión exterior, un objeto de estado y un payload no nulo. El SDK rechaza identidades en conflicto, datos de nodo/terminal incoherentes y `persisted: false`. Una operación fallida no sustituye los datos locales de Session confirmados anteriormente.

## Construcción y accesores de Session

`new Session(args?)` admite `sessionId?: string`, `state?: SessionState` (valor predeterminado `{}`), `payload?: Payload | null` (valor predeterminado `null`), `transport?: SessionTransport | null`, `emitter?: EventEmitter | null`, `flowId?: string`, `lang?: string | null` y `correlationId?: string | null` (valor predeterminado `null`).

Los datos locales de Session no requieren transporte. Las llamadas remotas requieren transporte y el ID de flujo/sesión correspondiente.

| Propiedad o getter | Tipo declarado y significado |
| --- | --- |
| `sessionId` | Cadena opcional de solo lectura que identifica la sesión remota. |
| `state` | `DeepReadonly<SessionState>` de solo lectura. |
| `currentPayload` | `DeepReadonly<Payload> \| null` de solo lectura. |
| `flowId`, `lang`, `correlationId` | Metadatos de configuración de solo lectura; correlación predeterminada null. |
| `currentNode` | `DeepReadonly<NodePayload> \| null`; null para un payload terminal o ausente. |
| `context` | `DeepReadonly<Context> \| null`; null cuando el estado no contiene contexto. |
| `history` | `DeepReadonly<SessionHistory \| number[]> \| null`. Recurre a `edges/nodes` de primer nivel cuando está presente. |
| `timestamps` | `SessionTimestamps \| null`; una proyección nueva de los instantes proporcionados. |
| `transport`, `emitter` | Referencias mutables opcionales al transporte y al objeto observador. |

El estado y el payload se copian, validan y congelan en profundidad; las instantáneas y los instantes son independientes. Las instantáneas reducidas no inventan contexto ni tiempos ausentes.

### Métodos de Session

| Firma | Comportamiento |
| --- | --- |
| `start(context?: Context): Promise<DeepReadonly<Payload>>` | El contexto toma el valor predeterminado `{}`. Envía `flow`, `context` y `lang` opcional por POST a start; sustituye los datos locales tras una respuesta válida. Iniciar de nuevo crea otra sesión en el servidor; no elimina la anterior. |
| `selectEdge(edgeId: number, context?: Context): Promise<DeepReadonly<Payload>>` | Envía por POST `session_id`, `edge_id`, `context` (valor predeterminado `{}`) y `lang` local cuando se proporciona. Actualiza la Session tras la validación y devuelve su payload actual. |
| `import(snapshot: SessionSnapshotPayload): this` | Valida y combina los campos locales proporcionados de forma síncrona. No realiza ninguna petición HTTP. |
| `export(): SessionSnapshotPayload & {state: SessionState; payload: Payload \| null; correlationId: string \| null}` | Devuelve una copia independiente y mutable. |

Un ID de arista debe ser un entero seguro de JavaScript. La API independiente ignora `lang` en `next` aunque Session lo incluya; ese endpoint utiliza el idioma de la instantánea del servidor.

Una Session rechaza operaciones de inicio/selección/importación simultáneas. Las sesiones creadas por un cliente también comparten una protección frente a operaciones en curso para el mismo ID de sesión, que abarca la recuperación remota y la eliminación. Esta protección rechaza el solapamiento con `EK-SESSION-002`; no encola operaciones, no bloquea a otro cliente ni implementa control de concurrencia en el servidor.

## Tipos de datos y normalización

| Tipo | Campos |
| --- | --- |
| `Context` | `Record<string, JsonValue>`. Es el tipo de datos del SDK; la API independiente tiene un contrato de petición más limitado que solo admite escalares. |
| `BuilderContext` | `Record<string, BuilderContextValue>`; los valores son escalares JSON o arrays planos de escalares JSON. |
| `NodePayload` | `type: 'node'`, `nodeId: number`, `edges` obligatorios; `title`, `subtitle`, `description` y `extras` opcionales que admiten null. |
| `TerminalPayload` | `type: 'terminal'`, `nodeId: number`, `outputs` obligatorios; los mismos campos de presentación opcionales. |
| `SessionHistory` | `edges: number[]`, `nodes: number[]`, `overflow_policy: string` opcionales. |
| `SessionTimestamps` | Campos numéricos opcionales `created_at`, `updated_at`, `last_transition_at`. |
| `GraphInspectResponse` | Arrays obligatorios `nodes`, `edges` y `labels`. Los nodos contienen `id/isTerminal`; las aristas contienen `id/fromNode/toNode`; las etiquetas contienen `edgeId/lang/text` y description/extras opcionales. |
| `SessionStatusResponse` | `currentNode: number`, `nodeStatus: string` y `logsTail: unknown[]` opcionales que admiten null. El normalizador de estado actual devuelve null para los campos de estado/registros ausentes. |

`SessionState` hace opcionales sus campos para instantáneas reducidas: `session_id`, `graph_code`, `flow_id` (número/cadena/null), `current_node`, `is_terminal`, `context`, `history` (objeto o lista de números), `edges/nodes` de primer nivel, los tres instantes y `graph_version/dsl_version` que admite null.

Las aristas de nodo contienen `id` y `label`, `from`, `to`, `labels`, `enabled`, `availability` y `disabledReason` opcionales. La disponibilidad es `available | blocked | pending`. Las etiquetas de arista contienen `text` y description/extras opcionales que admiten null. Las salidas terminales contienen una cadena `type` obligatoria y `url`, `label`, `lang`, `content` y `openBehavior` opcionales que admiten null.

Normalización: `nodeId` del payload, `id` de arista, `disabledReason/openBehavior` en camelCase, etiqueta simple de la primera etiqueta si hace falta. Se conservan los campos declarados y extras, no propiedades de salida arbitrarias. El estado conserva los nombres del formato transmitido; los alias en conflicto fallan. Consulta [Payloads de nodo y terminal](https://docs.execkernel.org/es/reference/node-terminal-payloads/).

Ambos predicados admiten `unknown` y protegen `DeepReadonly<NodePayload>` / `DeepReadonly<TerminalPayload>`. Comprueban la estructura normalizada (`type`, `nodeId`), no payloads sin normalizar en snake_case, y no congelan entradas arbitrarias.

### Declaraciones de petición y respuesta

Los tipos de la raíz también incluyen:

| Interfaz | Campos declarados |
| --- | --- |
| `SessionStartPayload` | `flow: string`, `context: Context`, `lang: string` opcionales estos dos últimos. |
| `SessionNavigatePayload` | `session_id: string`, `edge_id: number`, `context: Context` y `lang: string \| null` opcionales estos dos últimos. |
| `SessionResumePayload` | `session_id: string`, `lang: string \| null` opcional. |
| `EdgeChoicePayload` | `edge_id: number`, `context: BuilderContext` y `lang: string` opcionales estos dos últimos. |
| `SessionResponsePayload` | `state: SessionState`, `payload: JsonObject` obligatorios; `session_id`, `persisted: boolean` y `trace_id: string` opcionales. |
| `RequestScope` | `sessionId` y `correlationId` opcionales que admiten null. |
| `SessionTransport` | `post(path: string, body: JsonObject, scope?: RequestScope): Promise<unknown>`. |

Las declaraciones de tipos no eximen de las comprobaciones remotas de identidad/estructura ni de las restricciones de campos del servidor.

## Contrato de instantáneas y ejemplo

`SessionSnapshotPayload` tiene `sessionId`, `state`, `payload`, `flowId` opcionales, `lang` y `correlationId` que admiten null. `SessionSnapshot` es un alias de este tipo. Las exportaciones utilizan identificadores externos en camelCase e incluyen siempre estado, payload e ID de correlación. La importación valida alias, relaciones nodo/payload y orden de instantes. Cambiar la identidad de sesión requiere tanto estado como payload, para evitar mezclar dos sesiones.

Ejemplo de instantánea local (nodo sintético 4 y arista 7; sin backend):

```javascript
const { Session } = require('@execkernel/sdk');

const session = new Session({
  sessionId: 'reference-session',
  state: { current_node: 4, context: { reviewed: false } },
  payload: {
    type: 'node', nodeId: 4, title: 'Review the record',
    edges: [{ id: 7, label: 'Confirm' }],
  },
});
const snapshot = session.export();
snapshot.state.context.reviewed = true;
const restored = new Session().import(snapshot);
```

El contexto original sigue siendo false; el importado es true. Ninguna operación crea, recupera ni rebobina una sesión del backend. Obtén el estado del servidor con `client.restoreSession(sessionId)`.

Ejemplos ejecutables [JavaScript](https://docs.execkernel.org/examples/reference/sdk-js-snapshot.cjs) y [TypeScript](https://docs.execkernel.org/examples/reference/sdk-js-snapshot.cts). Incluyen builders y predicados de payload. Exportación original:

```json
{
  "sessionId": "reference-session",
  "state": {"current_node": 4, "context": {"reviewed": false}},
  "payload": {
    "type": "node",
    "nodeId": 4,
    "title": "Review the record",
    "edges": [{"id": 7, "label": "Confirm"}]
  },
  "correlationId": null
}
```

## Builders

| Builder | Constructor y métodos |
| --- | --- |
| `ContextBuilder` | `constructor(values?: BuilderContext)` con valor predeterminado `{}`; static `from(values?: BuilderContext): ContextBuilder`; `with(key: string, value: BuilderContextValue)`, `remove(key: string)` y `merge(values: BuilderContext)` devuelven un builder nuevo; `toObject()` y `toJSON()` devuelven `BuilderContext`. |
| `EdgeChoiceBuilder` | `constructor(args?: {edgeId?: number \| null; context?: BuilderContext \| ContextBuilder; lang?: string \| null})`. Los valores predeterminados son null, contexto vacío y null. `withEdgeId(number)`, `withContext(BuilderContext \| ContextBuilder)` y `withLang(string \| null)` devuelven un builder nuevo. `toObject()/toJSON()` devuelve `EdgeChoicePayload`; `toJson(): string` devuelve texto JSON. |

Los builders están congelados. ContextBuilder admite null y arrays escalares planos, no listas/objetos anidados. `Context` directo admite JSON más amplio; la API independiente solo admite valores escalares no nulos.

Se requiere un ID de arista al exportar una elección. Se omiten el contexto vacío y el idioma null. Pasa el ID de arista y el contexto exportados a `selectEdge`; ese método no acepta un objeto builder.

## HttpTransport

Su constructor recibe `{baseUrl, apiKey?, fetchImpl?, emitter?, correlationId?, sessionId?}`. Los ID de correlación y sesión toman el valor predeterminado null. Los métodos son `post<T = JsonObject>(path: string, body?: JsonObject, scope?: RequestScope): Promise<T>`, `get<T = JsonObject>(path: string, scope?: RequestScope): Promise<T>` y `delete<T = JsonObject>(path: string, scope?: RequestScope): Promise<T>`. El cuerpo de POST toma el valor predeterminado `{}`. `setSessionId(id: string | null): void` y `setCorrelationId(id: string | null): void` cambian los valores predeterminados de las llamadas directas al transporte.

Un campo scope explícito prevalece sobre el valor predeterminado del transporte, incluido null para omitir esa cabecera. Las operaciones de Session creadas por el cliente proporcionan su propio scope. Las peticiones establecen tipo de contenido JSON, cabeceras Bearer/correlación/sesión opcionales y `redirect: 'manual'`. El SDK no tiene política de reintentos, opción de timeout ni parámetro AbortSignal; cualquier plazo añadido debe proceder de la implementación de fetch que proporciones. No envía automáticamente una declaración de versión SDK/API.

El transporte lee y valida un objeto JSON y rechaza claves duplicadas cuando el texto de respuesta sin procesar está disponible. El tipo de resultado genérico `T` no es una comprobación adicional de esquema en ejecución.

## Errores y eventos

`ExecKernelError` extiende `Error` con `ekCode: string`, `type: string`, `context: JsonObject`, `severity: string` opcional y `hint: string | null` opcional. Su constructor acepta un payload cuyos campos son opcionales: `ek_code`, `type`, `message`, `context`, `severity` y `hint`. TypeScript requiere ese argumento payload; JavaScript en ejecución admite también que no se proporcione ningún argumento. `isCode(prefix: string): boolean` comprueba un prefijo y el método estático `fromUnknown(error: unknown): ExecKernelError` normaliza un error o envoltorio existente.

| Fallo | Resultado |
| --- | --- |
| Datos locales no válidos o instantánea/respuesta incoherente | Normalmente `EK-SESSION-002` con tipo `InvalidState` y `context.field`. Los ID de sesión/entradas de flujo no válidos pueden utilizar `EK-INPUT-400`. |
| Fetch rechaza la petición | `EK-EXTERNAL-000`, tipo `NetworkError`. |
| Respuesta JSON no válida | `EK-SYS-003` para 2xx; `EK-EXTERNAL-000` en otro caso, tipo `InvalidResponse`. |
| HTTP 3xx–5xx o `error` que no es false ni null | Error remoto normalizado; el estado y la cabecera de traza válida se adjuntan al contexto. |
| `persisted: false` explícito | `EK-SYS-002`, tipo `PersistenceError`. |

Los alias de código remoto `ek_code/ekCode/code` deben coincidir; los códigos ausentes o en conflicto recurren a `EK-EXTERNAL-000`. La respuesta de sesión ausente de la API independiente es HTTP 404 / `EK-SESSION-001`, en lugar de un código de sesión de dominio sintetizado. Consulta [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/).

`EventEmitter.on(event: string, handler): () => void` devuelve una función de cancelación de suscripción; `off(event, handler): void` elimina un handler; `emit(event, payload?): void` invoca los observadores. Los handlers pueden devolver promesas, pero la finalización de la operación no las espera; se contienen los errores de listeners lanzados/rechazados.

| Evento del SDK | Payload |
| --- | --- |
| `session:start` | La Session tras un inicio correcto. |
| `session:node` / `session:terminal` | El payload normalizado tras inicio, selección o recuperación. |
| `session:error` | Un `ExecKernelError` reducido con código estructural y metadatos HTTP/de traza seguros. |
| `http:request` / `http:response` | Método estructural, patrón del endpoint y, para respuestas, estado y código de error cuando están disponibles. |

Las proyecciones HTTP/de error omiten credenciales sin procesar y cuerpos de negocio; los eventos de éxito de sesión exponen datos de aplicación. Los arrays de eventos PHP tienen un contrato independiente.

## Alias y formas anteriores admitidos

El estado admite `session_id/sessionId`, `current_node/currentNode/node_id/nodeId` y `is_terminal/isTerminal`. Las declaraciones de respuesta también admiten `sessionId` como ID de sesión. La importación de instantáneas admite `session_id`, `flow_id` y `correlation_id` junto a los identificadores canónicos en camelCase. Se rechazan los alias en conflicto.

Una respuesta fetch proporcionada que solo contiene `json()` se puede utilizar como alternativa anterior; las claves JSON originales duplicadas no se pueden detectar mediante esa interfaz.
