---
title: "Almacenes de sesión y modos de persistencia"
description: "Elige un almacén para tu integración, confirma el guardado y recupera una sesión en una petición posterior."
---

Para continuar una sesión en otra petición, tu aplicación necesita conservar el `SessionState` que devuelve el motor y recuperarlo cuando la persona vuelva. Ese estado contiene la posición actual, el contexto, el historial y la referencia al grafo utilizado. Al integrar directamente el core, tu aplicación decide dónde guardarlo: una llamada a `start()` o `choose()` produce un resultado, pero el guardado se realiza por separado.

Un **almacén de sesiones** ofrece las operaciones de guardar, cargar y eliminar ese estado. La elección depende, sobre todo, de cuánto tiempo necesitas recuperarlo y de si utilizas el core dentro de tu proceso PHP o la API independiente.

## Elige según la duración que necesitas

| Integración y almacén | Qué conserva | Hasta cuándo puedes recuperarlo | Cuándo resulta útil |
| --- | --- | --- | --- |
| Core: `InMemorySessionStore` | Una representación del `SessionState` en la instancia del almacén. | Mientras esa instancia siga disponible. Una instancia nueva empieza vacía. | Ejecuciones que terminan dentro del mismo proceso y pruebas de la integración. |
| Core: `FilesystemSessionStore` | El estado serializado en un directorio. | Desde otra instancia o proceso que acceda al mismo directorio, mientras los archivos se conserven. | Aplicaciones PHP que necesitan recuperar sesiones y disponen de almacenamiento de archivos compartido por sus procesos. |
| API: `NullSessionStore` | Ninguna sesión. | `load()` siempre devuelve `null`. | Obtener una respuesta inicial cuando no se necesita continuar esa sesión mediante la API. |
| API: `InMemorySessionStore` | Un `SessionSnapshot` por sesión, en memoria. | Mientras viva esa instancia y no venza el TTL configurado. | Integraciones acotadas a una instancia y pruebas de la API. |
| API: `PdoSessionStore` | El snapshot en SQLite, con su generación de escritura. | Desde conexiones posteriores a la misma base, sujeto al TTL y a la eliminación de registros. | Sesiones de la API que deben sobrevivir entre peticiones o procesos. |

En PHP, el almacén en memoria del core pertenece a `ExecKernel\Infrastructure\SessionStore`; los de la API pertenecen a `ExecKernelApi\Infrastructure\Session`. Sus nombres parecidos no implican que reciban los mismos objetos.

