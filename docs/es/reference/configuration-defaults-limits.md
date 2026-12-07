---
title: "Configuración, valores predeterminados y límites"
description: "Dónde se aplica cada ajuste del núcleo, SDK, API y despliegue, con su valor predeterminado efectivo, unidad y ámbito."
---

Configuración por componente: factory y políticas del núcleo, almacenes, extensiones, transportes SDK y despliegue de la API independiente. Las unidades y los valores predeterminados son específicos del componente al que pertenecen.

## Construcción del motor y política de sesión

La [referencia PHP del núcleo](https://docs.execkernel.org/es/reference/core-php-interfaces/) enumera cada argumento y tipo de `ExecKernelFactory::build`.

| Punto de configuración | Valor predeterminado efectivo | Ámbito y valor admitido |
| --- | --- | --- |
| `customRules` del factory | `[]` | Mapa de nombres de regla no vacíos a identificadores de handler no vacíos, ambos de tipo cadena. |
| `timeProvider` del factory | `SystemTimeProvider` | Tiempo de evaluación. Un timestamp explícito de operación tiene prioridad. |
| `eventBridge` del factory | `null` | Bridge de eventos externo opcional. |
| `dateTimeEvaluator` del factory | Evaluador predeterminado (UTC) | Evaluación de condiciones temporales. |
| `stopwatch` del factory | `MonotonicStopwatch` | Medición de duración; distinta del tiempo lógico de evaluación. |
| `performanceBudget` del factory | `new PerformanceBudget()` | Cuatro umbrales opcionales de tiempo transcurrido, todos deshabilitados por defecto; se conserva la medición. |
| `sessionTtlSeconds` del factory | `null` | Segundos; sin TTL cuando no se proporciona una política explícita de caducidad. |
| `sessionTtlSeconds` del constructor directo de `ConditionEvaluator` | `86400` | Valor predeterminado de su propio constructor; el factory pasa explícitamente su valor que admite null. |
| `sessionExpirationPolicy` | `SessionExpirationPolicy(sessionTtlSeconds)` | Una política proporcionada tiene prioridad sobre el argumento TTL. |
| `historyOverflowPolicy` del factory | `HistoryOverflowPolicy::PRESERVE` | Conserva el historial completo del recorrido. |
| `securityPolicy` del factory | `FlowSecurityPolicy::open()` | Restricciones de idioma y arista vacías y sin límites opcionales de profundidad, tamaño de estado o tasa de transiciones. |
| `payloadSanitizer` del factory | `NoopPayloadSanitizer` | Sin transformación de saneamiento por defecto. |
| `sessionLock`, `stateVersioning`, `sessionIntegrity` del factory | Implementaciones nulas correspondientes | Si se omiten, no se proporciona bloqueo real, verificación de hash de estado ni firma de integridad. |
| `sandboxDriver` del factory | `null` | Ejecución de handlers personalizados. Proporciona un driver para ejecutar reglas personalizadas. |
| `pluginRegistry` del factory | `null` | Reglas de plugins, validadores, listeners, hooks de salida y otras extensiones registradas. |
| `versionUpgradePolicy` del factory | `null` | Política explícita para diferencias de revisión entre grafo y sesión. |
| `debugPayloadBuilder` del factory | `null` | Solicitar `debug` por sí solo no instala un builder detallado. |
| Logger, auditoría, métricas, trazas y telemetría de errores | Adaptadores nulos o de respaldo seguros | Configura destinos reales explícitamente; las trazas y la telemetría de errores están envueltas por sus adaptadores de seguridad. |

`SessionExpirationPolicy` recibe estos enteros opcionales que admiten null:

| Campo | Valor predeterminado | Significado |
| --- | --- | --- |
| `ttl` | `null` | Edad máxima desde `createdAt`, en segundos; no negativa. |
| `idleTtl` | `null` | Tiempo máximo desde `updatedAt`, en segundos; no negativo. |
| `hardExpiration` | `null` | Timestamp Unix absoluto en segundos. |

Caducidad al alcanzar el valor; prioridad: `hardExpiration`, `ttl`, `idleTtl`. Los timestamps anteriores a la última actualización fallan; TTL 0 caduca inmediatamente. La caducidad no elimina una fila almacenada.

Un TTL del almacén de la API o un ajuste de retención de base de datos debe configurarse por separado en ese almacén.

## Política de contexto y seguridad

`ContextValidationPolicy` se proporciona a `Context` o mediante `FlowSecurityPolicy::contextPolicy`.

| Campo | Valor predeterminado | Tipo, rango y efecto |
| --- | --- | --- |
| `maxDepth` | `4` | Entero ≥ `0`; limita los arrays anidados cuando están habilitados. |
| `allowArrays` | `false` | Booleano. Los valores predeterminados son cadenas UTF-8, números finitos y booleanos. Se rechazan null, objetos y recursos. |
| `keyWhitelist` | `[]` | Cadenas UTF-8; vacío significa que no hay restricción por lista de permitidos. |
| `keyRegex` | `null` | Expresión regular PHP válida opcional. Una clave debe satisfacer tanto la lista de permitidos como la expresión regular configuradas. |

Las claves de primer nivel deben ser cadenas. `_execkernel`, `_history`, `_integrity` y `_session_age` permanecen reservadas. El contexto tiene un límite fijo independiente de `128` entradas. La fusión de contextos conserva la política de validación del receptor.

| Campo de `FlowSecurityPolicy` | Valor predeterminado | Tipo, rango y efecto |
| --- | --- | --- |
| `allowedLangs` | `[]` | Cadenas de idioma UTF-8 no vacías, sin caracteres de control; vacío no impone restricción de idioma en la política. Sigue aplicándose el contrato de idioma del grafo. |
| `forbiddenEdges` | `[]` | ID enteros de aristas que rechaza la política. |
| `maxDepth` | `null` | Entero opcional ≥ `1` que limita la profundidad del recorrido. |
| `maxSessionStateSize` | `null` | Entero opcional ≥ `1`; presupuesto del estado serializado en bytes. |
| `transitionRateLimit` | `null` | `TransitionRateLimit(maxTransitions, windowSeconds)` opcional; ambos enteros positivos. |
| `contextPolicy` | `null` | Política de contexto opcional aplicada a los candidatos de operación. |

La política de tasa de transiciones exige un intervalo mínimo de `ceil(windowSeconds / maxTransitions)` segundos enteros entre transiciones. No es una cuota de peticiones HTTP en el punto de entrada. [Políticas de seguridad y credenciales](https://docs.execkernel.org/es/production/security/) explica las responsabilidades restantes de tu aplicación.

## Presupuestos de ejecución

Umbrales de tiempo transcurrido: `PerformanceBudget` o wrapper de persistencia; milisegundos positivos finitos o null (deshabilitado).

| Ajuste | Valor predeterminado | Se aplica a |
| --- | --- | --- |
| `operationMaxMs` | `null` | Cálculo de la operación del motor. |
| `customRuleMaxMs` | `null` | Duración de regla personalizada. |
| `ruleMaxMs` | `null` | Evaluación de regla. |
| `navigationMaxMs` | `null` | Cálculo de navegación. |
| `TimeoutAwareSessionStore::maxDurationMs` | `20.0 ms` | Duración de persistencia instrumentada. |

Constantes estructurales de `ExecKernel\Domain\Engine\PerformanceBudget`:

| Constante | Valor | Se aplica a |
| --- | --- | --- |
| `MAX_CONDITIONS_PER_EDGE` | `32` | Condiciones asociadas a una arista. |
| `NODE_PAYLOAD_MAX_BYTES` | `65536 bytes` | Payload de nodo de decisión. |
| `TERMINAL_PAYLOAD_MAX_BYTES` | `131072 bytes` | Payload terminal. |
| `CONTEXT_MAX_ENTRIES` | `128` | Entradas de contexto de primer nivel. |
| `CONTEXT_MAX_DEPTH` | `4` | Política de profundidad de contexto predeterminada. |
| `HISTORY_MAX_LENGTH` | `256` | Límite por lista con `REJECT` y comprobaciones de restauración antiguas. |

El historial `PRESERVE` no se trunca en `256`. `REJECT` rechaza añadir elementos más allá de ese límite. La restauración antigua `TRUNCATE` tiene comprobaciones adicionales de datos potencialmente perdidos; las nuevas adiciones la normalizan a conservación. Consulta el [contrato de serialización](https://docs.execkernel.org/es/reference/session-state-serialization/).

El timeout del driver y el presupuesto de ejecución son independientes. Cambiar un timeout no modifica el umbral de duración ni convierte una comprobación posterior en preventiva.

## Cargadores, importación y plugins

| Punto de configuración | Valor predeterminado | Efecto |
| --- | --- | --- |
| `SchemaImporter::timezoneId` | `UTC` | Zona horaria utilizada para interpretar entradas temporales; los ID de zona horaria no válidos hacen fallar la construcción. |
| `SchemaImporter::clock` | `null` | `DateTimeImmutable` explícito opcional; se convierte a la zona horaria configurada. |
| `SchemaImporter::strict` | `false` | Rigor de importación y validación estructural. |
| `allowedCustomHandlers` del importador o cargador JSON | `null` | Sin lista explícita de handlers permitidos; `[]` es una lista de permitidos explícitamente vacía. La declaración no instala un handler de ejecución. |
| `engineVersion` del importador o cargador JSON | `1.0.0` | Cadena de versión utilizada por la validación de compatibilidad. |
| `compatibilityMode` del importador o cargador JSON | `CompatibilityMode::LOOSE` | Política de compatibilidad, independiente del flag `strict` del importador. |
| Versión y modo del motor de `PluginRegistry` | `1.0.0` / `LOOSE` | Configuración de compatibilidad de extensiones, no descubrimiento automático de la versión del paquete. |
| Circuit breaker predeterminado de reglas | `3` fallos / `60000 ms` | `RuleCircuitBreakerConfig(failureThreshold, windowMs)`; umbral ≥ `1`, ventana ≥ `0`. |

Contratos relacionados: [Compatibilidad de versiones](https://docs.execkernel.org/es/reference/version-compatibility/), [Plugins](https://docs.execkernel.org/es/reference/plugin-extension-contracts/).

## Drivers de sandbox

Todos los drivers siguientes están en `ExecKernel\Infrastructure\Sandbox` y requieren un `timeoutMs` entero positivo.

| Driver | Valores predeterminados del constructor | Límite de ejecución |
| --- | --- | --- |
| `FiberTimeoutDriver` | `timeoutMs=50`; `disabledFunctions=null` selecciona su lista integrada | Mismo proceso PHP; comprobaciones de tiempo transcurrido alrededor de la ejecución cooperativa de Fiber. |
| `PHPDisabledFunctionsDriver` | `timeoutMs=50`, `memoryLimit='16M'`, `disabledFunctions=null`, `phpBinary='php'`, `openBasedir=null` | Subproceso PHP. `openBasedir` null utiliza el directorio temporal del sistema como base del sandbox. |
| `DockerIsolatedDriver` | `executor=null`, `command=null`, `timeoutMs=200`, `workingDirectory=null`, `env=[]` | Transporte hacia un launcher proporcionado, o callback de ejecución dentro del proceso. |

Proporcionar `disabledFunctions` sustituye la lista predeterminada del driver. En el adaptador Docker, un callback tiene prioridad sobre un comando. Sin ninguno de ellos, la ejecución devuelve un fallo de sandbox. El propio comando debe proporcionar el aislamiento previsto; la clase no crea contenedores automáticamente. Consulta [Aislamiento de reglas](https://docs.execkernel.org/es/production/security/) antes de elegir el límite de ejecución.

## Entrega de webhooks

`ResilientWebhookDispatcherConfig` requiere `retryPolicy`, `timeoutMs`, `circuitBreaker` y `idempotency`. No hay una configuración global predeterminada de entrega.

| Objeto de configuración | Campos requeridos y validación |
| --- | --- |
| `WebhookRetryPolicy` | `maxAttempts ≥ 1`; `baseDelayMs ≥ 0`; `multiplier ≥ 1` finito; `maxDelayMs ≥ 0`. Un retraso máximo de cero elimina ese límite, con saturación ante desbordamiento de enteros. |
| `WebhookCircuitBreakerConfig` | `failureThreshold ≥ 1`, `recoveryTimeoutMs ≥ 0`, `successThreshold ≥ 1`. |
| `WebhookIdempotencyConfig` | `enabled`, `headerName` y `generator` de clave. Cuando está habilitado, el nombre de cabecera debe ser no vacío y no puede ser `Content-Type`, `Accept` ni `X-ExecKernel-Signature`. |
| `timeoutMs` del dispatcher | Entero positivo, en milisegundos. |

Ajustes del adaptador, no campos del grafo. Los secretos del grafo son literales, no referencias de entorno expandidas. Consulta [Contratos de webhooks](https://docs.execkernel.org/es/reference/webhook-contracts-signatures/).

## Clientes SDK

| Componente y opción | Valor predeterminado | Ámbito y restricción |
| --- | --- | --- |
| `ExecKernel\Config\Config::baseUrl` de PHP | Requerido | URL HTTP(S) remota con host, sin información de usuario, query, fragmento, espacios ni caracteres de control. Las barras finales se eliminan al leerla. |
| `authToken` / `correlationId` de PHP | `null` / `null` | Autenticación y correlación salientes opcionales. |
| `timeoutSeconds` de PHP | `10` | Segundos enteros positivos. Utilizado por el transporte HTTP nativo. |
| `local` de PHP | `false` | `Config::local()` crea la configuración local. |
| `retryPolicy` de PHP | `RetryPolicy::noRetries()` | `retries=0` y `backoffMs=0`. Ambos no negativos; el backoff debe caber en la conversión a microsegundos. |
| `GuzzleTransport` PSR-18 de PHP | Configuración del cliente proporcionado | Su cliente controla el plazo límite; no aplica `Config::timeoutSeconds`. |
| Transporte JavaScript | `fetch` global o `fetchImpl` proporcionado | Sin opción de reintento, timeout o señal de cancelación del SDK; el manejo de redirecciones es `manual`. |
| Autenticación y correlación de JavaScript | Opcional | Aplicada por el transporte configurado; no es una política de acceso del servidor. |

Los reintentos de PHP se limitan a excepciones de conexión o timeout del transporte en `inspect`/`status` de solo lectura cuyo marcador `retryable_transport` permita reintentar. Las operaciones de mutación no se repiten automáticamente. Consulta las referencias de [PHP](https://docs.execkernel.org/es/reference/php-sdk/) y [JavaScript](https://docs.execkernel.org/es/reference/javascript-sdk/) para ver los constructores y contratos de operación completos.

## Composición de la API independiente

`ExecKernelApi\Http\createApp` recibe el motor y el cargador de grafos, con las opciones siguientes:

| Opción | Valor predeterminado | Ámbito |
| --- | --- | --- |
| `sessionStore` | `NullSessionStore` de la API | Interfaz de almacén de la API independiente, distinta de la interfaz de almacén del núcleo. |
| `metricsRegistry` | `null` | Deshabilitado; inyecta explícitamente un `EndpointMetricsRegistry` para recopilar métricas HTTP y registrar la ruta interna. |

Sin cuota HTTP integrada; configura el límite en el punto de entrada o en la aplicación. Únicas claves del array de dependencias: `engine`, `loader`, `session_store`, `metrics_registry`.

## Entorno de despliegue y punto de entrada

Ajustes de ejecución y Compose de la API independiente. El Compose de consumo de [Inicio rápido de la API HTTP](https://docs.execkernel.org/es/getting-started/http-api-quickstart/) utiliza imágenes precompiladas; los ajustes exclusivos de construcción desde el código fuente se identifican a continuación.

| Ajuste | Valor predeterminado | Dónde se aplica |
| --- | --- | --- |
| `EXECKERNEL_BIND` | `127.0.0.1` | Dirección de enlace del host de Compose. |
| `EXECKERNEL_PORT` | `4320` | Puerto del host de Compose, redirigido al puerto web `8080`. |
| `EXECKERNEL_API_IMAGE` / `EXECKERNEL_WEB_IMAGE` | Consumo: `execkernel/api:{{API_VERSION}}` / `execkernel/web:{{API_VERSION}}`; checkout de código fuente: `execkernel-api:local` / `execkernel-web:local` | Par de imágenes de Compose. |
| `EXECKERNEL_SESSION_TTL_SECONDS` | `86400` | Segundos enteros positivos; TTL del almacén PDO de la API. |
| `EXECKERNEL_CUSTOM_RULE_MAX_MS` | Sin establecer o vacío (deshabilitado) | `PerformanceBudget.customRuleMaxMs`, milisegundos positivos finitos. |
| `EXECKERNEL_RULE_MAX_MS` | Sin establecer o vacío (deshabilitado) | `PerformanceBudget.ruleMaxMs`, milisegundos positivos finitos. |
| `EXECKERNEL_NAVIGATION_MAX_MS` | Sin establecer o vacío (deshabilitado) | `PerformanceBudget.navigationMaxMs`, milisegundos positivos finitos. |
| `EXECKERNEL_OPERATION_MAX_MS` | Sin establecer o vacío (deshabilitado) | `PerformanceBudget.operationMaxMs`, milisegundos positivos finitos. |
| `EXECKERNEL_DEMO_UI` | `0` | Activación opcional de la demo estática de Nginx; `1` habilita únicamente las rutas de interfaz. |
| `EXECKERNEL_DEMO_BOOTSTRAP` | `0` | Activación opcional del punto de entrada separado de la demo PHP de código fuente; no es un ajuste de despliegue persistente. |
| `EXECKERNEL_SQLITE_PATH` | `/var/lib/execkernel/sessions.sqlite` | Ruta de la base de datos de ejecución; esta ruta se establece explícitamente en Compose. |
| `EXECKERNEL_GRAPH_DIR` | `/app/resources/graphs` | Ruta del catálogo de ejecución. El Compose de consumo monta allí `./graphs/` de confianza en modo de solo lectura; la imagen de código fuente incluye un catálogo copiado. |
| `EXECKERNEL_API_TOKEN_FILE` | Ejecución: `/run/secrets/api_token`; origen en el host de Compose: `./.secrets/api-token` | La ejecución lee el archivo y elimina espacios al principio y al final. El token debe contener `32–256` letras ASCII, dígitos, guiones bajos o guiones. |
| `EXECKERNEL_COMPOSER_AUTH_FILE` | `./.secrets/composer-auth.json` | Secreto exclusivo de construcción desde código fuente; no es necesario para consumir imágenes precompiladas. |
| `EXECKERNEL_GRAPH_HOST_DIR` | Sin valor predeterminado | Sobrescritura opcional del montaje del catálogo en el checkout de código fuente; el directorio debe existir. |

La lectura de variables de entorno en ejecución utiliza los valores de respaldo enumerados; cambiar una variable de ruta del host no sobrescribe un valor de entorno literal ya establecido por Compose. El origen del token en el host y la ruta del token dentro del contenedor son ubicaciones diferentes.

| Archivo incluido | Límite predeterminado |
| --- | --- |
| Nginx | Cuerpo de petición `128k`; timeout de cuerpo `10s`; timeout de envío y lectura `35s`; timeout de conexión FastCGI `3s`; keepalive `15s`. |
| Entrada de la API en Nginx | `10 requests/s` por IP, `burst=40`, `nodelay`; las peticiones rechazadas devuelven `429`. |
| PHP INI | `memory_limit=128M`, `max_execution_time=25` segundos, `post_max_size=128K`; subidas deshabilitadas. |
| PHP-FPM | Un proceso hijo estático, `pm.max_requests=500`, `request_terminate_timeout=30s`. |

Los valores de despliegue incluidos son límites independientes, no una jerarquía unificada de timeouts. Consulta [Despliegue de la API](https://docs.execkernel.org/es/production/deploying-the-api/).

## Límites de telemetría de errores y análisis

`RateLimitedErrorTelemetryEmitter` tiene por defecto una ventana de `5` segundos, `50` eventos por bucket de sesión, severidad mínima `RULE_FAILURE`, `debug=false`, `4096` buckets y `8192` fingerprints. `maxPerSession=0` deshabilita esa cuota; siguen aplicándose la capacidad y otros filtros. Una lista explícita `allowedSeverities` tiene prioridad sobre la severidad mínima; `[]` rechaza todas las severidades. El modo debug omite estas comprobaciones de filtro y cuota. El limitador utiliza el tiempo de entrega, no el timestamp del evento, y conserva un limitador preconfigurado al envolverlo.

Los límites predeterminados de exploración del optimizador son `1000` caminos y `100000` unidades de trabajo, cada uno configurable hasta `1000000`. Sus umbrales de advertencia y valores predeterminados específicos de CLI están en [Comandos CLI](https://docs.execkernel.org/es/reference/cli-commands/).
