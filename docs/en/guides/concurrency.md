---
title: "Concurrent requests"
description: "Stop two requests from overwriting each other."
---

Picture a user of the delivery example from [Your first graph](../getting-started/first-graph.md) with two tabs open. Both read the same session, each makes a different choice, and both save. Without protection, the second write silently replaces the first.

The fix is a **conditional write**: save only if the stored state is still the one you read. For file storage, wrap the store in `LockingSessionStore` and give it a lock.

## A file lock

The library leaves the lock to your application. This application-owned example, based on `flock()`, works for cooperating processes on a single host. Save [RevisionsFileLock.php](https://docs.execkernel.org/examples/guides/RevisionsFileLock.php) beside `vendor/`:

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

## Two competing choices

Save [competing-choices.php](https://docs.execkernel.org/examples/guides/competing-choices.php) in the same project, with `graphs/delivery-options.json`. It simulates two requests reading before either saves.

![Two requests read revision H0; the first saves H1, the second is rejected and reloads H1.](https://docs.execkernel.org/docs-assets/guides/revisions-concurrency-en.svg)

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

Run `php competing-choices.php`. Keep the hash of the state you **read**, not of the new one. On conflict, reload and let the user decide; do not replay the old choice automatically. And only perform irreversible actions after the save is confirmed.

Every process must write through the same lock. This example does not protect several servers; choose storage or coordination that provides a shared conditional-write guarantee. The standalone HTTP API has its own generation-based persistence contract: after a conflict or unknown response, recover the session through the API rather than replaying a write. If your application uses both an engine session and a business record, they are not automatically one transaction.
