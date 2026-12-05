---
title: "Concurrencia y revisiones de sesión"
description: "Evita que dos peticiones sobrescriban el avance de una sesión comprobando el estado de origen y confirmando una escritura condicional."
---

Dos peticiones pueden leer la misma sesión y calcular estados siguientes distintos. Ocurre cuando alguien abre dos pestañas, pulsa dos veces o envía otra petición antes de que termine la primera. Cada elección puede ser válida para el estado que leyó. Tu aplicación todavía tiene que decidir qué resultado pasa a ser la sesión guardada.

Una **escritura condicional** guarda un candidato solo si la sesión almacenada sigue coincidiendo con la revisión que leyó la petición. Comparar la revisión y escribir el resultado debe formar una sola operación protegida. Si otra petición ya ha confirmado su avance, la escritura desactualizada falla y tu aplicación recupera el estado actual.

## Dónde aparece el conflicto

Retomamos el grafo `learning-path` de [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). En el nodo `10`, la arista `101` selecciona una guía y llega al terminal `20`; la arista `102` selecciona práctica y llega al terminal `30`. Ambas están disponibles cuando el contexto contiene `practiceEnabled: true`.

Supongamos que las peticiones A y B leen ese estado inicial. A calcula el resultado de la guía; B calcula el de la práctica. Si tu aplicación guarda ambos sin condición, la segunda escritura sustituye a la primera. La primera petición podría haber comunicado ya que se ha seleccionado la guía.

El diagrama llama `H0` al hash de comparación del estado inicial y `H1` al del estado guardado de la guía. Son etiquetas breves para tokens opacos, no valores que debas construir a mano.

![Las peticiones A y B leen H0 y calculan elecciones distintas. A guarda el nodo 20 con H0 y el hash almacenado pasa a H1. El guardado de B con H0 entra en conflicto; después B lee el nodo 20 confirmado.](../../assets/state/cards-06/revisions-concurrency-es.svg)

Con una escritura condicional, el guardado de A se acepta porque el almacén todavía contiene `H0`. El de B falla porque ahora contiene `H1`. B debe utilizar el estado confirmado de la guía al responder o proponer otra acción.

## El token y la escritura cumplen funciones distintas

En la librería core, `HashStateVersioning` calcula un hash determinista de la proyección serializada completa del estado, conservando sus tipos y su orden. El hash identifica ese valor de estado; no es un contador que aumente con cada escritura.

Puedes pasar ese hash a `choose()` mediante `expectedStateHash`. Cuando el motor tiene un proveedor `HashStateVersioning` y un `sessionId`, comprueba el estado guardado y el estado de entrada frente al token antes de calcular la transición. Así detecta una petición que ya estaba desactualizada al comenzar la operación.

Todavía queda un intervalo entre el cálculo y la persistencia. Otra petición puede escribir después de esa comprobación. Por eso el guardado necesita su propia comparación al confirmar:

| Mecanismo | Qué comprueba |
|---|---|
| `HashStateVersioning` con `expectedStateHash` | El estado que se interpreta coincide con el valor guardado esperado cuando el motor lo comprueba. |
| `saveWithExpectedHash()` con un hash no nulo | El valor guardado sigue coincidiendo cuando el almacén protege conjuntamente la comparación y la escritura. |
| Una lectura después de un guardado ordinario | La aplicación puede observar el resultado guardado en ese instante; no impide que otro escritor intervenga. |

A la combinación de comparación y escritura se la suele llamar **compare-and-swap**, o CAS. Leer, comparar y después guardar sin proteger el conjunto no ofrece esa garantía.

## Configura un almacén que proteja la confirmación

