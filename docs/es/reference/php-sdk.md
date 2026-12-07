---
title: "Referencia del SDK PHP"
description: "Consulta las firmas de los clientes PHP, transportes, builders y DTO, sus valores predeterminados, reglas de hidratación y excepciones para integraciones locales y HTTP."
---

Tanto los clientes locales como los HTTP implementan `ExecKernelClientInterface`; su comportamiento de almacenamiento, idioma y transporte es distinto. [Índice de firmas públicas (JSON)](https://docs.execkernel.org/examples/reference/sdk-php-signatures.json). Las utilidades de implementación marcadas como internas en ese índice no son puntos de extensión. Para aprender a utilizarlo, consulta los inicios rápidos [local](https://docs.execkernel.org/es/getting-started/local-php-quickstart/) y [remoto](https://docs.execkernel.org/es/getting-started/remote-php-quickstart/).

## Espacios de nombres y construcción

| Responsabilidad | Espacio de nombres y tipos |
| --- | --- |
| Clientes | `ExecKernel\Client\ExecKernelClient`, `ExecKernelLocalClient`, `ExecKernelHttpClient`, `ExecKernelLocalAdapter` |
| Transportes | `ExecKernel\Client\HttpTransport`, `GuzzleTransport` |
| Puertos | `ExecKernel\Client\Contracts\ExecKernelClientInterface`, `LocalEngineInterface`, `TransportInterface` |
| Configuración | `ExecKernel\Config\Config`; `ExecKernel\Utils\RetryPolicy` |
| Composición con el sistema de archivos | `ExecKernel\Bootstrap\ExecKernelLocalBootstrap` |
| Utilidades de datos | `ExecKernel\Builders\ContextBuilder`, `EdgeChoiceBuilder`, `SessionSnapshotBuilder` |
| Objetos devueltos | `ExecKernel\DTO\SessionStateDTO`, `NodePayloadDTO`, `TerminalPayloadDTO`, `GraphInspectionDTO`, `SessionStatusDTO`, `ErrorDTO` |
| Conversión y observación | `ExecKernel\Serializer\PayloadHydrator`, `StateSerializer`; `ExecKernel\Utils\SdkEventDispatcher`, `ExecKernelErrorMapper` |

Los nombres que aparecen a continuación utilizan los espacios de nombres anteriores. El puerto local del SDK es independiente de las interfaces de motor, cargador y almacén de Core.

| Constructor | Argumentos, en orden |
| --- | --- |
| `ExecKernelClient` | `Config $config`, `?LocalEngineInterface $engine = null`, `?TransportInterface $transport = null`, `?SdkEventDispatcher $dispatcher = null` |
| `ExecKernelLocalClient` | `LocalEngineInterface $engine`, `?SdkEventDispatcher $dispatcher = null` |
| `ExecKernelHttpClient` | `Config $config`, `?TransportInterface $transport = null`, `?SdkEventDispatcher $dispatcher = null` |
| `ExecKernelLocalAdapter` | `ExecKernel $engine` de Core, `GraphLoaderInterface $loader`, `SessionStoreInterface $sessionStore`, `?callable $sessionIdFactory = null` |

`ExecKernelClient` delega según `$config->isLocal()`. La configuración local requiere un puerto de motor; de lo contrario, lanza `InvalidArgumentException`. La configuración HTTP selecciona `HttpTransport` cuando no se proporciona un transporte. El adaptador local genera un ID mediante `bin2hex(random_bytes(10))` salvo que tu factory proporcione uno.

`ExecKernelLocalBootstrap::fromFilesystem(string $graphDirectory, string $sessionDirectory, array $graphRepository = [], ?callable $sessionIdFactory = null, ?ExecKernelFactory $engineFactory = null): ExecKernelLocalAdapter` compone un motor, `LocalGraphLoader` y `FilesystemSessionStore`. El repositorio opcional asocia identificadores de grafo de tipo cadena o entero con arrays de definición. Devuelve un adaptador que se puede pasar a un cliente local.

## Config y valores predeterminados

| Parámetro del constructor | Tipo y valor predeterminado | Significado |
| --- | --- | --- |
| `baseUrl` | `string` obligatorio | Raíz del servicio HTTP; `baseUrl()` elimina las barras finales. |
| `authToken` | `?string = null` | Se envía como token Bearer. |
| `retryPolicy` | `?RetryPolicy = null` | `retryPolicy()` devuelve una política sin reintentos cuando se omite. |
| `timeoutSeconds` | `int = 10` | Tiempo de espera positivo utilizado por el transporte nativo basado en streams. |
| `local` | `bool = false` | Selecciona el delegado local en `ExecKernelClient`. |
| `correlationId` | `?string = null` | Cabecera de petición `X-Correlation-Id` opcional. |

`Config::local(): Config` proporciona el marcador local y omite la validación de URL. Para uso HTTP, la URL debe tener un esquema `http` o `https` y un host, sin información de usuario, query, fragmento, espacios ni caracteres de control. Una URL no válida o un tiempo de espera no positivo lanza `InvalidArgumentException`.

Los métodos de acceso son `baseUrl(): string`, `authToken(): ?string`, `retryPolicy(): RetryPolicy`, `timeoutSeconds(): int`, `isLocal(): bool` y `correlationId(): ?string`. Serializar o deserializar la configuración lanza `LogicException`: proporciona la configuración explícitamente al construir otro cliente.

## Operaciones de sesión

Las tres clases de cliente exponen estas firmas exactas de la interfaz. Este bloque es un listado de firmas, no un programa ejecutable:

```php
start(string $flowId, array $context = [], ?string $lang = null): SessionStateDTO
navigate(SessionStateDTO $state, int $edgeId, array $context = []): SessionStateDTO
resume(string $sessionId, ?string $lang = null): SessionStateDTO
destroy(string $sessionId): bool
inspect(string $flowId): GraphInspectionDTO
status(string $sessionId): SessionStatusDTO
```

En las llamadas del SDK, un identificador de grafo es una cadena. La API HTTP independiente también admite un entero JSON mediante su propio contrato de petición.

| Llamada | Comportamiento del adaptador local | Petición del cliente HTTP |
| --- | --- | --- |
| `start` | Carga el grafo, crea una sesión, confirma su guardado y devuelve el estado. | `POST /execkernel/session/start`: `flow`, `context` cuando no está vacío, `lang` opcional. |
| `navigate` | Vuelve a cargar la sesión almacenada mediante `$state->sessionId`; utiliza `$state->lang` para la presentación y el argumento independiente de contexto para las actualizaciones. | `POST /execkernel/session/next`: `session_id`, `edge_id`, `context` cuando no está vacío. No envía ni el estado DTO ni su idioma. |
| `resume` | Carga el estado almacenado y regenera su payload sin guardarlo. | `POST /execkernel/session/resume`: `session_id`, `lang` opcional. |
| `destroy` | Llama a la eliminación idempotente del almacén y devuelve su confirmación como `true`. | `DELETE /execkernel/session/{encoded-session-id}`; devuelve si `deleted === true`. |
| `inspect` | Carga y proyecta nodos, aristas y etiquetas del grafo. | `POST /execkernel/graph/inspect`: `flow`. |
| `status` | Resuelve la posición almacenada y su grafo; devuelve `active` o `terminal`, con `logsTail = null`. | `GET /execkernel/sessions/{encoded-session-id}/status`. |

Un DTO proporcionado a `navigate` local no sustituye el contexto, nodo ni historial almacenados. El adaptador evalúa la arista frente a la sesión almacenada. Se utilizan escrituras condicionales cuando el almacén de Core anuncia su compatibilidad; un guardado sin confirmar se convierte en `EK-SYS-002` y los eventos de éxito aplazados solo se publican tras la confirmación.

El adaptador local utiliza el idioma explícito, en su defecto el predeterminado del grafo y, finalmente, el primer idioma permitido. El estado de sesión de Core no persiste ese idioma de presentación. La API independiente conserva el idioma de inicio en su propia instantánea; un idioma pasado a `resume` afecta a esa respuesta sin cambiar las llamadas posteriores a `next`. Consulta [Endpoints de la API HTTP](https://docs.execkernel.org/es/reference/http-api-endpoints/) para conocer ese contrato de servidor.

### Implementar el puerto local

`LocalEngineInterface` expone `start(string $flowId, array $context = [], ?string $lang = null): array`, `next(array $state, int $edgeId, array $context = []): array`, `restore(string $sessionId, ?string $lang = null): array`, `destroy(string $sessionId): array`, `inspect(string $flowId): array` y `status(string $sessionId): array`.

El cliente hidrata los arrays devueltos; `destroy` espera un booleano `deleted`. Los puertos locales personalizados son responsables de la persistencia y confirmación.

## DTO de sesión y payload

Las propiedades enumeradas aquí son públicas y de solo lectura. Los constructores de sesión y payload copian y validan los arrays de datos.

| Tipo | Parámetros del constructor y propiedades públicas |
| --- | --- |
| `SessionStateDTO` | `string $sessionId`, `int $nodeId`, `array $context = []`, `array $history = []`, `bool $isTerminal = false`, `NodePayloadDTO\|TerminalPayloadDTO\|null $payload = null`, `?string $lang = null` |
| `NodePayloadDTO` | `int $nodeId`; cadenas obligatorias que admiten null `$title`, `$subtitle`, `$description`; `array $edges` obligatorio; `?array $extras = null` |
| `TerminalPayloadDTO` | `int $nodeId`, `array $outputs`, `?string $title = null`, `?string $subtitle = null`, `?string $description = null`, `?array $extras = null` |
| `GraphInspectionDTO` | Arrays obligatorios `$nodes`, `$edges`, `$labels`. |
| `SessionStatusDTO` | `int $currentNode`, `?string $nodeStatus = null`, `?array $logsTail = null`. |
| `ErrorDTO` | `string $ekCode`, `string $message`, `string $severity = 'error'`, `array $context = []`, `?string $hint = null`, `array $details = []`. También expone `code` como alias de `ekCode`. |

El nodo y tipo del payload deben coincidir con `nodeId` y `isTerminal`. Las aristas y salidas son arrays de registros, no DTO. Consulta [Payloads de nodo y terminal](https://docs.execkernel.org/es/reference/node-terminal-payloads/).

`SessionStateDTO` no tiene propiedades de versión de grafo, revisión ni instante, aunque el estado del servidor las contenga.

## Hidratación y serialización

Utiliza una instancia de `PayloadHydrator`; `StateSerializer::encode/decode` son estáticos.

| Método | Entrada y resultado |
| --- | --- |
| `hydrateSessionState(array $data): SessionStateDTO` | Array de sesión con ID y nodo actual; el contexto/historial ausentes se convierten en arrays vacíos y el payload ausente en `null`. |
| `hydrateInspection(array $data): GraphInspectionDTO` | Proyección directa del grafo o una bajo `graph` o `data`; requiere listas de nodos, aristas y etiquetas. |
| `hydrateStatus(array $data): SessionStatusDTO` | Campos de estado directos o bajo `status`. |
| `hydrateError(array $data): ErrorDTO` | Envoltorio de error compartido, normalizado a código y metadatos. |
| `StateSerializer::encode(SessionStateDTO $state): string` | Representación JSON del DTO del SDK. |
| `StateSerializer::decode(string $json): SessionStateDTO` | La decodifica e hidrata; rechaza claves JSON duplicadas. |

Los payloads infieren `type` de exactamente uno de `edges` o `outputs` cuando está ausente. Las identidades de payload contradictorias, tipos no válidos, alias en conflicto e ID de arista duplicados producen `ExecKernelInvalidStateException`.

El cliente HTTP admite además datos de sesión dentro de `state`, combina campos exteriores compatibles y comprueba un ID de sesión devuelto. Rechaza `persisted: false` con `EK-SYS-002`; la API independiente no incluye ese indicador. Un idioma solicitado al iniciar/recuperar puede completar el DTO cuando no llega ningún `lang`; `navigate` no tiene idioma alternativo.

La serialización es una representación reducida del SDK, no un envoltorio de almacén de Core ni una restauración de backend. Utiliza `StateSerializer::encode()` y `decode()` para la conversión JSON pública.

## Builders

Los builders devuelven instancias nuevas. Exportar datos no ejecuta ninguna operación.

| Builder | Constructor y métodos |
| --- | --- |
| `ContextBuilder` | `__construct(array $values = [])`; static `from(array $values = []): self`; `with(string $key, mixed $value): self`; `remove(string $key): self`; `merge(array $values): self`; `toArray(): array`; `toJson(): string`. |
| `EdgeChoiceBuilder` | `__construct(?int $edgeId = null, array $context = [], ?string $lang = null)`; `withEdgeId(int $edgeId): self`; `withContext(array\|ContextBuilder $context): self`; `withLang(?string $lang): self`; `toArray(): array`; `toJson(): string`. |
| `SessionSnapshotBuilder` | `__construct(?string $sessionId = null, ?array $state = null, ?array $payload = null, string\|int\|null $flowId = null, ?string $lang = null, ?string $correlationId = null)`; static `fromArray(array $snapshot): self`; `toArray(): array`; `toJson(): string`. |

Las actualizaciones de la instantánea son `withSessionId(?string $sessionId)`, `withState(?array $state)`, `withPayload(?array $payload)`, `withFlowId(string|int|null $flowId)`, `withLang(?string $lang)` y `withCorrelationId(?string $correlationId)`; todas devuelven `self`.

`ContextBuilder` requiere claves de tipo cadena y permite valores escalares, `null` y listas planas de escalares o null. Rechaza objetos anidados, listas anidadas y datos que no sean JSON. Los arrays de contexto de cliente directo tienen una comprobación de datos del SDK más amplia; ninguna de las dos comprobaciones determina lo que admite la política de ejecución de un grafo o el servidor. La API independiente solo acepta valores de contexto escalares no nulos.

`EdgeChoiceBuilder` requiere un ID de arista al exportar. Emite `edge_id`, más `context` cuando no está vacío y `lang` cuando no es null. `navigate` de PHP recibe por separado el ID de arista y el contexto; no acepta un builder ni reenvía su `lang`.

`SessionSnapshotBuilder` emite los campos no nulos proporcionados como `sessionId`, `state`, `payload`, `flowId`, `lang` y `correlationId`. Comprueba las relaciones entre identidad, nodo, instante y payload proporcionados. No inventa campos ausentes ni los escribe en un almacén.

### Ejemplo de builder

Fragmento de builder: actualización inmutable de contexto y selección de arista.

```php
use ExecKernel\Builders\ContextBuilder;
use ExecKernel\Builders\EdgeChoiceBuilder;

$original = ContextBuilder::from(['reviewed' => false]);
$choice = (new EdgeChoiceBuilder())
    ->withEdgeId(7)
    ->withContext($original->with('reviewed', true))
    ->toArray();
```

Resultado: `['edge_id' => 7, 'context' => ['reviewed' => true]]`. El contexto original sigue siendo false. [Ejemplo ejecutable de DTO, builders e instantáneas](https://docs.execkernel.org/examples/reference/sdk-php-data.php); no requiere backend.

## Transportes HTTP y reintentos

`TransportInterface::request(string $method, string $uri, array $payload = [], array $headers = []): array` devuelve `status: int`, `body: array` y opcionalmente `headers: array<string, list<string>>`.

| Transporte | Construcción y comportamiento |
| --- | --- |
| `HttpTransport` | `__construct(Config $config, ?SdkEventDispatcher $dispatcher = null)`. Utiliza streams de PHP, aplica `timeoutSeconds`, deshabilita redirecciones, lee cuerpos de error y comprueba respuestas incompletas. Un fallo al abrir el stream se convierte en una excepción de conexión; un tiempo de espera de lectura observado se convierte en una excepción de timeout. |
| `GuzzleTransport` | `__construct(Config $config, Psr\Http\Client\ClientInterface $client, Psr\Http\Message\RequestFactoryInterface $requestFactory, Psr\Http\Message\StreamFactoryInterface $streamFactory, ?SdkEventDispatcher $dispatcher = null)`. Utiliza el cliente PSR-18 proporcionado. Configura su plazo y política de transporte en ese cliente: este adaptador no aplica `Config::timeoutSeconds()`. |

Ambos transportes integrados requieren una respuesta de objeto JSON y rechazan claves duplicadas. JSON no válido en una respuesta 2xx se convierte en `ExecKernelExecutionException` con `EK-SYS-003`; en un error HTTP se convierte en `EK-EXTERNAL-000`. El cliente trata como errores los estados 3xx–5xx o un campo `error` que no sea false ni null. Un transporte personalizado debe devolver datos válidos ya decodificados con la estructura de metadatos indicada.

`RetryPolicy::__construct(int $retries = 0, int $backoffMs = 0)` rechaza valores negativos y un intervalo de espera demasiado grande para convertirlo a microsegundos. El factory estático es `noRetries(): self`. Los métodos de instancia son `retries(): int`, `backoffMs(): int`, `shouldRetry(int $attempt, ?Throwable $exception = null, bool $readOnly = false): bool` y `wait(): void`.

Solo `inspect` y `status` se marcan como de solo lectura para reintentos. Las excepciones de conexión/timeout pueden reintentarse hasta el número configurado de intentos adicionales, con un retraso fijo, cuando `($exception->details()['retryable_transport'] ?? true) === true`. Un marcador ausente o `null` permite reintentar. El cliente no reintenta start, navigate, resume ni delete, ni errores HTTP 429/5xx ordinarios. La excepción de conexión de Guzzle con error de handler `28` se clasifica como timeout; las demás excepciones de red PSR admiten reintentos, mientras que los errores de transporte genéricos lanzados no.

Cabeceras: tipo de contenido JSON, Bearer/correlación opcionales y `X-Session-Id` en operaciones de sesión. Sin declaraciones automáticas de versión SDK/API. La API independiente utiliza `X-Trace-Id` para las trazas.

## Excepciones y eventos del SDK

Las excepciones del SDK están en `ExecKernel\Exceptions`, distintas de las clases `ExecKernel\Exception` de Core.

| Excepción | Origen habitual |
| --- | --- |
| `ExecKernelInvalidStateException` | Datos del SDK no válidos; códigos relacionados con el estado asignados a esta excepción (consulta la referencia de códigos de error). |
| `ExecKernelExecutionException` | Otros errores del motor/servidor asignados, respuestas mal formadas, persistencia sin confirmar o fallos inesperados del adaptador. También puede proceder de un adaptador local. |
| `ExecKernelConnectionException` | Entrega de transporte fallida o incompleta. |
| `ExecKernelTimeoutException` | Timeout reconocido por un transporte integrado. |

Todas extienden `ExecKernelException`. Su constructor es `(string $ekCode, string $message, array $details = [], string $severity = 'error', ?string $hint = null, ?Throwable $previous = null)`. Lee el código del producto mediante `code(): string`; el `getCode()` heredado de PHP es numérico. Otros métodos son `details(): array`, `context(): array` (los mismos detalles), `severity(): string`, `hint(): ?string`, `isCode(string $prefix): bool` y `toArray(): array`. Se adjuntan el estado HTTP y un ID de traza de respuesta válido cuando están disponibles.

Una instancia de `ExecKernelErrorMapper` expone `fromErrorDto(ErrorDTO $error): ExecKernelException` y `fromThrowable(Throwable $throwable): ExecKernelException` para esta asignación. Los objetos lanzables desconocidos del adaptador local se convierten en `EK-SYS-001`. [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/) distingue los códigos de dominio de los errores reasignados de la API independiente.

`SdkEventDispatcher::on(string $event, callable $listener): void` registra observadores; `emit(string $event, array $payload = []): void` los invoca. Los nombres de eventos son `session:start`, `session:node`, `session:terminal`, `session:error`, `http:request` y `http:response`. Start emite su evento de inicio seguido de un resultado de nodo o terminal; navigate y resume emiten el resultado.

Los eventos de éxito exponen ID de sesión/nodo, estado terminal, contexto, historial y payload tipado; start añade `flow_id`. Los eventos HTTP exponen método/endpoint/estado; los eventos de error exponen errores reducidos y datos seguros HTTP/de traza. Los fallos de observadores no sustituyen el resultado de la operación.

## Alias y formas anteriores admitidos

El hidratador admite `session_id/sessionId`; los alias del nodo actual `node_id/nodeId/current_node/currentNode`; y `is_terminal/isTerminal`. Los payloads admiten `node_id/nodeId`. Se rechazan los alias en conflicto.

El builder de instantáneas admite alias de identificadores en snake_case al importar. Las exportaciones utilizan los nombres camelCase documentados arriba.
