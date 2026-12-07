<img src="https://execkernel.org/favicon.svg" alt="ExecKernel logo" width="64" height="64">

# ExecKernel PHP SDK

**Run graphs inside a PHP application or drive sessions on an ExecKernel HTTP service.**

[Website](https://execkernel.org/) · [Documentation](https://docs.execkernel.org/) · [Interactive showcase](https://showcase.execkernel.org/) · [Español](README.es.md)

The SDK is included in the [ExecKernel Composer package](https://packagist.org/packages/execkernel/execkernel). Both clients implement the same session-oriented interface. The local client runs the engine in your process; the HTTP client talks to a separate service.

## Installation

Requirements: PHP 8.2 or later in the PHP 8 series and Composer.

```bash
composer require execkernel/execkernel
```

| Client | When to use it |
| --- | --- |
| `ExecKernelLocalClient` | Embed the engine and choose your graph loader and session store. |
| `ExecKernelHttpClient` | Call a running HTTP API; the service loads graphs and persists sessions. |

## Local execution

No HTTP server is required. From your project directory, save the [delivery graph](https://docs.execkernel.org/examples/getting-started/delivery-options.json) as `graphs/delivery-options.json`:

```bash
mkdir -p graphs
curl -fsSLo graphs/delivery-options.json https://docs.execkernel.org/examples/getting-started/delivery-options.json
```

Save the following as `local.php` next to `vendor/`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;

$client = new ExecKernelLocalClient(new ExecKernelLocalAdapter(
    (new ExecKernelFactory())->build(),
    new LocalGraphLoader(basePath: __DIR__ . '/graphs'),
    new InMemorySessionStore()
));

$state = $client->start('delivery-options', ['delivery_available' => false], 'en');

foreach ($state->payload->edges as $edge) {
    printf("%d: %s\n", $edge['id'], $edge['availability']);
}

$state = $client->navigate($state, 10);
echo $state->payload->title, PHP_EOL;
```

Run it:

```bash
php local.php
```

```text
10: available
20: blocked
Collection selected
```

The client returns a session state with a payload for your UI. The engine validates the edge chosen by your application. In this example, the in-memory store only lasts for the lifetime of the process. Use a persistent store to continue the session across requests.

## HTTP execution

Start the [HTTP API quick start](https://docs.execkernel.org/getting-started/http-api-quickstart/) with the same delivery graph and export the service URL and token as described there. The default PHP HTTP transport requires `allow_url_fopen`.

Save this as `remote.php`:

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

```bash
php remote.php
```

```text
How would you like to receive your order?
Home delivery selected
Resumed at node 3
```

The HTTP client needs no local graph loader or session store. Keep the token on the server. HTTP context must contain string keys and scalar values (strings, booleans and finite numbers).

## Integration details

- Save the session ID after starting a session. `navigate()` returns a new state; keep the returned value. Use `resume()` to retrieve confirmed state and `destroy()` to remove a session.
- Catch `ExecKernelException` and use its `code()` to distinguish failures. After an ambiguous network failure, resume the session before retrying a transition.
- Your application supplies trusted context, controls user access and performs business operations. The SDK is not an authorization layer.

## Documentation

[Local PHP quick start](https://docs.execkernel.org/getting-started/local-php-quickstart/) · [Persistent sessions](https://docs.execkernel.org/getting-started/persistent-sessions-quickstart/) · [Remote PHP quick start](https://docs.execkernel.org/getting-started/remote-php-quickstart/) · [PHP SDK reference](https://docs.execkernel.org/reference/php-sdk/)

Distributed with the Core package. See the [Core README](../../../README.md) for version policy and the [MIT license](../../../LICENSE).

[Issues](https://github.com/exec-kernel/execkernel/issues)
