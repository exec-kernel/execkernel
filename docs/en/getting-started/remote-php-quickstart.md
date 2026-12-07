---
title: "Remote PHP quick start"
description: "Call a running ExecKernel API from PHP."
---

If the engine runs as a service, your PHP application does not need the graph or a session store. The remote client sends the requests and turns the responses into the same kind of objects you get locally.

We'll use the delivery graph from [Your first graph](first-graph.md) through the service started in the [HTTP API quick start](https://docs.execkernel.org/getting-started/http-api-quickstart/). Install the [PHP package](installation.md) and enable `allow_url_fopen` for the default stream transport. Keep the service running and use the `EXECKERNEL_BASE_URL` and `EXECKERNEL_API_TOKEN` variables exported there.

## Write the script

Save this as [`remote.php`](https://docs.execkernel.org/examples/getting-started/remote.php), next to `vendor/`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Client\ExecKernelHttpClient;
use ExecKernel\Config\Config;
use ExecKernel\Exceptions\ExecKernelException;

$client = new ExecKernelHttpClient(new Config(
    baseUrl: getenv('EXECKERNEL_BASE_URL'),
    authToken: getenv('EXECKERNEL_API_TOKEN'),
));

try {
    $state = $client->start('delivery-options', ['delivery_available' => true], 'en');
    echo $state->payload->title, PHP_EOL;

    $state = $client->navigate($state, 20);
    echo $state->payload->title, PHP_EOL;

    $resumed = $client->resume($state->sessionId, 'en');
    echo 'Resumed at node ', $resumed->nodeId, PHP_EOL;
} catch (ExecKernelException $error) {
    fwrite(STDERR, $error->code() . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
```

The client is configured once and then used much like the local one. It starts a session with delivery available, picks edge `20` and finally resumes the session by its ID, as a later request would.

## Run it

```bash
php remote.php
```

```text
How would you like to receive your order?
Home delivery selected
Resumed at node 3
```

## Handling failures

SDK errors extend `ExecKernelException`, whose `code()` identifies the problem. Network failures need some care: if the connection drops after you send a choice, the service may already have applied it. If you know the session ID, resume it and look at its confirmed position before sending anything again. Keep the ID as soon as the start request succeeds in your application.
