---
title: "Securing your integration"
description: "Restrict what enters a session, keep secrets out of graphs and choose how custom code runs."
---

Using the [delivery graph](../getting-started/first-graph.md), we will restrict the choices and context accepted by an integration, then look at credentials and execution boundaries.

Start with the boundary that matters most: **the engine does not know who your user is.** It evaluates a graph against the state you give it. Your application decides who may open a session, which graph they get and which facts about them are true. Allowing a context key called `delivery_available` says nothing about whether the caller is entitled to set it.

## Restrict the session

A `FlowSecurityPolicy` adds restrictions that the engine enforces on every operation. Here only one context key is accepted, and home delivery (edge `20`) is switched off for this integration. Save [delivery-security.php](https://docs.execkernel.org/examples/production/delivery-security.php) beside `vendor/` and keep `graphs/delivery-options.json`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Security\FlowSecurityPolicy;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\ContextValidationPolicy;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

$engine = (new ExecKernelFactory())->build(
    securityPolicy: new FlowSecurityPolicy(
        forbiddenEdges: [20],
        maxDepth: 20,
        maxSessionStateSize: 8192,
        contextPolicy: new ContextValidationPolicy(keyWhitelist: ['delivery_available']),
    ),
);
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');

$start = $engine->start($graph, 'en', new Context(['delivery_available' => true]));
foreach ($start->payload['edges'] as $edge) {
    echo $edge['id'], ' ', $edge['availability'], PHP_EOL;
}

try {
    $engine->start($graph, 'en', new Context(['unexpected_key' => 'example']));
} catch (ExecKernelException $e) {
    echo $e->ekCode, PHP_EOL;
}
```

Run `php delivery-security.php`. The output is:

```text
10 available
20 blocked
EK-SEC-CTX-001
```

Without a policy none of these extra restrictions apply; normal graph and context validation still does.

| Setting | What it restricts |
| --- | --- |
| `allowedLangs` | Requested languages, in addition to the graph's own list |
| `forbiddenEdges` | A fixed list of edges. It is not a per-user lookup |
| `maxDepth` | Maximum accepted transitions in a session; does not trim history |
| `maxSessionStateSize` | Size in bytes of the serialized state |
| `transitionRateLimit` | Minimum spacing between transitions: `TransitionRateLimit(5, 60)` means at least 12 seconds apart |
| `contextPolicy` | Allowed keys, key pattern, arrays and depth |

If somebody could modify stored sessions, sign them as described in [storing sessions](../guides/session-storage.md).

## Keep secrets out of graphs and context

Graphs get exported and context gets logged, queued and sent to webhooks, so neither is a place for credentials. Resolve them in your application with a credential provider. Save [resolve-signing-key.php](https://docs.execkernel.org/examples/production/resolve-signing-key.php) beside `vendor/`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Infrastructure\Security\EnvCredentialProvider;
use ExecKernel\Infrastructure\Security\HmacSessionIntegrity;

$credentials = new EnvCredentialProvider();
$integrity = new HmacSessionIntegrity($credentials->get('APP_SESSION_SIGNING_KEY'));

echo get_class($integrity), PHP_EOL;
```

Set `APP_SESSION_SIGNING_KEY` to an application-managed secret before running `php resolve-signing-key.php`. For example, use a securely generated random signing key from your secret manager. `APP_SESSION_SIGNING_KEY` is a name chosen by the application. If it is missing or empty, `get()` throws `CredentialNotFoundException`. The provider only returns the string: passing it to the right component, and not logging it, is up to you. There is a single signing key, with no automatic fallback to an older one after rotation.

One thing that is easy to miss: the `secret` of a webhook subscription is a **literal value**. ExecKernel does not expand environment references, so a graph that contains it is itself secret. To avoid that, wrap your dispatcher and add the secret just before sending, choosing it from a list of approved destination URLs. The [complete adapter](https://docs.execkernel.org/examples/production/security-webhook-signing.php) supplies an approved destination-to-credential mapping. Set `APP_WEBHOOK_SECRET` from your application configuration and run the example; its local inspection transport checks the signature without sending an HTTP request. This is application code, not a built-in secret-reference resolver.

## Escape what you display

A `PayloadSanitizerInterface` implementation, passed as `payloadSanitizer`, can transform titles, subtitles, descriptions and edge labels. The default changes nothing. It does **not** see terminal outputs, node extras, context, logs or exports, so treat it as one presentation hook and not as a redaction policy.

Escape or validate the actual output for its destination. For a concrete sanitizer and security-policy example using a separate document review graph, see [security-policy.php](https://docs.execkernel.org/examples/production/security-policy.php) (requires the same signing-key environment variable). Signing does not encrypt data or guarantee atomic persistence of state and seal.

## Choose how custom code runs

Only relevant if you use [custom rules](../guides/custom-rules.md). The driver decides where the handler's PHP runs:

| Driver | Runs in | When the time limit is exceeded |
| --- | --- | --- |
| `FiberTimeoutDriver` | Your PHP process | Detected after the code returns; it cannot interrupt it |
| `PHPDisabledFunctionsDriver` | A supervised PHP subprocess with restricted functions, memory and filesystem settings | The parent can terminate the child |
| `DockerIsolatedDriver` | The command or callable supplied by your application | A supervised command or a post-return callable check; the class alone does not provide isolation |

The token checks in the built-in drivers narrow what a handler may contain, but they are not a guarantee against hostile code. Only register code you trust.

The engine has separate optional elapsed-time budgets, disabled by default. A driver timeout is not the same as an engine budget; process startup is included in measured rule duration. Configure limits for your environment as explained in [Limits and circuit breakers](../guides/limits.md). For a real comparison of a trusted handler under the Fiber and PHP subprocess drivers, download [sandbox-engine.php](https://docs.execkernel.org/examples/production/sandbox-engine.php) and run it with `fiber` or `php` as its argument.

For exact configuration options, see [Configuration, defaults and limits](https://docs.execkernel.org/reference/configuration-defaults-limits/).
