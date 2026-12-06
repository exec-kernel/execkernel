---
title: "Configuración, valores por defecto y límites"
description: "Dónde se aplica cada opción del core, SDK, API y despliegue, con su valor efectivo, unidad y alcance."
---

La configuración de ExecKernel pertenece al componente que construye tu aplicación. Las políticas del core, las opciones de transporte del cliente, la retención del store y las variables del despliegue tienen propietarios distintos. Estas tablas permiten localizar el punto que controla un comportamiento; una opción de un componente no configura automáticamente los demás.

## Construcción del motor y política de sesión

La [referencia PHP del core](https://docs.execkernel.org/es/reference/core-php-interfaces/) enumera los argumentos y tipos de `ExecKernelFactory::build`.

| Punto de configuración | Valor efectivo por defecto | Alcance y valor admitido |
| --- | --- | --- |
| `customRules` de la fábrica | `[]` | Mapa de nombres de regla string no vacíos a identificadores de handler no vacíos. |
| `timeProvider` de la fábrica | `SystemTimeProvider` | Tiempo de evaluación. Un timestamp explícito de operación tiene prioridad. |
| `stopwatch` de la fábrica | `MonotonicStopwatch` | Medición de duración, distinta del tiempo lógico de evaluación. |
| `sessionTtlSeconds` de la fábrica | `null` | Segundos; sin TTL si no se aporta política explícita. |
| `sessionTtlSeconds` al construir `ConditionEvaluator` directamente | `86400` | Valor propio de ese constructor; la fábrica pasa explícitamente su valor nullable. |
| `sessionExpirationPolicy` | `SessionExpirationPolicy(sessionTtlSeconds)` | Una política aportada tiene prioridad sobre el argumento TTL. |
| `historyOverflowPolicy` de la fábrica | `HistoryOverflowPolicy::PRESERVE` | Conserva el historial completo. |
| `securityPolicy` de la fábrica | `FlowSecurityPolicy::open()` | Sin restricciones de idioma/aristas ni límites opcionales de profundidad, tamaño de estado o frecuencia de transición. |
| `payloadSanitizer` de la fábrica | `NoopPayloadSanitizer` | Sin transformación de saneado por defecto. |
| `sessionLock`, `stateVersioning`, `sessionIntegrity` de la fábrica | Implementaciones nulas correspondientes | Omitirlos no aporta bloqueo real, comprobación de hash ni firma de integridad. |
| `sandboxDriver`, `pluginRegistry`, `versionUpgradePolicy` de la fábrica | `null` | La aplicación debe aportar la extensión o política necesaria. |
| `debugPayloadBuilder` de la fábrica | `null` | Solicitar `debug` por sí solo no instala un builder detallado. |
| Logger, auditoría, métricas, trazas y telemetría de errores | Adaptadores nulos o seguros | Los destinos reales se configuran explícitamente; trazas y telemetría se envuelven en sus adaptadores de protección. |

`SessionExpirationPolicy` recibe estos enteros opcionales y nullable:

| Campo | Valor por defecto | Significado |
| --- | --- | --- |
| `ttl` | `null` | Edad máxima desde `createdAt`, en segundos; no negativa. |
| `idleTtl` | `null` | Tiempo máximo desde `updatedAt`, en segundos; no negativo. |
| `hardExpiration` | `null` | Timestamp Unix absoluto en segundos. |

El límite se alcanza en la igualdad. Si se alcanzan varios, la razón comunicada sigue este orden: `hardExpiration`, `ttl`, `idleTtl`. Se rechaza un timestamp anterior a la última actualización del estado. Un TTL `0` caduca inmediatamente. La política evalúa caducidad; no elimina filas almacenadas. [Caducidad, historial y retención](https://docs.execkernel.org/es/state/expiration-history-retention/) distingue esas responsabilidades.

Por ejemplo, este fragmento configura el motor de tu aplicación:

```php
use ExecKernel\Domain\Session\SessionExpirationPolicy;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;

$engine = (new ExecKernelFactory())->build(
    sessionExpirationPolicy: new SessionExpirationPolicy(
        ttl: 3600,
        idleTtl: 600,
    ),
);
```

El TTL del store de API o la retención de base de datos se configura por separado en ese store.

## Contexto y política de seguridad

`ContextValidationPolicy` se aporta a `Context` o mediante `FlowSecurityPolicy::contextPolicy`.

| Campo | Valor por defecto | Tipo, rango y efecto |
| --- | --- | --- |
| `maxDepth` | `4` | Entero ≥ `0`; limita arrays anidados cuando se permiten. |
| `allowArrays` | `false` | Booleano. Por defecto se admiten strings UTF-8, números finitos y booleanos. Se rechazan null, objetos y recursos. |
| `keyWhitelist` | `[]` | Strings UTF-8; vacía significa sin restricción de whitelist. |
| `keyRegex` | `null` | Expresión regular PHP válida opcional. Si hay whitelist y regex, la clave debe cumplir ambas. |

Las claves superiores deben ser strings. `_execkernel`, `_history`, `_integrity` y `_session_age` siguen reservadas. El contexto tiene además un límite fijo de `128` entradas. La combinación de contextos conserva la política del receptor.

| Campo de `FlowSecurityPolicy` | Valor por defecto | Tipo, rango y efecto |
| --- | --- | --- |
| `allowedLangs` | `[]` | Strings de idioma UTF-8 no blancos y sin caracteres de control; vacía no añade restricción de idioma de política. Sigue aplicándose el contrato del grafo. |
| `forbiddenEdges` | `[]` | IDs enteros de aristas que rechaza la política. |
| `maxDepth` | `null` | Entero opcional ≥ `1` que limita la profundidad del recorrido. |
| `maxSessionStateSize` | `null` | Entero opcional ≥ `1`; presupuesto del estado serializado en bytes. |
| `transitionRateLimit` | `null` | `TransitionRateLimit(maxTransitions, windowSeconds)` opcional; ambos enteros positivos. |
| `contextPolicy` | `null` | Política de contexto opcional aplicada a los candidatos de operación. |

La política de frecuencia de transición exige un intervalo mínimo de `ceil(windowSeconds / maxTransitions)` segundos enteros entre transiciones. No es la ventana de recuento de peticiones de API ni el limitador por IP de Nginx. [Políticas de seguridad y credenciales](https://docs.execkernel.org/es/production/security-credentials/) explica las responsabilidades de la aplicación.

## Presupuestos del runtime

Los umbrales de aceptación temporales se configuran mediante `ExecKernelFactory::build(performanceBudget: new PerformanceBudget(...))` o en el wrapper de persistencia. Los valores son milisegundos positivos y finitos o `null` para desactivar cada umbral.

| Opción | Valor por defecto | Aplicación |
| --- | --- | --- |
| `operationMaxMs` | `null` | Cálculo de la operación del motor. |
| `customRuleMaxMs` | `null` | Duración de regla personalizada. |
| `ruleMaxMs` | `null` | Evaluación de reglas. |
| `navigationMaxMs` | `null` | Cálculo de navegación. |
| `TimeoutAwareSessionStore::maxDurationMs` | `20.0 ms` | Duración de persistencia instrumentada. |

Los siguientes límites estructurales siguen siendo constantes de `ExecKernel\Domain\Engine\PerformanceBudget`.

| Constante | Valor | Aplicación |
| --- | --- | --- |
| `MAX_CONDITIONS_PER_EDGE` | `32` | Condiciones asociadas a una arista. |
| `NODE_PAYLOAD_MAX_BYTES` | `65536 bytes` | Payload de nodo de decisión. |
| `TERMINAL_PAYLOAD_MAX_BYTES` | `131072 bytes` | Payload terminal. |
| `CONTEXT_MAX_ENTRIES` | `128` | Entradas superiores del contexto. |
| `CONTEXT_MAX_DEPTH` | `4` | Política de profundidad de contexto por defecto. |
| `HISTORY_MAX_LENGTH` | `256` | Límite por lista con `REJECT` y comprobaciones de restauración heredada. |

El historial `PRESERVE` no se trunca en `256`. `REJECT` rechaza añadir por encima de ese límite. La restauración del antiguo `TRUNCATE` añade comprobaciones de posible pérdida de datos; las nuevas incorporaciones lo normalizan a conservación. Consulta el [contrato de serialización](https://docs.execkernel.org/es/reference/session-state-serialization/).

El timeout de sandbox y el presupuesto de regla personalizada del runtime son independientes. Aumentar el timeout del driver no aumenta los umbrales temporales configurados. Las comprobaciones de duración tampoco crean por sí mismas un mecanismo de interrupción del sistema operativo.

## Loaders, importación y plugins

| Punto de configuración | Valor por defecto | Efecto |
| --- | --- | --- |
| `SchemaImporter::timezoneId` | `UTC` | Zona horaria para interpretar entradas temporales; un identificador inválido hace fallar la construcción. |
| `SchemaImporter::clock` | `null` | `DateTimeImmutable` explícito opcional; se convierte a la zona configurada. |
| `SchemaImporter::strict` | `false` | Rigor de importación/validación estructural. |
| `allowedCustomHandlers` del importador/loader JSON | `null` | Sin allowlist explícita; `[]` representa una lista explícitamente vacía. Declarar un handler no lo instala para ejecución. |
| `engineVersion` del importador/loader JSON | `1.0.0` | Versión utilizada para validar compatibilidad. |
| `compatibilityMode` del importador/loader JSON | `CompatibilityMode::LOOSE` | Política de compatibilidad, separada del flag `strict` del importador. |
| Versión de motor / modo de `PluginRegistry` | `1.0.0` / `LOOSE` | Configuración de compatibilidad de extensiones; no detecta automáticamente la versión del paquete. |
| Circuit breaker de reglas por defecto | `3` fallos / `60000 ms` | `RuleCircuitBreakerConfig(failureThreshold, windowMs)`; umbral ≥ `1`, ventana ≥ `0`. |

La [matriz de compatibilidad](https://docs.execkernel.org/es/reference/version-compatibility/) especifica la política de versiones; los [contratos de extensión](https://docs.execkernel.org/es/reference/plugin-extension-contracts/), el registro de handlers y plugins.

## Drivers de sandbox

Estos drivers están en `ExecKernel\Infrastructure\Sandbox` y exigen `timeoutMs` entero positivo.

| Driver | Valores del constructor por defecto | Frontera |
| --- | --- | --- |
| `FiberTimeoutDriver` | `timeoutMs=50`; `disabledFunctions=null` selecciona la lista incluida | Mismo proceso PHP; comprobaciones de duración alrededor de la ejecución cooperativa de Fiber. |
| `PHPDisabledFunctionsDriver` | `timeoutMs=50`, `memoryLimit='16M'`, `disabledFunctions=null`, `phpBinary='php'`, `openBasedir=null` | Subproceso PHP. `openBasedir` nulo usa el directorio temporal del sistema como base. |
| `DockerIsolatedDriver` | `executor=null`, `command=null`, `timeoutMs=200`, `workingDirectory=null`, `env=[]` | Transporte hacia un launcher aportado, o callback executor dentro del proceso. |

Aportar `disabledFunctions` sustituye la lista por defecto del driver. En el adaptador Docker, el callback tiene prioridad sobre el comando. Si no se aporta ninguno, la ejecución devuelve un fallo de sandbox. El propio comando debe proporcionar el aislamiento deseado; la clase no crea contenedores automáticamente. [Sandbox de reglas](https://docs.execkernel.org/es/production/rule-sandboxing/) explica cómo elegir esa frontera.

## Entrega de webhooks

`ResilientWebhookDispatcherConfig` exige `retryPolicy`, `timeoutMs`, `circuitBreaker` e `idempotency`. No existe una configuración global de entrega por defecto.

| Objeto de configuración | Campos obligatorios y validación |
| --- | --- |
| `WebhookRetryPolicy` | `maxAttempts ≥ 1`; `baseDelayMs ≥ 0`; `multiplier` finito ≥ `1`; `maxDelayMs ≥ 0`. Un máximo de delay cero elimina ese tope, con saturación ante desbordamiento entero. |
| `WebhookCircuitBreakerConfig` | `failureThreshold ≥ 1`, `recoveryTimeoutMs ≥ 0`, `successThreshold ≥ 1`. |
| `WebhookIdempotencyConfig` | `enabled`, `headerName` y `generator` de claves. Si está habilitado, el nombre de cabecera debe ser no vacío y distinto de `Content-Type`, `Accept` y `X-ExecKernel-Signature`. |
| `timeoutMs` del dispatcher | Entero positivo, en milisegundos. |

Estas opciones configuran el dispatcher que construye tu aplicación. Los campos del webhook de grafo y las entradas HMAC tienen su [contrato propio](https://docs.execkernel.org/es/reference/webhook-contracts-signatures/). Un string de secreto del grafo es literal; no se expanden automáticamente marcadores de entorno.

## Clientes SDK

| Propietario y opción | Valor por defecto | Alcance y restricción |
| --- | --- | --- |
| PHP `ExecKernel\Config\Config::baseUrl` | Obligatorio | URL HTTP(S) remota con host, sin userinfo, query, fragmento, espacios ni caracteres de control. Al leerla se retiran barras finales. |
| PHP `authToken` / `correlationId` | `null` / `null` | Autenticación y correlación salientes opcionales. |
| PHP `timeoutSeconds` | `10` | Entero positivo en segundos. Lo utiliza el transporte HTTP nativo. |
| PHP `local` | `false` | `Config::local()` crea la configuración local. |
| PHP `retryPolicy` | `RetryPolicy::noRetries()` | `retries=0` y `backoffMs=0`. Ambos no negativos; el backoff debe caber al convertirlo a microsegundos. |
| PHP `GuzzleTransport` PSR-18 | Configuración del cliente aportado | El cliente es propietario del deadline; no se aplica `Config::timeoutSeconds`. |
| Transporte JavaScript | `fetch` global o `fetchImpl` aportado | Sin opciones SDK de reintento, timeout o señal de aborto; redirects en modo `manual`. |
| Autenticación/correlación JavaScript | Opcionales | Las aplica el transporte configurado; no son una política de acceso del servidor. |

Los reintentos PHP se limitan a `inspect`/`status` de solo lectura y excepciones de conexión o timeout cuyo marcador `retryable_transport` permita reintentar. Las mutaciones no se repiten automáticamente. Las referencias [PHP](https://docs.execkernel.org/es/reference/php-sdk/) y [JavaScript](https://docs.execkernel.org/es/reference/javascript-sdk/) contienen los constructores y contratos de operación completos.

## Composición de la API independiente

`ExecKernelApi\Http\createApp` recibe motor y loader, con estas opciones:

| Opción | Valor por defecto | Alcance |
| --- | --- | --- |
| `sessionStore` | `NullSessionStore` de API | Interfaz de store de la API independiente, distinta de la interfaz del core. |
| `metricsRegistry` | `null` | Desactivado; inyecta explícitamente un `EndpointMetricsRegistry` para recoger métricas HTTP y registrar la ruta interna. |
| `rateLimitRequests` | `30` | Entero positivo de peticiones por sesión y ventana. |
| `rateLimitWindowSeconds` | `60` | Entero positivo en segundos. |
| `shouldApplyRateLimit` | `null` | Predicado opcional; tiene prioridad sobre la lista de endpoints. |
| `rateLimitTargetEndpoints` | `null` | Una lista no vacía personaliza la coincidencia si no hay predicado. Omitida o vacía utiliza los endpoints por defecto: `/execkernel/session/next` y `/execkernel/session/resume`. |

El limitador de peticiones mantiene estado local al proceso y admite hasta `4096` grupos activos de sesión. Su reloj por defecto es `time()`. No comparte contadores entre workers. El despliegue incluido aporta expresamente un predicado que desactiva este limitador y utiliza el límite de entrada.

## Entorno del despliegue y entrada HTTP

Estas variables pertenecen al despliegue de la API independiente, no a la librería core:

| Opción | Valor por defecto | Dónde se aplica |
| --- | --- | --- |
| `EXECKERNEL_BIND` | `127.0.0.1` | Dirección de escucha en el host de Compose. |
| `EXECKERNEL_PORT` | `4320` | Puerto del host, reenviado al `8080` de web. |
| `EXECKERNEL_API_IMAGE` / `EXECKERNEL_WEB_IMAGE` | `execkernel-api:local` / `execkernel-web:local` | Nombres de imágenes en Compose. |
| `EXECKERNEL_SESSION_TTL_SECONDS` | `86400` | Entero positivo de runtime; se pasa al store PDO de API. |
| `EXECKERNEL_SQLITE_PATH` | `/var/lib/execkernel/sessions.sqlite` | Ruta de base de datos del runtime; Compose la fija explícitamente. |
| `EXECKERNEL_GRAPH_DIR` | `/app/resources/graphs` | Directorio de catálogo del runtime; Compose lo fija explícitamente. La imagen contiene por defecto una copia del catálogo. |
| `EXECKERNEL_API_TOKEN_FILE` | Runtime: `/run/secrets/api_token`; fuente del host de Compose: `./.secrets/api-token` | El runtime lee y recorta espacios del archivo. El token exige `32–256` letras ASCII, dígitos, guiones bajos o guiones. |
| `EXECKERNEL_COMPOSER_AUTH_FILE` | `./.secrets/composer-auth.json` | Fuente del host para el secreto de build. |
| `EXECKERNEL_GRAPH_HOST_DIR` | Sin valor por defecto | Obligatorio solo en el override opcional que monta el catálogo; el directorio fuente debe existir. |

La lectura de entorno del runtime utiliza estos valores de reserva; cambiar una variable de ruta del host no reemplaza un valor literal que Compose ya haya fijado en el contenedor. La fuente del token en el host y su ruta dentro del contenedor son ubicaciones diferentes.

| Archivo incluido | Límite por defecto |
| --- | --- |
| Nginx | Cuerpo `128k`; timeout de cuerpo `10s`; envío/lectura `35s`; conexión FastCGI `3s`; keepalive `15s`. |
| Entrada API de Nginx | `10 peticiones/s` por IP, `burst=40`, `nodelay`; los rechazos devuelven `429`. |
| PHP INI | `memory_limit=128M`, `max_execution_time=25` segundos, `post_max_size=128K`; uploads desactivados. |
| PHP-FPM | Un hijo estático, `pm.max_requests=500`, `request_terminate_timeout=30s`. |

Son valores de los archivos de despliegue incluidos, no una jerarquía automática única de timeouts. [Configuración y acceso de API](https://docs.execkernel.org/es/production/api-config-access-rate-limits/) explica su interacción operativa.

## Telemetría de errores y límites de análisis

`RateLimitedErrorTelemetryEmitter` utiliza por defecto una ventana de `5` segundos, `50` eventos por grupo de sesión, severidad mínima `RULE_FAILURE`, `debug=false`, `4096` grupos y `8192` fingerprints. `maxPerSession=0` desactiva esa cuota; siguen aplicándose capacidad y otros filtros. Una lista explícita `allowedSeverities` tiene prioridad sobre la severidad mínima; `[]` rechaza todas. Debug omite estas comprobaciones de filtros y cuotas. El limitador utiliza tiempo de entrega, no el timestamp del evento, y conserva un limitador ya configurado al envolverlo.

Los límites de exploración del optimizador son `1000` caminos y `100000` unidades de trabajo por defecto, configurables hasta `1000000` cada uno. Sus umbrales de advertencias y valores específicos de CLI están en [Comandos de la CLI](https://docs.execkernel.org/es/reference/cli-commands/).
