---
title: "Referencia del SDK JavaScript"
description: "Consulta exports, firmas TypeScript, datos de Session, builders, eventos, transporte fetch y snapshots locales del SDK JavaScript."
---

El SDK JavaScript llama al servicio HTTP y mantiene una representación local de cada sesión. `ExecKernelClient` realiza operaciones del servicio; `Session` conserva el último estado y payload validados. Tu aplicación lee ese payload para mostrar opciones o resultados terminales y envía la elección de una arista mediante la sesión.

Esta referencia corresponde al paquete CommonJS `@execkernel/sdk`. Su entrada de runtime es `index.js` y la de TypeScript es `index.d.ts`. Para una secuencia completa, utiliza [SDK JavaScript y TypeScript](https://docs.execkernel.org/es/integration/javascript-typescript-sdk/). Los campos que acepta el servidor se especifican por separado en [Endpoints de la API HTTP](https://docs.execkernel.org/es/reference/http-api-endpoints/).

## Exports del paquete

| Export de runtime | Responsabilidad |
| --- | --- |
| `ExecKernelClient` | Iniciar, recuperar, inspeccionar, consultar el estado y borrar sesiones; hereda de `EventEmitter`. |
| `Session` | Datos locales de sesión, operaciones start/select e importación/exportación de snapshots. |
| `HttpTransport` | Peticiones JSON mediante fetch nativo o inyectado. |
| `EventEmitter` | Observadores de aplicación de mejor esfuerzo. |
| `ExecKernelError` | Errores normalizados del SDK y del servidor. |
| `ContextBuilder`, `EdgeChoiceBuilder` | Builders inmutables de entradas. |
| `PayloadTypeGuards` | Objeto con `isNodePayload` e `isTerminalPayload`. |
| `isNodePayload`, `isTerminalPayload` | Los mismos predicados exportados directamente. |

Los tipos exportados desde la raíz son `NodePayload`, `TerminalPayload`, `Payload`, `SessionState`, `SessionHistory`, `SessionTimestamps`, `Context`, `ContextValue`, `BuilderContext`, `BuilderContextValue`, `GraphInspectResponse`, `SessionStatusResponse`, `JsonObject`, `JsonValue` y `DeepReadonly<T>`. La entrada también declara las interfaces de opciones, transporte, snapshots y peticiones/respuestas descritas más abajo.

`JsonValue` es un escalar, array u objeto JSON; `JsonObject` es `Record<string, JsonValue>`. `DeepReadonly<T>` expone recursivamente propiedades y arrays readonly en TypeScript. Las comprobaciones del runtime también rechazan números no finitos, enteros fuera del rango seguro, datos circulares, arrays dispersos, accesores y tipos de objeto no admitidos. Una anotación TypeScript no evita esas comprobaciones.

## Opciones del cliente

`new ExecKernelClient(options: ExecKernelClientOptions)` recibe:

| Opción | Tipo | Valor por defecto y comportamiento |
| --- | --- | --- |
| `baseUrl` | `string` obligatorio | Raíz HTTP(S); elimina las barras finales. Rechaza información de usuario, query, fragmento, espacios y caracteres de control. |
| `flowId` | `string` obligatorio | Identificador de grafo por defecto para start e inspect; debe ser no vacío al utilizarlo. |
| `apiKey` | `string` opcional | Si existe, se envía como `Authorization: Bearer …`. |
| `fetchImpl` | `typeof fetch` opcional | Fetch global si está disponible. Se requiere una implementación de fetch. |
| `lang` | `string` opcional | Se incluye en peticiones start/resume y queda en los datos locales de Session. |
| `correlationId` | `string \| null` opcional | Por defecto `null`; se incluye como `X-Correlation-Id` cuando existe. |

Una configuración inválida de URL/fetch puede lanzar `TypeError` durante la construcción. Son errores de configuración, anteriores a una operación asíncrona del SDK.

El paquete no declara una versión mínima de Node en un campo `engines`. Sus declaraciones utilizan tipos de fetch; su typecheck emplea TypeScript 5.9.3 con las bibliotecas `ES2022,DOM`. Son las opciones de desarrollo declaradas, no otro procedimiento de instalación del runtime.

## Métodos del cliente

Estas son firmas TypeScript de consulta:

| Método | Resultado y operación |
| --- | --- |
| `startSession(context?: Context): Promise<Session>` | Contexto por defecto `{}`. Inicia una sesión del servidor y devuelve una Session con la respuesta validada. |
| `inspect(flowId?: string): Promise<GraphInspectResponse>` | Utiliza el ID proporcionado o el `flowId` del cliente. Envía `{flow}` a `/execkernel/graph/inspect`. |
| `status(sessionId: string): Promise<SessionStatusResponse>` | Consulta `/execkernel/sessions/{encoded-id}/status` y valida la identidad devuelta, si existe. |
| `destroy(sessionId: string): Promise<boolean>` | Borra `/execkernel/session/{encoded-id}`; resuelve si `deleted === true`. |
| `restoreSession(session: string \| SessionSnapshotPayload): Promise<Session>` | Utiliza resume remoto para una referencia que sólo identifica la sesión; importa localmente si el objeto contiene `state` o `payload`. |

Para un string o un objeto que sólo contiene metadatos de identidad, la recuperación envía `session_id` y el idioma configurado en el **cliente** a `/execkernel/session/resume`. Un snapshot con `state` o `payload` toma la rama de importación local y no hace ninguna petición. En ambos casos la Session devuelta tiene el transporte y el emisor del cliente.

Las respuestas remotas de start/select/resume deben incluir ID de sesión exterior, objeto de estado y payload no nulo. El SDK rechaza identidades contradictorias, incoherencias entre nodo/terminal y `persisted: false`. Un fallo no sustituye los datos locales previamente confirmados de la Session.

## Construcción y accesores de Session

`new Session(args?)` admite `sessionId?: string`, `state?: SessionState` (por defecto `{}`), `payload?: Payload | null` (por defecto `null`), `transport?: SessionTransport | null`, `emitter?: EventEmitter | null`, `flowId?: string`, `lang?: string | null` y `correlationId?: string | null` (por defecto `null`).

Por tanto, una Session puede existir como datos locales sin transporte. Las operaciones remotas requieren un transporte compatible y el identificador de grafo/sesión correspondiente.

| Propiedad o getter | Tipo declarado y significado |
| --- | --- |
| `sessionId` | String opcional readonly que identifica la sesión remota. |
| `state` | `DeepReadonly<SessionState>` readonly. |
| `currentPayload` | `DeepReadonly<Payload> \| null` readonly. |
| `flowId`, `lang`, `correlationId` | Metadatos de configuración readonly; correlación vale null por defecto. |
| `currentNode` | `DeepReadonly<NodePayload> \| null`; null para un terminal o cuando falta payload. |
| `context` | `DeepReadonly<Context> \| null`; null cuando el estado no contiene contexto. |
| `history` | `DeepReadonly<SessionHistory \| number[]> \| null`. Recurre a `edges/nodes` exteriores si existen. |
| `timestamps` | `SessionTimestamps \| null`; proyección nueva de los timestamps presentes. |
| `transport`, `emitter` | Referencias opcionales y modificables al transporte y al objeto observador. |

El runtime copia, valida y congela en profundidad el estado y el payload. Los snapshots exportados y la proyección de timestamps son datos separados. La forma opcional admite snapshots reducidos antiguos; no se inventan timestamps ni contexto ausentes.

### Métodos de Session

| Firma | Comportamiento |
| --- | --- |
| `start(context?: Context): Promise<DeepReadonly<Payload>>` | Contexto por defecto `{}`. Envía `flow`, `context` y `lang` opcional a start; sustituye los datos locales tras validar la respuesta. Volver a iniciar crea otra sesión remota; no borra la anterior. |
| `selectEdge(edgeId: number, context?: Context): Promise<DeepReadonly<Payload>>` | Envía `session_id`, `edge_id`, `context` (por defecto `{}`) y `lang` local si existe. Actualiza la Session tras validar y devuelve su payload actual. |
| `import(snapshot: SessionSnapshotPayload): this` | Valida y combina de forma síncrona los campos locales proporcionados. No realiza peticiones HTTP. |
| `export(): SessionSnapshotPayload & {state: SessionState; payload: Payload \| null; correlationId: string \| null}` | Devuelve una copia separada y modificable. |

Un ID de arista debe ser un entero seguro de JavaScript. La API independiente ignora `lang` en `next` aunque Session lo incluya; ese endpoint utiliza el idioma del snapshot del servidor.

Una Session rechaza operaciones start/select/import solapadas. Las sesiones creadas por un mismo cliente también comparten un control de operación en curso para el mismo ID, que cubre recuperación remota y borrado. El solapamiento produce `EK-SESSION-002`; ese control no encola operaciones, no bloquea otro cliente ni implementa la concurrencia del servidor.

## Tipos de datos y normalización

| Tipo | Campos |
| --- | --- |
| `Context` | `Record<string, JsonValue>`. Es el tipo de datos del SDK; la API independiente tiene un contrato de entrada más restringido, sólo con escalares. |
| `BuilderContext` | `Record<string, BuilderContextValue>`; los valores son escalares JSON o arrays planos de escalares JSON. |
| `NodePayload` | `type: 'node'`, `nodeId: number` y `edges` obligatorios; `title`, `subtitle`, `description` y `extras` opcionales y anulables. |
| `TerminalPayload` | `type: 'terminal'`, `nodeId: number` y `outputs` obligatorios; los mismos campos opcionales de presentación. |
| `SessionHistory` | `edges: number[]`, `nodes: number[]` y `overflow_policy: string` opcionales. |
| `SessionTimestamps` | Campos numéricos opcionales `created_at`, `updated_at` y `last_transition_at`. |
| `GraphInspectResponse` | Arrays obligatorios `nodes`, `edges` y `labels`. Los nodos contienen `id/isTerminal`; las aristas, `id/fromNode/toNode`; las etiquetas, `edgeId/lang/text` y description/extras opcionales. |
| `SessionStatusResponse` | `currentNode: number`, `nodeStatus: string` y `logsTail: unknown[]` opcionales y anulables. El normalizador actual devuelve null cuando faltan estado/logs. |

`SessionState` deja sus campos opcionales para snapshots reducidos: `session_id/sessionId`, `graph_code`, `flow_id` (number/string/null), alias de nodo actual `current_node/currentNode/node_id/nodeId`, `is_terminal/isTerminal`, `context`, `history` (objeto o lista de números), `edges/nodes` exteriores, los tres timestamps y `graph_version/dsl_version` anulables.

Las aristas de nodo contienen `id` y, opcionalmente, `label`, `from`, `to`, `labels`, `enabled`, `availability` y `disabledReason`. Disponibilidad admite `available | blocked | pending`. Las etiquetas contienen `text` y description/extras opcionales y anulables. Los outputs terminales contienen un `type` string obligatorio y `url`, `label`, `lang`, `content` y `openBehavior` opcionales y anulables.

El runtime normaliza el ID del payload a `nodeId` y el de las aristas a `id`, convierte `disabled_reason/open_behavior` a camelCase y deriva la etiqueta simple de una arista de su primera etiqueta cuando hace falta. Conserva los campos declarados del payload y sus extras, no propiedades arbitrarias adicionales de outputs. El estado mantiene sus nombres de campo validados del wire; no se convierte globalmente a camelCase. Los alias contradictorios producen un fallo. [Payloads de nodo y terminal](https://docs.execkernel.org/es/reference/node-terminal-payloads/) explica los campos del motor.

Ambos predicados reciben `unknown` y actúan como guarda TypeScript para `DeepReadonly<NodePayload>` o `DeepReadonly<TerminalPayload>`. Comprueban la forma normalizada proporcionada, incluidos `type` y `nodeId`. No reparan un payload snake_case ni congelan un objeto de entrada arbitrario. El payload propio de Session ya está normalizado y congelado.

### Declaraciones de peticiones y respuestas

Los tipos de la raíz también incluyen:

| Interfaz | Campos declarados |
| --- | --- |
| `SessionStartPayload` | `flow: string`; `context: Context` y `lang: string` opcionales. |
| `SessionNavigatePayload` | `session_id: string`, `edge_id: number`; `context: Context` y `lang: string \| null` opcionales. |
| `SessionResumePayload` | `session_id: string`; `lang: string \| null` opcional. |
| `EdgeChoicePayload` | `edge_id: number`; `context: BuilderContext` y `lang: string` opcionales. |
| `SessionResponsePayload` | `state: SessionState` y `payload: JsonObject` obligatorios; `session_id/sessionId`, `persisted: boolean` y `trace_id: string` opcionales. |
| `RequestScope` | `sessionId` y `correlationId` opcionales y anulables. |
| `SessionTransport` | `post(path: string, body: JsonObject, scope?: RequestScope): Promise<unknown>`. |

Estas declaraciones describen datos representables. La validación remota sigue exigiendo identidad y coherencia de estado/payload, y el servidor sigue determinando qué campos de petición consume.

## Builders

| Builder | Constructor y métodos |
| --- | --- |
| `ContextBuilder` | `constructor(values?: BuilderContext)`, por defecto `{}`; `from(values?: BuilderContext): ContextBuilder` estático; `with(key: string, value: BuilderContextValue)`, `remove(key: string)` y `merge(values: BuilderContext)` devuelven un builder nuevo; `toObject()` y `toJSON()` devuelven `BuilderContext`. |
| `EdgeChoiceBuilder` | `constructor(args?: {edgeId?: number \| null; context?: BuilderContext \| ContextBuilder; lang?: string \| null})`. Valores por defecto: null, contexto vacío y null. `withEdgeId(number)`, `withContext(BuilderContext \| ContextBuilder)` y `withLang(string \| null)` devuelven un builder nuevo. `toObject()/toJSON()` devuelven `EdgeChoicePayload`; `toJson(): string` devuelve texto JSON. |

Las instancias están congeladas. Los valores del contexto pueden incluir null y arrays planos de escalares; el builder de conveniencia rechaza objetos/listas anidados. `Context` directo admite más datos JSON, mientras que la API independiente rechaza valores null, array y objeto en el contexto de entrada. Construir un builder correctamente no equivale a superar la validación del servidor.

El ID de arista es obligatorio al exportar una elección. Se omiten el contexto vacío y el idioma null. Pasa el ID y el contexto exportados a `selectEdge`; ese método no acepta un builder.

## Contrato de snapshot y ejemplo

`SessionSnapshotPayload` tiene `sessionId/session_id`, `state`, `payload`, `flowId/flow_id`, `lang` anulable y `correlationId/correlation_id` anulable, todos opcionales. `SessionSnapshot` es un alias de este tipo. La exportación utiliza identificadores exteriores camelCase e incluye siempre estado, payload e ID de correlación. La importación valida alias, relaciones entre nodo/payload y orden de timestamps. Cambiar la identidad requiere estado y payload para evitar mezclar dos sesiones.

Este ejemplo construye una representación local de una pantalla de revisión en el nodo `4` con la arista de confirmación `7`. Muestra el tratamiento de los datos sin un grafo ni un backend en ejecución:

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

La sesión original conserva `reviewed: false`; la representación importada tiene `reviewed: true` y el mismo título. Ninguna de esas operaciones crea, recupera ni retrocede una sesión del backend. Utiliza `client.restoreSession(sessionId)` para consultar su estado actual.

Descarga el [ejemplo JavaScript](https://docs.execkernel.org/examples/reference/sdk-js-snapshot.cjs) o su [equivalente TypeScript](https://docs.execkernel.org/examples/reference/sdk-js-snapshot.cts). También muestran builders inmutables y la guarda de payload. Una nueva exportación de la sesión original produce:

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

## HttpTransport

Su constructor recibe `{baseUrl, apiKey?, fetchImpl?, emitter?, correlationId?, sessionId?}`. Los IDs de correlación y sesión son null por defecto. Los métodos son `post<T = JsonObject>(path: string, body?: JsonObject, scope?: RequestScope): Promise<T>`, `get<T = JsonObject>(path: string, scope?: RequestScope): Promise<T>` y `delete<T = JsonObject>(path: string, scope?: RequestScope): Promise<T>`. El cuerpo de post es `{}` por defecto. `setSessionId(id: string | null): void` y `setCorrelationId(id: string | null): void` cambian los valores por defecto para llamadas directas al transporte.

Un campo explícito del scope sustituye al valor por defecto, incluido null para omitir la cabecera. Las operaciones Session creadas por el cliente proporcionan su propio scope. Las peticiones incluyen content type JSON, cabeceras opcionales de bearer/correlación/sesión y `redirect: 'manual'`. El SDK no tiene política de reintento, opción de timeout ni parámetro AbortSignal; cualquier plazo añadido depende de la implementación fetch que proporciones. No envía automáticamente una declaración de versión SDK/API.

El transporte lee y valida un objeto JSON y rechaza claves duplicadas cuando dispone del texto original. La alternativa para respuestas inyectadas antiguas puede proporcionar sólo `json()`, que no permite detectar claves duplicadas en el texto original. El tipo genérico de resultado `T` no añade una validación de esquema en runtime.

## Errores y eventos

`ExecKernelError` extiende `Error` con `ekCode: string`, `type: string`, `context: JsonObject`, `severity: string` opcional y `hint: string | null` opcional. Su constructor acepta un payload con todos los campos opcionales: `ek_code`, `type`, `message`, `context`, `severity` y `hint`. TypeScript exige proporcionar ese argumento; JavaScript también admite omitirlo en runtime. `isCode(prefix: string): boolean` comprueba un prefijo y `fromUnknown(error: unknown): ExecKernelError` estático normaliza un error o envelope.

| Fallo | Resultado |
| --- | --- |
| Datos locales inválidos o snapshot/respuesta incoherente | Habitualmente `EK-SESSION-002`, tipo `InvalidState` y `context.field`. Los IDs de sesión o entradas de flow inválidos pueden utilizar `EK-INPUT-400`. |
| Fetch rechaza la petición | `EK-EXTERNAL-000`, tipo `NetworkError`. |
| Respuesta JSON inválida | `EK-SYS-003` para 2xx; `EK-EXTERNAL-000` en los demás casos, tipo `InvalidResponse`. |
| HTTP 3xx–5xx o `error` distinto de false y null | Error remoto normalizado; añade estado y cabecera válida de traza al contexto. |
| `persisted: false` explícito | `EK-SYS-002`, tipo `PersistenceError`. |

Los alias remotos `ek_code/ekCode/code` deben coincidir; códigos ausentes o contradictorios se convierten en `EK-EXTERNAL-000`. La API independiente responde a una sesión ausente con HTTP 404 / `EK-SESSION-001`, sin sintetizar un código de sesión del dominio. Consulta [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/).

`EventEmitter.on(event: string, handler): () => void` devuelve una función para cancelar la suscripción; `off(event, handler): void` elimina el handler; `emit(event, payload?): void` invoca los observadores. Los handlers pueden devolver promesas, pero la operación no espera a que terminen; sus excepciones/rechazos quedan contenidos.

| Evento del SDK | Payload |
| --- | --- |
| `session:start` | La Session después de iniciar correctamente. |
| `session:node` / `session:terminal` | Payload normalizado tras inicio, selección o recuperación. |
| `session:error` | `ExecKernelError` reducido con código estructural y metadatos seguros de HTTP/traza. |
| `http:request` / `http:response` | Método y patrón de endpoint estructurales y, para respuestas, estado y código de error cuando están disponibles. |

Estos payloads difieren de los arrays de eventos PHP. La proyección estructural de HTTP/errores omite credenciales y cuerpos de negocio; los eventos de sesión correcta exponen datos de aplicación. Tu aplicación decide cómo los utilizan esos observadores.
