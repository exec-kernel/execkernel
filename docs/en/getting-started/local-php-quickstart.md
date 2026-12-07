---
title: "Local PHP quick start"
description: "Run a graph inside your PHP application, show its choices and apply one of them."
---

Using the delivery example from [Your first graph](first-graph.md), let's run a session inside a normal PHP script. The engine lives in the same process as your code, so there is no server to deploy and nothing to configure beyond Composer. By the end you will have started a session, listed the choices a customer would see, selected one and read the result.

Before you begin, [install the PHP package](installation.md) and save the graph from [Your first graph](first-graph.md) as `graphs/delivery-options.json`.

## How the pieces fit

To run a graph, the local client needs three collaborators. The **engine** evaluates the rules and decides whether a transition is allowed. The **loader** finds a graph by name, in this case in your `graphs/` folder. The **session store** remembers where each execution is. We will use an in-memory store here because it needs no setup, although it forgets everything when the script ends.

## Write the script

Save the following as `quickstart.php`, next to your `vendor/` folder, or [download the script](https://docs.execkernel.org/examples/getting-started/quickstart.php).

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\Exceptions\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;

$client = new ExecKernelLocalClient(new ExecKernelLocalAdapter(
    (new ExecKernelFactory())->build(),
    new LocalGraphLoader(basePath: __DIR__ . '/graphs'),
    new InMemorySessionStore()
));

$state = $client->start('delivery-options', ['delivery_available' => false], 'en');

echo $state->payload->title, PHP_EOL;
foreach ($state->payload->edges as $edge) {
    printf("  [%d] %s%s\n", $edge['id'], $edge['labels'][0]['text'], $edge['enabled'] ? '' : ' (blocked)');
}

try {
    $state = $client->navigate($state, 10);
} catch (ExecKernelException $error) {
    fwrite(STDERR, $error->code() . PHP_EOL);
    exit(1);
}

echo PHP_EOL, $state->payload->title, PHP_EOL;
echo $state->payload->outputs[0]['content'], PHP_EOL;
```

The call to `start()` creates a session at the first node. Its second argument is the **context**: the facts your application knows about this execution. We pass `delivery_available => false` to represent an address the store does not serve. In a real checkout, your backend would calculate this value.

The returned state carries a **payload** with everything you need to draw the current step: a title and a list of edges, each with its label and whether it is enabled. Calling `navigate()` with an edge ID asks the engine to take that path. It returns a new state, which is why the script assigns the result back to `$state`.

## Run it

```bash
php quickstart.php
```

You should see the question with both options, followed by the result of choosing collection:

```text
How would you like to receive your order?
  [10] Collect from store
  [20] Home delivery (blocked)

Collection selected
Bring your order number when you collect your order.
```

Home delivery is still listed, so your interface can show it as unavailable instead of hiding it. The final message comes from the graph.

![Illustrative application view before and after the collection choice. Home delivery is disabled; the terminal view displays the collection result.](https://docs.execkernel.org/docs-assets/getting-started/local-result-en.svg)

Recording the order or arranging the collection is still your application's job.

## When a choice is not allowed

Disabling a button helps your users, but it is not what protects the process: the engine checks every request. Change the script to navigate edge `20` while delivery is unavailable. The catch block prints:

```text
EK-SEC-NAV-002
```

The SDK maps this rejection to `ExecKernelExecutionException`. Catch the SDK's base `ExecKernelException` and use the EK code to decide what your application displays.

Now set `delivery_available` to `true` in the call to `start()` and run the script again with edge `20`. This time it reaches the home delivery result.

## Next step

A real application usually starts a session in one request and continues it in another. [Persistent sessions](persistent-sessions-quickstart.md) shows how to keep them.