La interfaz core `ConditionalSessionStoreInterface` añade `createIfAbsent()`, `getStateHash()` y `saveWithExpectedHash()` al [contrato de almacenamiento de sesiones](https://docs.execkernel.org/es/state/session-stores/). `LockingSessionStore` la implementa bloqueando la clave de la sesión, leyendo el almacén subyacente real, comparando el hash esperado y escribiendo mientras mantiene ese mismo bloqueo.

Para una aplicación que guarda archivos en un solo equipo, el ejemplo utiliza `FilesystemSessionStore` y una implementación de `SessionLockInterface` de la aplicación basada en `flock()` de PHP:

```php
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\SessionStore\FilesystemSessionStore;
use ExecKernel\SessionStore\HashStateVersioning;
use ExecKernel\SessionStore\LockingSessionStore;

$backing = new FilesystemSessionStore($stateDirectory);
$store = new LockingSessionStore(
    $backing,
    new RevisionsFileLock($lockDirectory),
);
$engine = (new ExecKernelFactory())->build(
    stateVersioning: new HashStateVersioning($backing),
);
```

`RevisionsFileLock` es código de ejemplo de la aplicación, disponible en la descarga de esta página. Todos los procesos que escriban estas sesiones deben utilizar el mismo directorio de estados y el mismo directorio de bloqueos, con el mismo protocolo. Los directorios pertenecen a tu aplicación y esos procesos deben poder escribir en ellos. El ejemplo cubre procesos que cooperan en un equipo; no proporciona un bloqueo distribuido.

`NullSessionLock` no aporta exclusión, y `LockingSessionStore` rechaza las escrituras protegidas con ese bloqueo. Un bloqueo propio debe proteger de verdad a todos los escritores que compitan: el wrapper no puede hacer cooperar a un escritor ajeno. En particular, no lo omitas escribiendo directamente en `$backing`.

La factoría también admite un `sessionLock` para las operaciones del motor. Ese bloqueo termina antes de que `choose()` devuelva el control a tu aplicación, por lo que no cubre un guardado posterior. El bloqueo del almacén protege la persistencia que mostramos aquí.

## Conserva el token original hasta guardar

Para una sesión existente, obtén el token del estado que has leído. Conserva ese token junto al candidato; no lo sustituyas por un hash del candidato:

```php
$before = $store->load($sessionId)
    ?? throw new RuntimeException('Session missing.');
$expectedHash = $store->getStateHash($before);

$result = $engine->choose(
    $graph, $before, $edgeId, $lang,
    sessionId: $sessionId,
    expectedStateHash: $expectedHash,
    deferEvents: true,
);
```

Aquí `$graph` es la definición correspondiente a la sesión guardada y `$edgeId` es la elección que ha recibido la aplicación. El resultado contiene un estado candidato. El estado guardado permanece igual hasta que tu aplicación lo confirma.

El lote de eventos queda retenido en memoria para que los listeners no reciban ese candidato como un resultado confirmado de la aplicación. Se utiliza la publicación diferida explicada en [Eventos y listeners de runtime](https://docs.execkernel.org/es/extending/events-listeners/).

```php
try {
    $saved = $store->saveWithExpectedHash(
        $sessionId, $result->state, $expectedHash,
    );
    if (!$saved->persisted) {
        throw new RuntimeException('The choice was not saved.');
    }
} catch (Throwable $error) {
    $result->eventBatch?->discard();
    throw $error;
}

$result->eventBatch?->publish();
```

Para una sesión nueva, utiliza `createIfAbsent()`: una colisión de identificadores no debe sustituir a otra sesión. Pasar `null` a `saveWithExpectedHash()` conserva el comportamiento de guardado sin condición; no significa crear solo si la clave está libre.

Si la escritura se confirma pero no se puede confirmar la liberación del bloqueo, `LockingSessionStore` devuelve la advertencia `lock_release_unconfirmed` e impide nuevas mutaciones de esa sesión a través del mismo wrapper. El resultado guardado no se ha revertido. Inspecciona la advertencia y resuelve quién conserva el bloqueo antes de continuar escribiendo; la lectura sigue disponible.

## Responde al conflicto con la sesión actual

Una escritura condicional desactualizada lanza `SessionPersistenceConflictException`, con código `EK-STATE-007`. Descarta el lote de eventos de ese candidato y vuelve a cargar la sesión. Tu aplicación puede mostrar el resultado actual con un mensaje como «Esta sesión ha cambiado en otra petición».

No apliques automáticamente la elección antigua al estado nuevo. Esa arista podría haber dejado de estar disponible, o puede que la persona deba confirmar de nuevo su intención. Lo mismo afecta al trabajo externo: calcular un candidato no debería significar que ya se ha realizado una acción de negocio irreversible.

El [ejemplo completo de dos peticiones](https://docs.execkernel.org/examples/state/revisions-conflict.php) utiliza [este bloqueo de la aplicación](https://docs.execkernel.org/examples/state/revisions-file-lock.php) y la [definición existente de learning-path](https://docs.execkernel.org/examples/graphs/learning-path.json). Coloca los tres archivos en la raíz de tu proyecto, junto a `vendor/`. El script utiliza un directorio temporal aislado y lo elimina al terminar. Su resultado observable es:

```json
{
  "same_initial_hash": true,
  "candidate_nodes": [20, 30],
  "first_write_persisted": true,
  "second_write_error": "EK-STATE-007",
  "reloaded_node": 20,
  "reloaded_history": [101],
  "published_transitions": 1
}
```

Los dos cálculos del motor se completaron antes de cualquier guardado. Aun así, la segunda confirmación falló: ese es el intervalo que protege la escritura condicional.

## La API independiente utiliza una generación del almacén

La API independiente tiene su propia `ConditionalSessionStoreInterface`, que trabaja con objetos `SessionSnapshot`. Su operación `saveIfUnchanged($expected, $candidate)` compara la instantánea esperada y su `writeVersion` opaca. Los almacenes incorporados de memoria y SQLite asignan una generación nueva a cada escritura confirmada, incluso si el contenido del estado es idéntico.

`ExecKernelSessionService` utiliza esa capacidad para crear y avanzar sesiones. En el adaptador SQLite, `BEGIN IMMEDIATE` protege la comparación y la escritura entre conexiones, y la confirmación llega después del commit. El alcance del adaptador en memoria es su propio proceso. Un almacén personalizado legado que solo admite guardar y volver a leer no obtiene semántica CAS por esa vía de compatibilidad.

| Valor | Significado | Dónde se utiliza |
|---|---|---|
| Hash del estado core | Identifica el valor exacto de estado que espera una operación o una escritura. | Precondición de versión del core y almacén condicional. |
| `writeVersion` de la API | Identifica una generación concreta confirmada por el almacén. | Contrato del almacén de la API; no es un campo HTTP público. |
| `graph_version` | Identifica la revisión del grafo con la que se interpreta la sesión. | [Identidad y versionado de grafos](https://docs.execkernel.org/es/state/graph-identity-versioning/). |
| HMAC de la sesión | Verifica la integridad del estado utilizando una clave secreta. | [Serialización e integridad del estado](https://docs.execkernel.org/es/state/serialization-integrity/). |

Utiliza cada valor para la decisión que le corresponde. Una revisión de grafo o una firma válida no demuestra que otra petición no haya avanzado la sesión.
