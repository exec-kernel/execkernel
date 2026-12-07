---
title: "Contratos de estado y serialización de sesiones"
description: "Estado de dominio, historial, envoltorios de persistencia, firmas de integridad e instantánea de sesión de la API independiente."
---

`SessionState` de dominio, los envoltorios de almacén y `SessionSnapshot` de la API independiente son formatos distintos. Importar una instantánea del SDK no restaura el estado del backend. Consulta [Almacenar sesiones](https://docs.execkernel.org/es/guides/session-storage/) para la integración.

## Identificar la representación

| Representación | Contiene | Reconstrucción o uso |
|---|---|---|
| `SessionState::toArray()` | Identidad de grafo, nodo actual, contexto, historial e instantes | `SessionState::fromArray()` reconstruye un objeto de dominio. No hay ID de búsqueda de sesión en este array. |
| `SessionStatePersistenceSerializer::serialize()` | Campos de dominio más `engine_version` y `time_snapshot` | Normaliza una representación persistible y comprueba la reconstrucción exacta del dominio. |
| Documento de sistema de archivos de Core | Estado serializado más `session_id` | El almacén de archivos comprueba la identidad incluida frente al ID de búsqueda solicitado. |
| Entrada en memoria de Core | Estado serializado bajo una clave de búsqueda proporcionada por la aplicación | La clave identifica la sesión; `save()` no añade un campo `session_id` a su valor. |
| `ExecKernelApi\Application\Session\SessionSnapshot` | `sessionId`, `state`, `lang` y `writeVersion` opcional | Objeto de servidor de la API que se pasa al puerto de almacenamiento de la API. |
| Registro SQL de la API | JSON de estado, campos de consulta duplicados, idioma, token de escritura y firma opcional | La API valida el registro y reconstruye su instantánea. |
| Instantánea del SDK | Representación de sesión del cliente | Consulta las referencias del [SDK PHP](https://docs.execkernel.org/es/reference/php-sdk/) y [SDK JavaScript](https://docs.execkernel.org/es/reference/javascript-sdk/) para sus propios campos. |

Una [exportación de estado o traza de depuración](https://docs.execkernel.org/es/reference/state-export-replay/) tiene un formato distinto. Ninguna de ellas es el envoltorio de almacén de Core descrito aquí.

## Campos de dominio

Campos emitidos por `SessionState::toArray()`; la presencia describe `fromArray()`. El serializador de persistencia tiene requisitos más estrictos.

| Campo | Valor PHP | Obligatoriedad y significado |
|---|---|---|
| `graph_code` | `string` | Obligatorio, no vacío ni compuesto solo por espacios. Identidad canónica del grafo. |
| `flow_id` | `?int` | Opcional; valor predeterminado `null`. Identidad numérica anterior del grafo. Se rechazan las cadenas numéricas. |
| `current_node` | `int` | Obligatorio. ID del nodo actual. La existencia del nodo se comprueba al utilizar el estado con un grafo. |
| `context` | `array` | Toma el valor predeterminado `[]` cuando está ausente o es `null`. Se reconstruye mediante `Context::fromArray()` con la política proporcionada. |
| `history` | `array` | Toma el valor predeterminado `[]` cuando está ausente o es `null`. Se reconstruye mediante `History::fromArray()`. |
| `created_at` | `int` | Instante Unix obligatorio en segundos. Instante de creación de sesión. |
| `updated_at` | `int` | Instante Unix obligatorio en segundos. Última actualización de estado registrada. |
| `last_transition_at` | `int` | Instante Unix obligatorio en segundos. Última transición. |
| `graph_version` | `?string` | Opcional; valor predeterminado `null`. Revisión del grafo asociada al estado. |
| `dsl_version` | `?string` | Opcional; valor predeterminado `null`. Versión de DSL/modelo asociada al estado. |

Invariante: `created_at <= last_transition_at <= updated_at`. La reconstrucción del dominio requiere ID/instantes enteros, sin exigir positividad ni convertir cadenas.

`assertGraphCode(string $graphCode): void` requiere igualdad exacta del código de grafo. `assertGraphRevision(Graph $graph): void` requiere además igualdad exacta de `graph_version` y `dsl_version`, incluido `null`. Una instantánea de una revisión anterior no se vuelve a vincular silenciosamente al último grafo.

### Contexto

Las claves de primer nivel deben ser cadenas aceptadas por `ContextValidationPolicy`. La política predeterminada permite cadenas UTF-8, enteros, floats finitos y booleanos como valores. Rechaza `null`, objetos, recursos y arrays. Los arrays requieren `allowArrays: true` y siguen sujetos a las comprobaciones de profundidad y valores.

Claves reservadas: `_execkernel`, `_history`, `_integrity`, `_session_age`. Las políticas de lista de permitidos y expresión regular pueden restringirlas más. Consulta [Configuración y límites](https://docs.execkernel.org/es/reference/configuration-defaults-limits/).

### Historial

| Campo | Contrato |
|---|---|
| `edges` | ID enteros de aristas recorridas en el orden conservado; valor predeterminado `[]` en `History::fromArray()`. |
| `nodes` | ID enteros de nodos visitados en el orden conservado; valor predeterminado `[]` en `History::fromArray()`. |
| `overflow_policy` | `preserve` o `reject`. Si está ausente o es `null`, se convierte en `reject` durante la reconstrucción. Consulta las formas anteriores más abajo. |

`new History()` toma `preserve` como valor predeterminado, mientras que `History::fromArray()` sin política toma `reject`. `reject` lanza una excepción cuando cualquiera de las colecciones del historial supera el límite configurado. `preserve` conserva la colección completa.

El serializador de persistencia requiere que ambas colecciones del historial sean listas. El historial por sí solo no proporciona las actualizaciones de contexto y los resultados de condiciones necesarios para el replay histórico.

### Ejemplo de dominio

Estado después de que la arista 101 lleve del nodo 10 al 20:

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

[Descargar session-state-domain.json](https://docs.execkernel.org/examples/reference/session-state-domain.json).

## Serializador de persistencia

`ExecKernel\SessionStore\SessionStatePersistenceSerializer` expone estas operaciones:

| Firma | Resultado y comprobaciones |
|---|---|
| `serialize(SessionState $state, ?string $graphCode = null, ?string $engineVersion = null, ?array $timeSnapshot = null): array` | Comprueba opcionalmente la identidad del grafo, añade `engine_version` y `time_snapshot`, normaliza, reconstruye el objeto de dominio y comprueba la igualdad exacta con su array original. |
| `deserialize(array $payload, ?ContextValidationPolicy $contextPolicy = null, ?SessionIntegrityInterface $integrity = null, ?string $signature = null): SessionState` | Normaliza el payload y reconstruye el estado. Una política de contexto explícita prevalece sobre la configurada en el serializador. |
| `normalize(array $payload): array` | Requiere arrays `context` y `history`, y listas explícitas `history.edges` y `history.nodes`. Copia datos declarativos y normaliza los tres instantes. |
| `encode(array $payload): string` | Codifica JSON con `JSON_PRESERVE_ZERO_FRACTION` y comprueba la igualdad exacta de codificación/decodificación. |
| `decode(string $json): array` | Requiere un objeto JSON; rechaza JSON mal formado, claves duplicadas y desbordamiento de enteros. No reconstruye ni normaliza por sí solo una sesión. |
| `assertSessionId(array $payload, string $sessionId): void` | Si `session_id` está presente, requiere igualdad estricta con el ID de búsqueda. |

A diferencia de la reconstrucción directa del dominio, `normalize()` admite cadenas de instante que `DateTimeEvaluator` puede interpretar como fechas absolutas y las convierte en segundos enteros. Utiliza desplazamientos de zona horaria explícitos al intercambiar cadenas de fecha. `engine_version` y `time_snapshot` son metadatos de persistencia; no son campos de dominio y `deserialize()` no los restaura en `SessionState` ni los utiliza como comprobación de compatibilidad.

El [envoltorio de sistema de archivos](https://docs.execkernel.org/examples/reference/session-state-store-envelope.json) añade estos campos al estado de dominio:

```json
{
  "engine_version": null,
  "time_snapshot": null,
  "session_id": "state-session"
}
```

El envoltorio completo es un objeto. Los nombres de archivo del sistema de archivos se derivan del SHA-256 del ID de búsqueda de sesión; la identidad se verifica al cargar. `SessionState` no tiene ninguna propiedad `sessionId`.

## Almacén de Core y escrituras condicionales

| Puerto de Core | Firma |
|---|---|
| `SessionStoreInterface` | `save(string $sessionId, SessionState $state): SessionPersistenceResult` |
| | `load(string $sessionId): ?SessionState` |
| | `delete(string $sessionId): void` |
| `ConditionalSessionStoreInterface` | `supportsConditionalWrites(): bool` |
| | `getStateHash(SessionState $state): string` |
| | `saveWithExpectedHash(string $sessionId, SessionState $state, ?string $expectedHash): SessionPersistenceResult` |
| | `createIfAbsent(string $sessionId, SessionState $state): SessionPersistenceResult` |

`SessionPersistenceResult`: `state: SessionState`, `persisted: bool`, `stateHash: ?string`, `warnings: array`. Los almacenes básicos de archivos y memoria devuelven resultados persistidos sin hash de estado.

Hash de estado: token opaco de versionado/almacén, no campo de dominio, versión de grafo ni firma. Calcular un hash no proporciona escrituras condicionales a un almacén básico. Consulta [Peticiones concurrentes](https://docs.execkernel.org/es/guides/concurrency/).

## Contratos de integridad

| Interfaz | Métodos | Significado |
|---|---|---|
| `SessionIntegrityInterface` | `sign(SessionState $state): string`; `verify(SessionState $state, string $signature): bool` | Autentica una instantánea de estado. |
| `SessionBoundIntegrityInterface` | Añade `signForSession(string $sessionId, SessionState $state): string` y `verifyForSession(string $sessionId, SessionState $state, string $signature): bool` | Autentica tanto el estado como la identidad de búsqueda de sesión. |

`HmacSessionIntegritySigner` utiliza HMAC SHA-256 con dominios separados para firmas de instantánea y vinculadas a sesión. Una firma vinculada a sesión no se puede trasladar a otro ID de sesión y una firma de instantánea no la sustituye.

Cuando se proporciona un verificador de integridad a `SessionState::fromArray()` o `deserialize()`, la firma puede proceder del argumento explícito o de `integrity`/`signature` del payload. Cada valor proporcionado debe ser la misma cadena no vacía. Las firmas ausentes, en conflicto o no válidas provocan `SessionIntegrityException`. Sin un verificador, la reconstrucción no autentica estos campos.

`SignedSessionStore` requiere integridad vinculada a sesión y un almacén de firmas independiente. Comprueba las firmas durante la carga y confirma que se haya almacenado una firma después de escribir el estado. Por tanto, un fallo de almacenamiento de firma puede indicar que la escritura de estado ya se realizó correctamente. Rechaza envolver un almacén interno que ya anuncia escrituras condicionales; la persistencia condicional corresponde al exterior de este decorador. Consulta [serialización e integridad](https://docs.execkernel.org/es/guides/session-storage/) para esa composición.

## Formas anteriores admitidas

Los datos antiguos `truncate` que alcanzan o superan el límite histórico se rechazan porque no se puede descartar una pérdida anterior. Un historial anterior más corto puede leerse con su marcador; los cambios posteriores conservan en lugar de truncar el nuevo historial.

## Instantánea y registro SQL de la API independiente

**Para quienes implementan un almacén personalizado de la API independiente.** Si tu aplicación llama a la API mediante HTTP, utiliza en su lugar el contrato de respuesta de la [API HTTP independiente](https://docs.execkernel.org/es/reference/http-api-endpoints/).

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

`sameContent()` compara ID de sesión, idioma y estado de dominio codificado, excluyendo `writeVersion`. `withWriteVersion(string $version): self` devuelve la instantánea con un token.

| Operación de almacén de API | Contrato |
|---|---|
| `save(SessionSnapshot $snapshot): void` | Escritura ordinaria; tipo de retorno y lista de argumentos distintos del puerto de Core. |
| `load(string $sessionId): ?SessionSnapshot` | Devuelve una instantánea de API, incluido idioma y token de escritura persistido. |
| `delete(string $sessionId): void` | Elimina la sesión de API. |
| `createIfAbsent(SessionSnapshot $snapshot): SessionSnapshot` | Creación condicional; devuelve la instantánea almacenada. |
| `saveIfUnchanged(SessionSnapshot $expected, SessionSnapshot $snapshot): SessionSnapshot` | Requiere que identidad, token y contenido esperados coincidan con la instantánea almacenada; devuelve la nueva instantánea almacenada. |

La implementación PDO de la API requiere SQLite. Los campos de sus registros son `session_id`, `flow_id`, `current_node_id`, `payload_json`, `lang`, `created_at`, `updated_at`, `last_transition_at`, `write_version` y `signature`. `payload_json` contiene el envoltorio de persistencia, incluido `session_id`. Las columnas numéricas y de tiempo duplicadas deben coincidir con el estado decodificado.

El `write_version` generado tiene 32 caracteres hexadecimales en minúsculas y cambia con cada escritura confirmada. Pertenece a este protocolo de persistencia de API. Si un registro tiene firma, se requiere un verificador configurado; cuando la integridad está habilitada, una firma vinculada a sesión ausente o no válida se rechaza. Los registros ilegibles son errores, no sesiones ausentes.

Formato público transmitido de la API: [Endpoints y payloads HTTP](https://docs.execkernel.org/es/reference/http-api-endpoints/), no el registro SQL ni `SessionSnapshot`.
