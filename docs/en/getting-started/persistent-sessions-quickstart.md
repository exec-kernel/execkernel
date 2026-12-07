---
title: "Persistent sessions quick start"
description: "Start a session in one PHP process and continue it in another."
---

In a web application, a session usually starts in one request and continues in another. The in-memory store cannot do that, because it disappears with the process. In this quick start you will switch to `FilesystemSessionStore` and prove it works by using two separate scripts.

We'll continue with the delivery graph from the [local PHP quick start](local-php-quickstart.md). Keep `graphs/delivery-options.json` and `vendor/` in the same project; you do not need to keep the previous session.

## Share the client setup

Both scripts need the same client, so put it in [`client.php`](https://docs.execkernel.org/examples/getting-started/client.php). The only change from the local example is the store, which now writes to a directory:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\SessionStore\FilesystemSessionStore;

$client = new ExecKernelLocalClient(new ExecKernelLocalAdapter(
    (new ExecKernelFactory())->build(),
    new LocalGraphLoader(basePath: __DIR__ . '/graphs'),
    new FilesystemSessionStore(__DIR__ . '/var/sessions')
));

return $client;
```

## Start a session

Save the following as [`start.php`](https://docs.execkernel.org/examples/getting-started/start.php). It creates the session and prints its identifier. That identifier is all you need to find the execution again.

```php
<?php
declare(strict_types=1);

$client = require __DIR__ . '/client.php';

$state = $client->start('delivery-options', ['delivery_available' => true], 'en');
echo $state->sessionId, PHP_EOL;
```

## Continue it

Save this as [`continue.php`](https://docs.execkernel.org/examples/getting-started/continue.php). It receives the identifier, resumes the session where it was and takes the home delivery edge. Resuming only rebuilds the current step; it does not move.

```php
<?php
declare(strict_types=1);

$client = require __DIR__ . '/client.php';

$state = $client->resume($argv[1], 'en');
echo 'Node ', $state->nodeId, ': ', $state->payload->title, PHP_EOL;

$state = $client->navigate($state, 20);
echo 'Node ', $state->nodeId, ': ', $state->payload->title, PHP_EOL;
```

## Run both

```bash
SESSION_ID=$(php start.php)
php continue.php "$SESSION_ID"
```

```text
Node 1: How would you like to receive your order?
Node 3: Home delivery selected
```

The second process picked up exactly where the first one stopped.

## In your application

Save the session ID next to the order or user it belongs to, and check that ownership before resuming: knowing an ID should not be enough. Keep the sessions directory outside your public web root. File storage works across processes that can access the same directory. Coordinate competing writes when integrating it into a concurrent application.

Next, you can [run the engine as a service](https://docs.execkernel.org/getting-started/http-api-quickstart/).
