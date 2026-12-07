---
title: "Middleware HTTP embebido"
description: "Integra el adaptador HTTP de Core: dependencias, rutas, campos, respuestas y límites de acceso."
---

`ExecKernelHttpMiddleware` es un adaptador de Core independiente del framework que tu aplicación monta alrededor del motor. No expone la [API HTTP independiente](https://docs.execkernel.org/es/reference/http-api-endpoints/) ni el [middleware de replay](https://docs.execkernel.org/es/reference/state-export-replay/#middleware-de-replay-y-puertos-obligatorios).

## ¿Qué interfaz HTTP?

| Capacidad | API HTTP independiente | Middleware HTTP embebido |
|---|---|---|
| Host | Servicio Slim independiente | Adaptador PHP de Core montado por tu aplicación |
| Almacén de sesiones | Instantánea y almacén de la API | SessionState y almacén de Core |
| Identidad e instante de inicio | ID de sesión e instante generados por el servidor | `session_id` y `timestamp` opcionales proporcionados por el cliente |
| Idioma en next | Idioma de inicio almacenado por la API | Idioma predeterminado del grafo o primer idioma permitido |
| Inspección de grafos y estado de sesión | Disponible | No disponible |
| Control de acceso | Token Bearer en el despliegue suministrado | El host debe configurar el acceso |
| Errores | `error.code`, `message`, `details` | `error.ek_code`, severidad, contexto y metadatos HTTP |

## Objetos de petición y respuesta

Ambos objetos están en `ExecKernel\Application\Api\Middleware`.

| Tipo | Constructor y métodos |
| --- | --- |
| `HttpRequest` | `__construct(string $method, string $path, array $body = [], array $query = [], array $headers = [])`. Métodos de acceso: `getMethod(): string`, `getPath(): string`, `getBody(): array`, `getQuery(): array`, `getHeaders(): array`. |
| `HttpResponse` | `__construct(int $status, array $body)`. Métodos de acceso: `getStatus(): int`, `getBody(): array`, `getHeaders(): array`; serialización: `toJson(): string`. |

Estos adaptadores no implementan PSR-15. Tu host adapta HTTP y valida el JSON sin procesar; `HttpRequest` recibe arrays decodificados y no puede detectar claves duplicadas en el formato transmitido. La respuesta proporciona estado, cabeceras y cuerpo JSON.

`HttpResponse` proporciona `Content-Type: application/json` y, cuando su cuerpo contiene `trace_id`, `X-Trace-Id`. Los valores de traza no válidos se sustituyen. `toJson()` conserva los números fraccionarios y lanza una excepción si falla la codificación JSON.

## Dependencias del middleware de ejecución

`ExecKernelHttpMiddleware` recibe estos parámetros del constructor, en orden:

| Parámetro | Tipo y valor predeterminado |
| --- | --- |
| `engine` | `ExecKernel` de Core obligatorio. |
| `loader` | `GraphLoaderInterface` obligatorio. |
| `sessionStore` | `SessionStoreInterface` de Core obligatorio. |
| `normalizer` | `HttpRequestNormalizer = new HttpRequestNormalizer()`. |
| `validator` | `FlowRequestValidator = new FlowRequestValidator()`. |
| `responses` | `?FlowHttpResponseFactory = null`; construye el factory estándar con el motor y `ErrorHttpMapper`. |
| `versionValidator` | `?SdkApiCompatibilityValidator = null`. |
| `logger` | `?ExecKernelLoggerInterface = null`; utiliza un logger nulo por defecto. |
| `metricsCollector` | `?MetricsAdapterInterface = null`; utiliza un colector nulo por defecto. |

La entrada de despacho es `handle(HttpRequest $request): HttpResponse`. Los métodos públicos `start`, `next`, `resume` y `destroy` tienen la misma firma de petición/respuesta. Las llamadas directas a start/next/resume validan el payload de su operación, pero no realizan el despacho de ruta/método de `handle`; el host debe dirigirlas correctamente. Destroy directo sigue normalizando y comprobando la ruta de eliminación.

### Rutas y campos de ejecución

`handle` normaliza las mayúsculas/minúsculas del método y las barras finales, y después despacha:

| Método y ruta | Campos utilizados |
| --- | --- |
| `POST /execkernel/session/start` | `flow` obligatorio; `context`, `lang`, `session_id`, `timestamp` opcionales. |
| `POST /execkernel/session/next` | `session_id`, `edge_id` obligatorios; `context`, `timestamp` opcionales. |
| `POST /execkernel/session/resume` | `session_id` obligatorio; `lang`, `timestamp` opcionales. |
| `DELETE /execkernel/session/{session_id}` | ID de sesión de la ruta; el ID del cuerpo, si se proporciona, debe coincidir. |

| Campo | Regla de validación |
| --- | --- |
| `flow` | Cadena o entero; la cadena debe ser no vacía tras eliminar los espacios de los extremos para la comprobación. El validador no impone la regla de entero positivo de la API independiente. El cargador debe resolverlo. |
| `session_id` | Cadena no vacía sin espacios en los extremos. Start puede omitirla o utilizar null, lo que genera `bin2hex(random_bytes(10))`. |
| `edge_id` | Entero PHP de la petición decodificada; se rechazan cadenas numéricas. |
| `context` | Array PHP; valor predeterminado `[]`. La política de contexto del motor valida después claves, valores y límites. Un null explícito no es válido. |
| `lang` | Cadena opcional o null. Start/resume utilizan el idioma explícito, el predeterminado del grafo o el primer idioma permitido. |
| `timestamp` | Entero opcional o null. Null permite que el motor proporcione su instante; el motor sigue aplicando sus reglas de estado/tiempo. |

Next carga la sesión guardada y utiliza el idioma predeterminado/primer idioma permitido del grafo; no utiliza `lang` ni persiste un idioma de presentación de inicio. Resume regenera la presentación sin escribir un estado de sustitución. Esto difiere de la API independiente, que almacena el idioma de inicio en su instantánea de API.

Delete decodifica su único segmento de ruta con `rawurldecode`, rechaza escapes de porcentaje mal formados e identidad de cuerpo en conflicto, y después llama a delete del almacén. Los métodos/rutas desconocidos a través de este middleware producen un error de entrada, HTTP 400 / `EK-INPUT-400`. Aquí no hay rutas inspect ni status.

### Respuestas de ejecución y persistencia

| Operación | Cuerpo de éxito, HTTP 200 |
| --- | --- |
| Start / next | `session_id`, `state`, `payload`, `trace_id` y booleano `persisted`. |
| Resume | `session_id`, `state`, `payload` y `trace_id`. |
| Delete | `session_id`, `deleted: true` y `trace_id`. |

Los almacenes condicionales de Core se utilizan cuando anuncian su compatibilidad: start utiliza creación si está ausente y next guarda con el hash del estado cargado por el middleware. El estado o los campos de revisión esperada proporcionados por el cliente no sustituyen ese estado almacenado.

Un almacén puede informar explícitamente de `persisted: false`. El middleware devuelve ese indicador con el resultado calculado y descarta los eventos de éxito aplazados. Cuando se confirma la persistencia, comprueba el contenido del estado devuelto y publica esos eventos. Las excepciones o resultados de guardado incoherentes se convierten en errores de dependencia. Ambos SDK rechazan una respuesta de sesión remota que indique explícitamente que la persistencia no se ha confirmado.

El middleware de ejecución obtiene primero su ID de traza de un `traceparent` válido de versión 00, después de `X-Trace-Id` y, si no, genera uno. Los fallos de logger y métricas se contienen. El middleware no añade por sí mismo autenticación ni limitador de frecuencia.

### Declaraciones de versión SDK/API

El validador opcional de versiones lee `X-ExecKernel-Api-Version` y `X-ExecKernel-Sdk-Version`. También lee `api_version` y `sdk_version` del cuerpo. Las declaraciones contradictorias o mal formadas son errores de entrada. Cuando existen ambas versiones, se comprueba la matriz de compatibilidad; un par incompatible produce `EK-VERSION-100`, HTTP 400.

Reconocer un prefijo de versión en el validador no registra una ruta versionada en el normalizador. Los clientes SDK suministrados no envían estas declaraciones automáticamente. Consulta [Matriz de compatibilidad de versiones](https://docs.execkernel.org/es/reference/version-compatibility/).

## Contrato de error

Los errores de Core incluyen `error.ek_code`, `message`, `severity`, `context` filtrado, `hint` que admite null, `http` y `trace_id`. El nivel superior también contiene `trace_id` y el ID de sesión cuando está disponible.

| Fallo | Código / estado |
|---|---|
| Validación de ruta/entrada de ejecución | `EK-INPUT-400` / 400. |
| Par SDK/API declarado incompatible | `EK-VERSION-100` / 400. |

Los errores de dominio conservan su código y utilizan la correspondencia explícita de estados o el estado HTTP válido de la excepción. `EK-SYS-*` y `EK-INT-*` son errores de servidor; los demás objetos lanzables se asignan a 500. Consulta [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/).

Descarga los [intercambios HTTP completos de Core](https://docs.execkernel.org/examples/reference/core-http-exchanges.json) para ejemplos de start/next/resume/navigate/delete de ejecución, errores y replay.

## Alias y formas anteriores admitidos

- `POST /execkernel/session/navigate` es un alias de next. Sus contratos de petición y respuesta son idénticos.
- El validador opcional de versiones también acepta `X-Api-Version` y `X-Sdk-Version`. Las declaraciones contradictorias no superan la validación.
