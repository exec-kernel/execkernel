---
title: "Referencia del SDK PHP"
description: "Consulta firmas, valores por defecto, DTOs, hidratación, transportes y excepciones del SDK PHP para integraciones locales y HTTP."
---

El SDK PHP presenta las operaciones de sesión mediante objetos tipados. Un cliente local llama a un adaptador PHP en el mismo proceso; un cliente HTTP envía peticiones a un servidor e hidrata sus respuestas. Ambos implementan `ExecKernelClientInterface`, pero la persistencia, el idioma y el transporte dependen de componentes distintos.

Esta página permite consultar una llamada o un objeto devuelto. Las secuencias completas están en [SDK PHP local](https://docs.execkernel.org/es/integration/local-php-sdk/) y [SDK PHP remoto](https://docs.execkernel.org/es/integration/remote-php-sdk/). El [índice de firmas legible por máquina](https://docs.execkernel.org/examples/reference/sdk-php-signatures.json) incluye métodos públicos, valores por defecto y propiedades de los DTOs. La visibilidad pública no convierte por sí sola una utilidad de implementación en un punto de extensión admitido; los métodos internos están marcados en el índice.

## Namespaces y construcción

| Responsabilidad | Namespace y tipos |
| --- | --- |
| Clientes | `ExecKernel\Client\ExecKernelClient`, `ExecKernelLocalClient`, `ExecKernelHttpClient`, `ExecKernelLocalAdapter` |
| Transportes | `ExecKernel\Client\HttpTransport`, `GuzzleTransport` |
| Puertos | `ExecKernel\Client\Contracts\ExecKernelClientInterface`, `LocalEngineInterface`, `TransportInterface` |
| Configuración | `ExecKernel\Config\Config`; `ExecKernel\Utils\RetryPolicy` |
| Composición sobre archivos | `ExecKernel\Bootstrap\ExecKernelLocalBootstrap` |
| Utilidades de datos | `ExecKernel\Builders\ContextBuilder`, `EdgeChoiceBuilder`, `SessionSnapshotBuilder` |
| Objetos devueltos | `ExecKernel\DTO\SessionStateDTO`, `NodePayloadDTO`, `TerminalPayloadDTO`, `GraphInspectionDTO`, `SessionStatusDTO`, `ErrorDTO` |
| Conversión y observación | `ExecKernel\Serializer\PayloadHydrator`, `StateSerializer`; `ExecKernel\Utils\SdkEventDispatcher`, `ExecKernelErrorMapper` |

Los nombres abreviados de las tablas siguientes pertenecen a estos namespaces. El motor, el cargador de grafos y el almacén que recibe el adaptador son tipos del core; `LocalEngineInterface` es un puerto propio del SDK.

| Constructor | Argumentos, en orden |
| --- | --- |
| `ExecKernelClient` | `Config $config`, `?LocalEngineInterface $engine = null`, `?TransportInterface $transport = null`, `?SdkEventDispatcher $dispatcher = null` |
| `ExecKernelLocalClient` | `LocalEngineInterface $engine`, `?SdkEventDispatcher $dispatcher = null` |
| `ExecKernelHttpClient` | `Config $config`, `?TransportInterface $transport = null`, `?SdkEventDispatcher $dispatcher = null` |
| `ExecKernelLocalAdapter` | `ExecKernel $engine`, `GraphLoaderInterface $loader` y `SessionStoreInterface $sessionStore` del core; `?callable $sessionIdFactory = null` |

`ExecKernelClient` delega según `$config->isLocal()`. La configuración local requiere un puerto de motor; si falta, lanza `InvalidArgumentException`. La configuración HTTP selecciona `HttpTransport` cuando no proporcionas otro transporte. El adaptador local genera el ID con `bin2hex(random_bytes(10))`, salvo que tu factoría lo proporcione.

`ExecKernelLocalBootstrap::fromFilesystem(string $graphDirectory, string $sessionDirectory, array $graphRepository = [], ?callable $sessionIdFactory = null, ?ExecKernelFactory $engineFactory = null): ExecKernelLocalAdapter` compone un motor, un `LocalGraphLoader` y un `FilesystemSessionStore`. El repositorio opcional relaciona identificadores string o enteros con arrays de definición. Devuelve un adaptador que puedes pasar a un cliente local.

## Config y valores por defecto

| Parámetro del constructor | Tipo y valor por defecto | Significado |
| --- | --- | --- |
| `baseUrl` | `string` obligatorio | Raíz del servicio HTTP; `baseUrl()` elimina las barras finales. |
| `authToken` | `?string = null` | Se envía como token bearer. |
| `retryPolicy` | `?RetryPolicy = null` | `retryPolicy()` devuelve una política sin reintentos si se omite. |
| `timeoutSeconds` | `int = 10` | Timeout positivo utilizado por el transporte nativo de streams. |
| `local` | `bool = false` | Selecciona la delegación local de `ExecKernelClient`. |
| `correlationId` | `?string = null` | Cabecera opcional `X-Correlation-Id`. |

`Config::local(): Config` proporciona el marcador local y omite la validación de URL. En HTTP, la URL debe tener esquema `http` o `https` y host, sin información de usuario, query, fragmento, espacios ni caracteres de control. Una URL inválida o un timeout no positivo lanza `InvalidArgumentException`.

Los accesores son `baseUrl(): string`, `authToken(): ?string`, `retryPolicy(): RetryPolicy`, `timeoutSeconds(): int`, `isLocal(): bool` y `correlationId(): ?string`. Serializar o deserializar la configuración lanza `LogicException`: proporciona la configuración expresamente al construir otro cliente.

## Operaciones de sesión

Las tres clases de cliente exponen estas firmas exactas de la interfaz. El bloque es un listado de firmas, no un programa ejecutable:

```php
start(string $flowId, array $context = [], ?string $lang = null): SessionStateDTO
navigate(SessionStateDTO $state, int $edgeId, array $context = []): SessionStateDTO
resume(string $sessionId, ?string $lang = null): SessionStateDTO
destroy(string $sessionId): bool
inspect(string $flowId): GraphInspectionDTO
status(string $sessionId): SessionStatusDTO
```

En las llamadas del SDK, el identificador de grafo es un string. La API HTTP independiente también admite un entero JSON en su propio contrato de petición.

| Llamada | Comportamiento del adaptador local | Petición del cliente HTTP |
| --- | --- | --- |
| `start` | Carga el grafo, crea una sesión, confirma que se ha guardado y devuelve el estado. | `POST /execkernel/session/start`: `flow`, `context` si no está vacío y `lang` opcional. |
| `navigate` | Recarga la sesión mediante `$state->sessionId`; utiliza `$state->lang` para la presentación y el contexto separado como actualización. | `POST /execkernel/session/next`: `session_id`, `edge_id` y `context` si no está vacío. No envía el estado ni el idioma del DTO. |
| `resume` | Carga el estado guardado y regenera el payload sin guardarlo. | `POST /execkernel/session/resume`: `session_id` y `lang` opcional. |
| `destroy` | Llama al borrado idempotente del almacén y devuelve su confirmación como `true`. | `DELETE /execkernel/session/{encoded-session-id}`; devuelve si `deleted === true`. |
| `inspect` | Carga y proyecta nodos, aristas y etiquetas del grafo. | `POST /execkernel/graph/inspect`: `flow`. |
| `status` | Resuelve la posición guardada y su grafo; devuelve `active` o `terminal`, con `logsTail = null`. | `GET /execkernel/sessions/{encoded-session-id}/status`. |

El DTO pasado a `navigate` local no sustituye el contexto, el nodo ni el historial guardados. El adaptador evalúa la arista contra la sesión del almacén. Utiliza escrituras condicionales cuando el almacén del core declara que las admite; una escritura sin confirmar produce `EK-SYS-002`, y los eventos diferidos de éxito sólo se publican tras la confirmación.

El adaptador local utiliza el idioma explícito, después el idioma por defecto del grafo y, si falta, el primero permitido. El estado de sesión del core no persiste ese idioma de presentación. La API independiente conserva el idioma de inicio en su propio snapshot; el idioma pasado a `resume` afecta a esa respuesta sin cambiar las siguientes llamadas a `next`. Consulta [Endpoints de la API HTTP](https://docs.execkernel.org/es/reference/http-api-endpoints/) para ese contrato del servidor.

### Implementar el puerto local

`LocalEngineInterface` expone `start(string $flowId, array $context = [], ?string $lang = null): array`, `next(array $state, int $edgeId, array $context = []): array`, `restore(string $sessionId, ?string $lang = null): array`, `destroy(string $sessionId): array`, `inspect(string $flowId): array` y `status(string $sessionId): array`.

El cliente hidrata los arrays de sesión, inspección y estado con las reglas siguientes. `destroy` espera un booleano `deleted`. Tu puerto se encarga de la ejecución y la persistencia; implementar esos nombres de método no proporciona por sí solo la confirmación de escritura ni las escrituras condicionales del adaptador estándar.

## DTOs de sesión y payload

Las propiedades siguientes son públicas y readonly. Los constructores de sesión y payload copian y validan los arrays de datos.

| Tipo | Parámetros del constructor y propiedades públicas |
| --- | --- |
| `SessionStateDTO` | `string $sessionId`, `int $nodeId`, `array $context = []`, `array $history = []`, `bool $isTerminal = false`, `NodePayloadDTO\|TerminalPayloadDTO\|null $payload = null`, `?string $lang = null` |
| `NodePayloadDTO` | `int $nodeId`; strings obligatorios pero anulables `$title`, `$subtitle`, `$description`; `array $edges` obligatorio; `?array $extras = null` |
| `TerminalPayloadDTO` | `int $nodeId`, `array $outputs`, `?string $title = null`, `?string $subtitle = null`, `?string $description = null`, `?array $extras = null` |
| `GraphInspectionDTO` | Arrays obligatorios `$nodes`, `$edges`, `$labels`. |
| `SessionStatusDTO` | `int $currentNode`, `?string $nodeStatus = null`, `?array $logsTail = null`. |
| `ErrorDTO` | `string $ekCode`, `string $message`, `string $severity = 'error'`, `array $context = []`, `?string $hint = null`, `array $details = []`. También expone `code` como alias de `ekCode`. |

El nodo y la clase de terminal del payload deben coincidir con `nodeId` e `isTerminal` de la sesión. Las aristas y los outputs siguen siendo arrays de registros, sin clases DTO PHP propias. Las aristas tienen identificador entero y pueden incluir etiquetas, nodos de origen/destino, disponibilidad y motivo de bloqueo. Los outputs contienen datos que interpreta tu aplicación, como contenido o una URL. [Payloads de nodo y terminal](https://docs.execkernel.org/es/reference/node-terminal-payloads/) detalla sus campos.

`SessionStateDTO` es una representación reducida del SDK. No tiene propiedades para versiones del grafo, revisiones ni timestamps, aunque el `state` de la respuesta del servidor contenga más campos.

## Hidratación y serialización

Llama a los métodos de hidratación mediante una instancia `new PayloadHydrator()`. `StateSerializer::encode` y `decode` son métodos estáticos.

| Método | Entrada y resultado |
| --- | --- |
| `hydrateSessionState(array $data): SessionStateDTO` | Array de sesión con ID y nodo actual; contexto e historial ausentes se convierten en arrays vacíos y el payload ausente en `null`. |
| `hydrateInspection(array $data): GraphInspectionDTO` | Proyección de grafo directa o bajo `graph` o `data`; requiere listas de nodos, aristas y etiquetas. |
| `hydrateStatus(array $data): SessionStatusDTO` | Campos de estado directos o bajo `status`. |
| `hydrateError(array $data): ErrorDTO` | Envelope compartido de errores normalizado en código y metadatos. |
| `StateSerializer::encode(SessionStateDTO $state): string` | Representación JSON del DTO del SDK. |
| `StateSerializer::decode(string $json): SessionStateDTO` | Decodifica e hidrata esa representación; rechaza claves JSON duplicadas. |

El hidratador admite `session_id/sessionId`; los alias de nodo actual `node_id/nodeId/current_node/currentNode`; e `is_terminal/isTerminal`. Los payloads admiten `node_id/nodeId` y, si falta `type`, lo deducen de la presencia de exactamente uno de `edges` u `outputs`. Los alias contradictorios, las identidades de payload incompatibles, los tipos inválidos y los IDs de arista duplicados producen `ExecKernelInvalidStateException`.

El cliente HTTP también acepta datos de sesión dentro de `state`, incorpora campos exteriores compatibles y comprueba el ID de sesión devuelto. Rechaza `persisted: false` con `EK-SYS-002`; la API independiente no incluye ese indicador. El idioma solicitado en start/resume puede completar el DTO cuando no llega `lang`; `navigate` no tiene esa alternativa.

La serialización conserva esta representación reducida. Decodificarla no restaura una sesión del backend ni produce el formato de persistencia del core. `StateSerializer::toArray` está marcado como interno; utiliza `encode/decode` para la conversión JSON pública.

## Builders

Los métodos devuelven un builder nuevo; conserva el resultado. Producir un array no ejecuta una operación de sesión.

| Builder | Constructor y métodos |
| --- | --- |
| `ContextBuilder` | `__construct(array $values = [])`; `from(array $values = []): self` estático; `with(string $key, mixed $value): self`; `remove(string $key): self`; `merge(array $values): self`; `toArray(): array`; `toJson(): string`. |
| `EdgeChoiceBuilder` | `__construct(?int $edgeId = null, array $context = [], ?string $lang = null)`; `withEdgeId(int $edgeId): self`; `withContext(array\|ContextBuilder $context): self`; `withLang(?string $lang): self`; `toArray(): array`; `toJson(): string`. |
| `SessionSnapshotBuilder` | `__construct(?string $sessionId = null, ?array $state = null, ?array $payload = null, string\|int\|null $flowId = null, ?string $lang = null, ?string $correlationId = null)`; `fromArray(array $snapshot): self` estático; `toArray(): array`; `toJson(): string`. |

Las actualizaciones del snapshot son `withSessionId(?string $sessionId)`, `withState(?array $state)`, `withPayload(?array $payload)`, `withFlowId(string|int|null $flowId)`, `withLang(?string $lang)` y `withCorrelationId(?string $correlationId)`; todas devuelven `self`.

`ContextBuilder` requiere claves string y admite escalares, `null` y listas planas de escalares o nulls. Rechaza objetos anidados, listas anidadas y datos ajenos a JSON. Los arrays de contexto pasados directamente al cliente tienen una comprobación más amplia; ninguna de las dos determina lo que acepta la política del runtime o el servidor. La API independiente sólo admite valores escalares no nulos en el contexto.

`EdgeChoiceBuilder` requiere un ID de arista al exportar. Emite `edge_id`, además de `context` si no está vacío y `lang` si no es null. `navigate` de PHP recibe ID y contexto por separado; no acepta un builder ni reenvía su `lang`.

`SessionSnapshotBuilder` emite los campos no nulos proporcionados como `sessionId`, `state`, `payload`, `flowId`, `lang` y `correlationId`. Admite los alias snake_case de identificadores al importar y comprueba las relaciones presentes de identidad, nodo, timestamps y payload. No inventa campos ausentes ni escribe el snapshot en un almacén.

### Un ejemplo breve de datos

Supongamos que tu aplicación presenta una pantalla de revisión en el nodo `4` con la arista de confirmación `7`. Este fragmento prepara la elección sin cambiar el contexto original:

```php
use ExecKernel\Builders\ContextBuilder;
use ExecKernel\Builders\EdgeChoiceBuilder;

$original = ContextBuilder::from(['reviewed' => false]);
$choice = (new EdgeChoiceBuilder())
    ->withEdgeId(7)
    ->withContext($original->with('reviewed', true))
    ->toArray();
```

`$choice` es `['edge_id' => 7, 'context' => ['reviewed' => true]]`; el original conserva `reviewed: false`. Los números describen datos de ejemplo de una aplicación, no un grafo cargado. El [ejemplo completo de datos](https://docs.execkernel.org/examples/reference/sdk-php-data.php) también hidrata un nodo, convierte el DTO a JSON y lo recupera, y construye un snapshot reducido. Requiere el autoloader del SDK y no realiza peticiones al servidor.

## Transportes HTTP y reintentos

`TransportInterface::request(string $method, string $uri, array $payload = [], array $headers = []): array` devuelve `status: int`, `body: array` y, opcionalmente, `headers: array<string, list<string>>`.

| Transporte | Construcción y comportamiento |
| --- | --- |
| `HttpTransport` | `__construct(Config $config, ?SdkEventDispatcher $dispatcher = null)`. Utiliza streams PHP, aplica `timeoutSeconds`, desactiva redirecciones, lee cuerpos de error y comprueba respuestas incompletas. Un fallo al abrir el stream produce una excepción de conexión; un timeout observado durante la lectura produce una excepción de timeout. |
| `GuzzleTransport` | `__construct(Config $config, Psr\Http\Client\ClientInterface $client, Psr\Http\Message\RequestFactoryInterface $requestFactory, Psr\Http\Message\StreamFactoryInterface $streamFactory, ?SdkEventDispatcher $dispatcher = null)`. Utiliza el cliente PSR-18 proporcionado. Configura su plazo y su política de transporte en ese cliente: este adaptador no aplica `Config::timeoutSeconds()`. |

Los dos transportes integrados requieren un objeto JSON de respuesta y rechazan claves duplicadas. Un JSON inválido con estado 2xx produce `ExecKernelExecutionException` con `EK-SYS-003`; en un error HTTP produce `EK-EXTERNAL-000`. El cliente trata como errores los estados 3xx–5xx y un campo `error` distinto de false y null. Un transporte propio debe devolver datos ya decodificados y válidos con la forma de metadatos indicada.

`RetryPolicy::__construct(int $retries = 0, int $backoffMs = 0)` rechaza valores negativos y un backoff demasiado grande para convertirlo a microsegundos. Sus métodos son `noRetries(): self` estático, `retries(): int`, `backoffMs(): int`, `shouldRetry(int $attempt, ?Throwable $exception = null, bool $readOnly = false): bool` y `wait(): void`.

Sólo `inspect` y `status` se marcan como lecturas aptas para reintentar. Las excepciones de conexión/timeout permiten los intentos adicionales configurados, con pausa fija, cuando `($exception->details()['retryable_transport'] ?? true) === true`. La ausencia del marcador o el valor `null` permiten reintentar. El cliente no reintenta start, navigate, resume o delete, ni errores HTTP 429/5xx ordinarios. Una excepción de conexión Guzzle con error de handler `28` se clasifica como timeout; otras excepciones de red PSR permiten reintento, mientras que los errores genéricos lanzados por el transporte no.

El cliente incorpora content type, cabeceras opcionales de bearer/correlación y `X-Session-Id` en operaciones de sesión. No envía automáticamente una declaración de versión SDK/API. La API independiente utiliza `X-Trace-Id` para las trazas; la cabecera de correlación no la sustituye.

## Excepciones y eventos del SDK

Las excepciones del SDK pertenecen a `ExecKernel\Exceptions`, un namespace distinto del `ExecKernel\Exception` del core.

| Excepción | Origen habitual |
| --- | --- |
| `ExecKernelInvalidStateException` | Datos inválidos del SDK; códigos de estado mapeados (consulta la referencia de códigos de error). |
| `ExecKernelExecutionException` | Otros errores del motor/servidor mapeados, respuestas mal formadas, persistencia sin confirmar o fallos inesperados del adaptador. También puede proceder de un adaptador local. |
| `ExecKernelConnectionException` | Entrega fallida o incompleta del transporte. |
| `ExecKernelTimeoutException` | Timeout reconocido por un transporte integrado. |

Todas extienden `ExecKernelException`. Su constructor es `(string $ekCode, string $message, array $details = [], string $severity = 'error', ?string $hint = null, ?Throwable $previous = null)`. Lee el código del producto con `code(): string`; el `getCode()` heredado de PHP es numérico. Los demás métodos son `details(): array`, `context(): array` (los mismos detalles), `severity(): string`, `hint(): ?string`, `isCode(string $prefix): bool` y `toArray(): array`. Se añaden estado HTTP y un ID de traza válido cuando están disponibles.

Una instancia de `ExecKernelErrorMapper` expone `fromErrorDto(ErrorDTO $error): ExecKernelException` y `fromThrowable(Throwable $throwable): ExecKernelException` para ese mapeo. Los throwables desconocidos del adaptador local se convierten en `EK-SYS-001`. [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/) distingue los códigos del dominio de los errores remapeados por la API independiente.

`SdkEventDispatcher::on(string $event, callable $listener): void` registra observadores; `emit(string $event, array $payload = []): void` los invoca. Los nombres son `session:start`, `session:node`, `session:terminal`, `session:error`, `http:request` y `http:response`. Start emite su evento de inicio seguido del resultado de nodo o terminal; navigate y resume emiten el resultado.

Los eventos de éxito incluyen IDs de sesión/nodo, condición de terminal, contexto, historial y payload tipado; start también incluye `flow_id`. Los eventos HTTP exponen una proyección estructural de método/endpoint/estado. Los eventos de error exponen un error reducido y metadatos seguros de HTTP/traza. Los observadores son de mejor esfuerzo: el fallo de un listener no sustituye un resultado confirmado. Tu aplicación sigue siendo responsable de cómo guarda o presenta los datos de las sesiones que se ejecutan correctamente.
