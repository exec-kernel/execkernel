---
title: "Storing sessions"
description: "Choose a store, set expiry rules and protect saved state."
---

The engine calculates states but does not retain your saved sessions between calls. If a user is going to come back later, your application has to save the state and load it again. The [persistent sessions quick start](../getting-started/persistent-sessions-quickstart.md) did this through a client; here you will see the choices behind it.

## Pick a store

| Store | Keeps sessions | Good for |
| --- | --- | --- |
| `InMemorySessionStore` | While the object lives | Tests and single-process runs |
| `FilesystemSessionStore` | In a directory | PHP applications sharing a disk |

You can also implement the Core `SessionStoreInterface` yourself. A filesystem store does not by itself protect competing writes; see [Concurrent requests](concurrency.md). The HTTP API has its own stores with a different contract (SQLite by default), so the two are not interchangeable.

## Expiry and deletion

These are two different things. The **engine** can refuse to continue an old session, while the **store** decides when data disappears. By default the engine has no session expiry policy. The API deployment has a separate store TTL (24 hours by default). Using the delivery definition from [Your first graph](../getting-started/first-graph.md), save [session-expiry.php](https://docs.execkernel.org/examples/guides/session-expiry.php) beside `vendor/` to see the difference:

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

`ttl` counts from the start and `idleTtl` from the last activity; looking at a session does not renew it. Cleaning up old data is your job.

## History

History grows with every choice and the rules depend on it, so it is preserved in full by default. If you prefer a hard cap, pass `historyOverflowPolicy: HistoryOverflowPolicy::REJECT` to the factory (256 entries per history list). This rejects the operation instead of removing earlier edges or nodes. Never trim history to make a previously used edge available.

## Tampering

If someone could edit stored state, wrap the store in `SignedSessionStore` with `HmacSessionIntegrity`. A changed session then fails to load with `SessionIntegrityException`. You will need persistent storage for the signatures too (the built-in signature store is in memory). Signing is not encryption. A store wrapper also needs a signature store with the same lifetime as the session data; the in-memory implementation is not suitable for durable seals across requests. Keep the signing key outside the graph and state.

Next: [concurrent requests](concurrency.md).