La duración depende también del entorno. Un archivo guardado en un directorio que desaparece al recrear un contenedor desaparece con él. Para conservar sesiones, tu aplicación debe utilizar una ubicación persistente, accesible a sus procesos y fuera del directorio servido por la web. Compartir esa ubicación permite recuperar datos; la coordinación entre escritores se trata en [Concurrencia y revisiones de sesión](https://docs.execkernel.org/es/state/concurrency-revisions/).

## Guarda el estado que quieres poder retomar

Retomaremos el grafo de elección de aprendizaje presentado en [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). En el nodo `10`, la persona puede elegir una guía mediante la arista `101` o una práctica mediante la `102`; la práctica requiere `practiceEnabled: true`. Aquí nos interesa conservar esa pantalla de elección para recuperarla en otra petición.

Los siguientes fragmentos asumen que `$graph` contiene ese grafo y `$engine` es un motor construido con `ExecKernelFactory`. Elige un almacén al preparar tu aplicación:

```php
use ExecKernel\SessionStore\FilesystemSessionStore;

$store = new FilesystemSessionStore(__DIR__ . '/var/sessions');
$sessionId = 'learning-session';
```

El directorio es la ubicación que debes mantener entre peticiones. El identificador es la clave con la que recuperarás esta sesión; en una aplicación real, tu aplicación genera claves únicas y comprueba qué persona puede acceder a cada una.

Ahora crea el estado inicial y confirma su escritura antes de publicar los eventos asociados:

```php
use ExecKernel\Domain\Session\Context;

$started = $engine->start(
    $graph,
    'es',
    new Context(['practiceEnabled' => true]),
    sessionId: $sessionId,
    deferEvents: true,
);

try {
    $saved = $store->save($sessionId, $started->state);
    if (!$saved->persisted) {
        throw new RuntimeException('No se ha confirmado el guardado.');
    }
} catch (Throwable $error) {
    $started->eventBatch?->discard();
    throw $error;
}

$started->eventBatch?->publish();
$payload = $started->payload;
```

`save()` devuelve un `SessionPersistenceResult`. Su campo `persisted` indica si ese almacén ha confirmado la escritura. Una vez confirmada, tu aplicación puede presentar el payload como el estado que ha conservado. El lote diferido evita publicar los eventos de resultado antes de esa confirmación; su uso se desarrolla en [Eventos y listeners de runtime](https://docs.execkernel.org/es/extending/events-listeners/).

La confirmación tiene el alcance del almacén elegido. En memoria, confirma que esa instancia conserva el estado. En archivos, confirma la escritura y sustitución del archivo de destino. Por sí sola no establece una política de backup, una garantía frente a cualquier fallo del dispositivo ni una protección contra dos peticiones que sobrescriban sus avances.

## Recupera y vuelve a presentar la sesión

En una petición posterior, crea el almacén con el mismo directorio y carga el identificador:

```php
$store = new FilesystemSessionStore(__DIR__ . '/var/sessions');
$state = $store->load($sessionId);

if ($state === null) {
    throw new RuntimeException('La sesión no está disponible.');
}

$resumed = $engine->resume(
    $graph,
    $state,
    'es',
    sessionId: $sessionId,
);

$payload = $resumed->payload;
```

`load()` recupera el estado. `resume()` comprueba si puede utilizarse con el grafo proporcionado y produce el payload para mostrarlo de nuevo. Tu aplicación debe recuperar también la revisión de grafo que corresponde a la sesión y elegir el idioma de presentación: el estado no contiene la definición completa del grafo ni guarda por sí mismo el idioma.

En este ejemplo, reaparece el nodo `10`, con su contexto y las dos opciones. La lectura no añade visitas al historial. Si el almacén devuelve `null`, tu aplicación puede ofrecer empezar una sesión nueva; esa decisión debe ser explícita, porque la sesión anterior ya no está disponible en ese almacén. Si el estado existe pero ha caducado para el motor, la recuperación tiene otra respuesta, explicada en [Caducidad, historial y retención](https://docs.execkernel.org/es/state/expiration-history-retention/).

Para utilizar memoria, la configuración equivalente es:

```php
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;

$store = new InMemorySessionStore();
$store->save($sessionId, $started->state);

$sameInstance = $store->load($sessionId);                  // SessionState
$newInstance = (new InMemorySessionStore())->load($sessionId); // null
```

Esta diferencia explica por qué crear un almacén en memoria en cada petición no permite continuar la sesión de la petición anterior.

## Configura el almacén correspondiente a la API

La API independiente utiliza su propio contrato. Guarda un `SessionSnapshot`, que reúne el identificador, el `SessionState`, el idioma y una generación de escritura opcional. El servicio de la API utiliza esas piezas para coordinar sus operaciones. El contrato del core recibe, en cambio, el identificador y el estado como argumentos separados.

| Contrato | Guardado básico | Carga |
| --- | --- | --- |
| `ExecKernel\SessionStore\SessionStoreInterface` | `save(string $sessionId, SessionState $state): SessionPersistenceResult` | `SessionState` o `null`. |
| `ExecKernelApi\Application\Ports\SessionStoreInterface` | `save(SessionSnapshot $snapshot): void` | `SessionSnapshot` o `null`. |

En la API, un retorno `void` del puerto básico no confirma por sí solo el commit. El servicio distingue el modo sin estado, comprueba los resultados de persistencia y utiliza operaciones condicionales cuando el adaptador las ofrece. Los almacenes API en memoria y SQLite incorporan ese contrato condicional.

Para SQLite, `$pdo` debe ser una conexión a la base de la API con su esquema de sesiones ya preparado:

```php
use ExecKernelApi\Infrastructure\Session\PdoSessionStore;

$store = new PdoSessionStore($pdo, ttlSeconds: 3600);
```

Ese almacén se inyecta al construir la API. A pesar de su nombre, `PdoSessionStore` admite SQLite; rechaza otros drivers PDO. Su configuración y operaciones no se trasladan al almacén de archivos del core.

Con `NullSessionStore`, la API puede producir la respuesta de inicio, pero una operación posterior por identificador no encontrará esa sesión. El modo sin estado resulta útil cuando esa respuesta inicial basta; una interacción de varias peticiones necesita conservar el snapshot.

## Añade capacidades sin cambiar la duración por accidente

El core permite envolver un almacén. `SignedSessionStore` añade la comprobación de un sello de integridad; `LockingSessionStore` puede coordinar escrituras condicionales con un bloqueo aportado por tu aplicación; `TimeoutAwareSessionStore` controla el presupuesto temporal de las operaciones. Estas capacidades se añaden al almacenamiento interior. Envolver un almacén en memoria no hace que sobreviva al proceso.

Para proteger el contenido, continúa con [Serialización e integridad del estado](https://docs.execkernel.org/es/state/serialization-integrity/). Para aceptar un avance sólo si nadie ha cambiado la sesión leída, utiliza el procedimiento de [Concurrencia y revisiones](https://docs.execkernel.org/es/state/concurrency-revisions/).

### Ejemplo completo

[stores-session.php](https://docs.execkernel.org/examples/state/stores-session.php) compara memoria y archivos con el mismo estado y vuelve a presentar la sesión recuperada. Utiliza el [grafo learning-path.json](https://docs.execkernel.org/examples/graphs/learning-path.json). Coloca ambos archivos en la raíz de tu proyecto, junto a `vendor/`; el programa carga `vendor/autoload.php` desde esa raíz. El directorio de sesiones se puede pasar como primer argumento.

El resultado muestra nodo `10` al cargar desde la misma instancia en memoria y desde una nueva instancia de archivos, `null` desde una nueva instancia en memoria, igualdad del estado recuperado y opciones `101` y `102` al reanudar.
