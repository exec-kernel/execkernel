---
title: "Estado de sesión y contratos de serialización"
description: "Estado de dominio, historial, envelopes de persistencia, firmas de integridad y snapshot de sesión de la API independiente."
---

`SessionState` describe dónde está una sesión dentro de un grafo, el contexto utilizado para evaluar sus opciones y el camino recorrido. Un almacén añade la identidad y los datos de persistencia necesarios para recuperar ese estado. La API HTTP independiente lo envuelve en su propio `SessionSnapshot`.

Estas representaciones responden a preguntas distintas. Utiliza los campos de dominio para consultar la ejecución, el contrato del almacén para guardar o reconstruir el estado y el snapshot de la API para entender la concurrencia del servidor. Un snapshot de un SDK es otra representación del cliente; importarlo no restaura un backup del servidor.

## Identificar la representación

| Representación | Contiene | Reconstrucción o uso |
|---|---|---|
| `SessionState::toArray()` | Identidad del grafo, nodo actual, contexto, historial y marcas temporales | `SessionState::fromArray()` reconstruye un objeto de dominio. El array no contiene el ID de búsqueda de la sesión. |
| `SessionStatePersistenceSerializer::serialize()` | Campos de dominio más `engine_version` y `time_snapshot` | Normaliza una representación persistible y comprueba la reconstrucción exacta del dominio. |
| Documento del almacén filesystem del core | Estado serializado más `session_id` | El almacén comprueba que la identidad del documento coincide con el ID solicitado. |
| Entrada del almacén en memoria del core | Estado serializado bajo una clave que aporta tu aplicación | La clave identifica la sesión; `save()` no añade `session_id` al valor. |
| `ExecKernelApi\Application\Session\SessionSnapshot` | `sessionId`, `state`, `lang` y `writeVersion` opcional | Objeto del servidor que se pasa al puerto de almacenamiento de la API. |
| Registro SQL de la API | JSON del estado, campos duplicados para consulta, idioma, token de escritura y firma opcional | La API valida el registro y reconstruye su snapshot. |
| Snapshot de SDK | Representación de la sesión en el cliente | Las referencias del [SDK PHP](https://docs.execkernel.org/es/reference/php-sdk/) y del [SDK JavaScript](https://docs.execkernel.org/es/reference/javascript-sdk/) recogen sus propios campos. |

Una [exportación de estado o traza de debug](https://docs.execkernel.org/es/reference/state-export-replay/) tiene otro formato. Ninguna de ellas es el envelope del almacén del core descrito aquí.

## Campos de dominio

`SessionState::toArray()` emite todos los campos siguientes. La columna de presencia describe `SessionState::fromArray()`; el serializador de persistencia impone los requisitos adicionales de la sección posterior.

| Campo | Valor PHP | Presencia y significado |
|---|---|---|
| `graph_code` | `string` | Obligatorio, no puede quedar en blanco. Identidad canónica del grafo. |
| `flow_id` | `?int` | Opcional; por defecto `null`. Identidad numérica heredada del grafo. Rechaza strings numéricos. |
| `current_node` | `int` | Obligatorio. ID del nodo actual. Su existencia se comprueba al utilizar el estado con un grafo. |
| `context` | `array` | Por defecto `[]` si falta o es `null`. Se reconstruye mediante `Context::fromArray()` con la política suministrada. |
| `history` | `array` | Por defecto `[]` si falta o es `null`. Se reconstruye mediante `History::fromArray()`. |
| `created_at` | `int` | Timestamp Unix obligatorio, en segundos. Creación de la sesión. |
| `updated_at` | `int` | Timestamp Unix obligatorio, en segundos. Última actualización registrada del estado. |
| `last_transition_at` | `int` | Timestamp Unix obligatorio, en segundos. Última transición. |
| `graph_version` | `?string` | Opcional; por defecto `null`. Revisión del grafo asociada al estado. |
| `dsl_version` | `?string` | Opcional; por defecto `null`. Versión de DSL/modelo asociada al estado. |

La invariante temporal es `created_at <= last_transition_at <= updated_at`. El constructor no exige IDs o timestamps positivos. La reconstrucción requiere enteros reales para IDs y timestamps; no convierte strings numéricos.

`assertGraphCode(string $graphCode): void` exige igualdad exacta del código de grafo. `assertGraphRevision(Graph $graph): void` exige además igualdad exacta de `graph_version` y `dsl_version`, incluido `null`. Un snapshot de una revisión antigua no se vincula silenciosamente al último grafo.

Este estado de dominio corresponde a una sesión que recorrió la arista `101` del nodo `10` al `20`. El indicador `reviewed` de la aplicación forma parte del contexto.

```json
{
  "graph_code": "state-contract",
  "flow_id": 7,
  "current_node": 20,
  "context": {"reviewed": true},
  "history": {
    "edges": [101],
    "nodes": [10, 20],
    "overflow_policy": "preserve"
  },
  "created_at": 1767225600,
  "updated_at": 1767225601,
  "last_transition_at": 1767225601,
  "graph_version": "1.0.0",
  "dsl_version": "1.0"
}
```

Descarga [session-state-domain.json](../../examples/reference/session-state-domain.json). Su reconstrucción conserva los tipos y valores mostrados.

### Contexto

Las claves del primer nivel deben ser strings aceptados por `ContextValidationPolicy`. La política predeterminada admite como valores strings UTF-8, enteros, floats finitos y booleanos. Rechaza `null`, objetos, recursos y arrays. Los arrays requieren `allowArrays: true` y siguen sujetos a las comprobaciones de profundidad y de valores.

Las claves reservadas del primer nivel son `_execkernel`, `_history`, `_integrity` y `_session_age`. Una lista blanca o una expresión regular configurada puede restringirlas más. La referencia de [configuración, valores por defecto y límites](https://docs.execkernel.org/es/reference/configuration-defaults-limits/) recoge los presupuestos de contexto e historial.

### Historial

| Campo | Contrato |
|---|---|
| `edges` | IDs enteros de las aristas recorridas, en el orden conservado; por defecto `[]` en `History::fromArray()`. |
| `nodes` | IDs enteros de los nodos visitados, en el orden conservado; por defecto `[]` en `History::fromArray()`. |
| `overflow_policy` | `preserve`, `reject` o el valor heredado `truncate`. Si falta o es `null`, la reconstrucción utiliza `reject`. |

`new History()` usa `preserve` por defecto, mientras que `History::fromArray()` sin política usa `reject`. `reject` lanza una excepción si cualquiera de las colecciones supera el presupuesto configurado. `preserve` conserva la colección completa.

Los datos heredados con `truncate` que alcanzan o superan el límite histórico se rechazan porque no puede descartarse una pérdida previa. Puede leerse un historial heredado más corto conservando su marcador; los cambios posteriores pasan a preservar, sin truncar el nuevo historial. El serializador de persistencia exige además que ambas colecciones sean listas. El historial por sí solo no aporta las actualizaciones de contexto ni los resultados de condiciones necesarios para un replay histórico.

## Serializador de persistencia

`ExecKernel\SessionStore\SessionStatePersistenceSerializer` expone estas operaciones:

| Firma | Resultado y comprobaciones |
|---|---|
| `serialize(SessionState $state, ?string $graphCode = null, ?string $engineVersion = null, ?array $timeSnapshot = null): array` | Comprueba opcionalmente la identidad del grafo, añade `engine_version` y `time_snapshot`, normaliza, reconstruye el dominio y verifica la igualdad exacta con su array original. |
| `deserialize(array $payload, ?ContextValidationPolicy $contextPolicy = null, ?SessionIntegrityInterface $integrity = null, ?string $signature = null): SessionState` | Normaliza el payload y reconstruye el estado. Una política de contexto explícita tiene prioridad sobre la configurada en el serializador. |
| `normalize(array $payload): array` | Requiere arrays `context` y `history`, y listas explícitas `history.edges` y `history.nodes`. Copia datos declarativos y normaliza los tres timestamps. |
| `encode(array $payload): string` | Codifica JSON con `JSON_PRESERVE_ZERO_FRACTION` y comprueba igualdad exacta tras codificar y decodificar. |
| `decode(string $json): array` | Exige un objeto JSON; rechaza JSON mal formado, claves duplicadas y desbordamiento de enteros. Por sí solo no reconstruye ni normaliza una sesión. |
| `assertSessionId(array $payload, string $sessionId): void` | Si existe `session_id`, exige igualdad estricta con el ID de búsqueda. |

A diferencia de la reconstrucción directa del dominio, `normalize()` admite strings temporales que `DateTimeEvaluator` pueda interpretar como fechas absolutas y los convierte en segundos enteros. Utiliza offsets de zona explícitos al intercambiar fechas en strings. `engine_version` y `time_snapshot` son metadatos de persistencia; no son campos de dominio y `deserialize()` no los restaura en `SessionState` ni los utiliza como comprobación de compatibilidad.

El [ejemplo de envelope filesystem](../../examples/reference/session-state-store-envelope.json) contiene el mismo estado de dominio más:

```json
{
  "engine_version": null,
  "time_snapshot": null,
  "session_id": "state-session"
}
```

Este bloque sólo muestra los campos adicionales. La descarga completa contiene un único objeto con los campos de dominio y del almacén. El almacén filesystem obtiene el nombre del archivo del SHA-256 del ID de búsqueda y comprueba la identidad del documento al cargarlo. El estado de dominio sigue sin tener una propiedad `sessionId`.

## Almacén del core y escrituras condicionales

| Puerto del core | Firma |
|---|---|
| `SessionStoreInterface` | `save(string $sessionId, SessionState $state): SessionPersistenceResult` |
| | `load(string $sessionId): ?SessionState` |
| | `delete(string $sessionId): void` |
| `ConditionalSessionStoreInterface` | `supportsConditionalWrites(): bool` |
| | `getStateHash(SessionState $state): string` |
| | `saveWithExpectedHash(string $sessionId, SessionState $state, ?string $expectedHash): SessionPersistenceResult` |
| | `createIfAbsent(string $sessionId, SessionState $state): SessionPersistenceResult` |

`SessionPersistenceResult` contiene `state: SessionState`, `persisted: bool`, `stateHash: ?string` y `warnings: array`. Un cálculo correcto y un guardado confirmado son resultados distintos: consulta `persisted`. Los almacenes ordinarios filesystem y en memoria devuelven un resultado persistido sin hash de estado.

Un hash de estado es un valor opaco de concurrencia producido por la implementación de versionado/almacenamiento configurada. No es un campo de `SessionState`, una versión del grafo ni una firma de autenticidad. Las implementaciones básicas de `SessionStoreInterface` no prometen escrituras condicionales por el hecho de calcular un hash. [Concurrencia y revisiones](https://docs.execkernel.org/es/state/concurrency-revisions/) explica la composición admitida y la gestión de fallos.

## Contratos de integridad

| Interfaz | Métodos | Significado |
|---|---|---|
| `SessionIntegrityInterface` | `sign(SessionState $state): string`; `verify(SessionState $state, string $signature): bool` | Autentica un snapshot de estado. |
| `SessionBoundIntegrityInterface` | Añade `signForSession(string $sessionId, SessionState $state): string` y `verifyForSession(string $sessionId, SessionState $state, string $signature): bool` | Autentica el estado y la identidad de búsqueda de la sesión. |

`HmacSessionIntegritySigner` utiliza HMAC SHA-256 con dominios separados para firmas de snapshot y firmas ligadas a una sesión. `Infrastructure\Security\HmacSessionIntegrity` delega en esa implementación. Una firma ligada a sesión no puede trasladarse a otro ID de sesión, y una firma de snapshot no la sustituye.

Al suministrar un verificador a `SessionState::fromArray()` o `deserialize()`, la firma puede proceder del argumento explícito o de `integrity`/`signature` en el payload. Todos los valores suministrados deben ser el mismo string no vacío. Las firmas ausentes, contradictorias o inválidas provocan `SessionIntegrityException`. Sin verificador, la reconstrucción no autentica esos campos.

`SignedSessionStore` requiere integridad ligada a sesión y un almacén de firmas separado. Comprueba las firmas al cargar y confirma que la firma quedó almacenada después de escribir el estado. Por tanto, un fallo al almacenar la firma puede informar de que el estado ya se escribió. Rechaza envolver un almacén interno que anuncie escrituras condicionales; la persistencia condicional se coloca por fuera de este decorador. [Serialización e integridad](https://docs.execkernel.org/es/state/serialization-integrity/) desarrolla esa composición.

## Snapshot y registro SQL de la API independiente

El objeto PHP de la API tiene este constructor:

```php
use ExecKernelApi\Application\Session\SessionSnapshot;

new SessionSnapshot(
    sessionId: $sessionId,
    state: $state,
    lang: $lang,
    writeVersion: null,
);
```

Aquí `$state` es un `SessionState` de dominio. `writeVersion` es un token opcional del almacén de la API. `sameContent()` compara el ID de sesión, el idioma y el estado de dominio codificado; no compara el token. `withWriteVersion(string $version): self` devuelve un snapshot con un token.

| Operación del almacén de la API | Contrato |
|---|---|
| `save(SessionSnapshot $snapshot): void` | Escritura ordinaria; argumentos y retorno distintos de los del puerto del core. |
| `load(string $sessionId): ?SessionSnapshot` | Devuelve un snapshot de la API, incluidos idioma y token persistido. |
| `delete(string $sessionId): void` | Elimina la sesión de la API. |
| `createIfAbsent(SessionSnapshot $snapshot): SessionSnapshot` | Creación condicional; devuelve el snapshot almacenado. |
| `saveIfUnchanged(SessionSnapshot $expected, SessionSnapshot $snapshot): SessionSnapshot` | Exige que identidad, token y contenido esperados coincidan con el snapshot almacenado; devuelve el nuevo snapshot persistido. |

La implementación PDO de la API requiere SQLite. Los campos de su fila son `session_id`, `flow_id`, `current_node_id`, `payload_json`, `lang`, `created_at`, `updated_at`, `last_transition_at`, `write_version` y `signature`. `payload_json` contiene el envelope de persistencia, incluido `session_id`. Las columnas numéricas y temporales duplicadas deben coincidir con el estado decodificado.

El `write_version` generado contiene 32 caracteres hexadecimales en minúsculas y cambia en cada escritura confirmada. Pertenece a este protocolo de persistencia de la API. Si una fila contiene firma, hace falta un verificador configurado; con integridad activa se rechaza una firma ligada a sesión ausente o inválida. Los registros ilegibles son errores, no sesiones inexistentes.

El envelope público de respuesta se recoge en [endpoints y payloads HTTP](https://docs.execkernel.org/es/reference/http-api-endpoints/). No es el registro SQL ni el objeto `SessionSnapshot` del servidor.
