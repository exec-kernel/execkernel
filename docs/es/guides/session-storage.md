---
title: "Almacenar sesiones"
description: "Elige un almacén, establece reglas de caducidad y protege el estado guardado."
---

El motor calcula estados, pero no conserva las sesiones guardadas entre llamadas. Si un usuario va a volver más tarde, tu aplicación tiene que guardar el estado y cargarlo de nuevo. El [inicio rápido con sesiones persistentes](../getting-started/persistent-sessions-quickstart.md) lo hacía mediante un cliente; aquí veremos las opciones disponibles.

## Elegir un almacén

| Almacén | Conserva las sesiones | Adecuado para |
| --- | --- | --- |
| `InMemorySessionStore` | Mientras exista el objeto | Pruebas y ejecuciones en un único proceso |
| `FilesystemSessionStore` | En un directorio | Aplicaciones PHP que comparten un disco |

También puedes implementar por tu cuenta la interfaz `SessionStoreInterface` de Core. Un almacén de archivos no protege por sí solo contra escrituras concurrentes; consulta [Peticiones concurrentes](concurrency.md). La API HTTP tiene sus propios almacenes con un contrato diferente (SQLite por defecto), por lo que ambos no son intercambiables.

## Caducidad y eliminación

Son dos cosas distintas. El **motor** puede negarse a continuar una sesión antigua, mientras que el **almacén** decide cuándo desaparecen los datos. Por defecto, el motor no tiene ninguna política de caducidad de sesiones. El despliegue de la API tiene un TTL de almacenamiento independiente (24 horas por defecto). Utilizando la definición de entrega de [Tu primer grafo](../getting-started/first-graph.md), guarda [session-expiry.php](https://docs.execkernel.org/examples/guides/session-expiry.php) junto a `vendor/` para ver la diferencia:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionExpirationPolicy;
use ExecKernel\Exception\SessionExpiredException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\SessionStore\FilesystemSessionStore;

$engine = (new ExecKernelFactory())->build(
    sessionExpirationPolicy: new SessionExpirationPolicy(ttl: 3600, idleTtl: 900),
);
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');
$store = new FilesystemSessionStore(__DIR__ . '/var/sessions');

$start = 1700000000;
$state = $engine->start($graph, 'en', new Context([]), timestamp: $start)->state;
$id = 'expiry-' . bin2hex(random_bytes(8));
$store->save($id, $state);

try {
    $engine->resume($graph, $store->load($id), 'en', timestamp: $start + 900);
} catch (SessionExpiredException $e) {
    echo get_class($e), PHP_EOL;
}

echo $store->load($id) === null ? 'deleted' : 'still stored', PHP_EOL;
$store->delete($id);
```

```text
ExecKernel\Exception\SessionExpiredException
still stored
```

`ttl` cuenta desde el inicio e `idleTtl` desde la última actividad; consultar una sesión no la renueva. Limpiar los datos antiguos es responsabilidad de tu aplicación.

## Historial

El historial crece con cada elección y las reglas dependen de él, así que por defecto se conserva íntegramente. Si prefieres un límite estricto, pasa `historyOverflowPolicy: HistoryOverflowPolicy::REJECT` al factory (256 entradas por lista del historial). Esto rechaza la operación en lugar de eliminar aristas o nodos anteriores. Nunca recortes el historial para volver a hacer disponible una arista ya recorrida.

## Manipulación del estado

Si alguien pudiera editar el estado almacenado, envuelve el almacén en `SignedSessionStore` con `HmacSessionIntegrity`. Una sesión modificada no podrá cargarse y provocará `SessionIntegrityException`. Necesitarás también almacenamiento persistente para las firmas (el almacén de firmas incluido funciona en memoria). Firmar no es cifrar. El envoltorio del almacén necesita también un almacén de firmas con la misma vida útil que los datos de sesión; la implementación en memoria no es adecuada para firmas persistentes entre peticiones. Mantén la clave de firma fuera del grafo y del estado.

A continuación: [peticiones concurrentes](concurrency.md).
