---
title: "Peticiones concurrentes"
description: "Evita que dos peticiones se sobrescriban entre sí."
---

Imagina que un usuario del ejemplo de entrega de [Tu primer grafo](../getting-started/first-graph.md) tiene dos pestañas abiertas. Ambas leen la misma sesión, cada una realiza una elección distinta y las dos guardan. Sin protección, la segunda escritura sustituye silenciosamente a la primera.

La solución es una **escritura condicional**: guardar solo si el estado almacenado sigue siendo el que has leído. Para el almacenamiento en archivos, envuelve el almacén en `LockingSessionStore` y proporciona un bloqueo.

## Un bloqueo de archivo

La librería deja el bloqueo en manos de tu aplicación. Este ejemplo, gestionado por la aplicación y basado en `flock()`, funciona para procesos que cooperan en un único host. Guarda [RevisionsFileLock.php](https://docs.execkernel.org/examples/guides/RevisionsFileLock.php) junto a `vendor/`:

```php
<?php
declare(strict_types=1);

use ExecKernel\Domain\Session\SessionLockInterface;

/** Application example for cooperating PHP processes on one host. */
final class RevisionsFileLock implements SessionLockInterface
{
    /** @var array<string, resource> */
    private array $handles = [];

    public function __construct(private readonly string $directory)
    {
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the lock directory.');
        }
    }

    public function acquire(string $sessionId): bool
    {
        if (isset($this->handles[$sessionId])) {
            return false;
        }
        $path = $this->directory . '/' . hash('sha256', $sessionId) . '.lock';
        $handle = fopen($path, 'c');
        if ($handle === false) {
            return false;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }
        $this->handles[$sessionId] = $handle;
        return true;
    }

    public function release(string $sessionId): void
    {
        $handle = $this->handles[$sessionId] ?? null;
        if ($handle === null || !flock($handle, LOCK_UN)) {
            throw new RuntimeException('Lock release was not confirmed.');
        }
        fclose($handle);
        unset($this->handles[$sessionId]);
        // Keep the lock file: every writer must continue to lock the same inode.
    }
}
```

## Dos elecciones concurrentes

Guarda [competing-choices.php](https://docs.execkernel.org/examples/guides/competing-choices.php) en el mismo proyecto, con `graphs/delivery-options.json`. Simula dos peticiones que leen antes de que ninguna guarde.

![Dos peticiones leen la revisión H0; la primera guarda H1, la segunda se rechaza y vuelve a cargar H1.](https://docs.execkernel.org/docs-assets/guides/revisions-concurrency-es.svg)

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/RevisionsFileLock.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\SessionPersistenceConflictException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\SessionStore\FilesystemSessionStore;
use ExecKernel\SessionStore\LockingSessionStore;

$engine = (new ExecKernelFactory())->build();
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');
$store = new LockingSessionStore(
    new FilesystemSessionStore(__DIR__ . '/var/sessions'),
    new RevisionsFileLock(__DIR__ . '/var/locks'),
);

$id = 'order-' . bin2hex(random_bytes(8));
$store->createIfAbsent($id, $engine->start($graph, 'en', new Context(['delivery_available' => true]))->state);

// Two requests read the same state
$before = $store->load($id);
$hash = $store->getStateHash($before);

$a = $engine->choose($graph, $before, 10, 'en')->state;
$b = $engine->choose($graph, $before, 20, 'en')->state;

$store->saveWithExpectedHash($id, $a, $hash);

try {
    $store->saveWithExpectedHash($id, $b, $hash);
} catch (SessionPersistenceConflictException $e) {
    echo 'Conflict, stored node: ', $store->load($id)->currentNodeId, PHP_EOL;
}
```

```text
Conflict, stored node: 2
```

Ejecuta `php competing-choices.php`. Conserva el hash del estado que **has leído**, no el del nuevo estado. Si hay un conflicto, vuelve a cargarlo y deja que el usuario decida; no repitas automáticamente la elección antigua. Realiza las acciones irreversibles únicamente después de confirmar el guardado.

Todos los procesos deben escribir a través del mismo bloqueo. Este ejemplo no protege varios servidores; elige un almacenamiento o mecanismo de coordinación que proporcione una garantía compartida de escritura condicional. La API HTTP independiente tiene su propio contrato de persistencia basado en generaciones: después de un conflicto o una respuesta cuyo resultado se desconoce, recupera la sesión a través de la API en lugar de repetir una escritura. Si tu aplicación utiliza una sesión del motor y un registro de negocio, ambos no forman automáticamente una única transacción.
