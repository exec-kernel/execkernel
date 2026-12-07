---
title: "Extending payloads and outputs"
description: "Add your own data to what the engine returns and define new kinds of final result."
---

In the [delivery example](../getting-started/first-graph.md), suppose the interface should display how many options it can offer and the collection screen should display an illustrative pickup code with a copy button. The first is an **output hook**; the second a **terminal output type**. In both cases ExecKernel carries the data and your frontend draws it.

If the text never changes, you need neither: put it in the node's metadata or `extras`.

## Both in one plugin

Save [delivery-outputs.php](https://docs.execkernel.org/examples/extending/delivery-outputs.php) beside `vendor/`, using `graphs/delivery-options.json`. This example registers a hook for node payloads and a validator for a new terminal output type.

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\PayloadOutputHookInterface;
use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;

final class OpenOptionsHook implements PayloadOutputHookInterface
{
    public function apply(Graph $graph, SessionState $state, string $lang, array $payload): array
    {
        if ($graph->graphCode !== 'delivery-options' || $payload['type'] !== 'node') {
            return $payload;
        }

        $open = array_filter($payload['edges'], fn (array $edge): bool => $edge['enabled'] === true);
        if (array_key_exists('openOptions', $payload['extras'] ?? [])) {
            throw new LogicException('openOptions is already defined.');
        }
        $payload['extras']['openOptions'] = count($open);

        return $payload;
    }
}

final class ShopOutputs implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addOutputHook(OpenOptionsHook::class);
        $registry->addTerminalOutputType(
            'pickup-code',
            static fn (array $output): bool =>
                is_string($output['content'] ?? null)
                && preg_match('/\A[A-Z0-9-]{4,16}\z/D', $output['content']) === 1
                && is_string($output['label'] ?? null)
                && trim($output['label']) !== ''
                && ($output['url'] ?? null) === null
                && ($output['open_behavior'] ?? null) === null,
        );
    }

    public function boot(): void
    {
    }
}

$plugins = new PluginRegistry(engineVersion: '{{CORE_VERSION}}', compatibilityMode: CompatibilityMode::STRICT);
$plugins->registerPlugin(new ShopOutputs(), [
    'name' => 'shop-outputs',
    'version' => '1.0.0',
    'requires' => ['execkernel' => '{{CORE_VERSION}}'],
    'provides' => ['outputs' => [OpenOptionsHook::class], 'terminal_outputs' => ['pickup-code']],
]);

$definition = json_decode(
    file_get_contents(__DIR__ . '/graphs/delivery-options.json'),
    true, 512, JSON_THROW_ON_ERROR,
);
$definition['outputs'][0] = [
    'node_id' => 2,
    'type' => 'pickup-code',
    'lang' => 'en',
    'content' => 'PICK-4821',
    'label' => 'Copy code',
];

$graph = (new ArrayGraphLoader(
    $definition, pluginRegistry: $plugins, engineVersion: '{{CORE_VERSION}}',
))->load('delivery-options');
$engine = (new ExecKernelFactory())->build(pluginRegistry: $plugins);

$start = $engine->start($graph, 'en', new Context(['delivery_available' => false]));
echo 'open options: ', $start->payload['extras']['openOptions'], PHP_EOL;

$done = $engine->choose($graph, $start->state, 10, 'en');
$output = $done->payload['outputs'][0];
echo $output['type'], ' ', $output['content'], PHP_EOL;
```

Run `php delivery-outputs.php`. The output is:

```text
open options: 1
pickup-code PICK-4821
```

Note the two manifest keys, which are easy to confuse: `outputs` lists **hook classes**, `terminal_outputs` lists **type names**.

## What a hook may change

Hooks run in order after the payload is built; each receives the previous result. Add data under your own key in `extras`, avoiding collisions with other hooks. In this example `openOptions` counts enabled options, including pending ones; it does not claim that every offered edge has passed its final evaluation. The engine checks the result: `type` and `node_id` must still match, edges cannot be invented or rewired, edge availability is restored to the engine's own calculation, and the payload must still be plain data within its size limit. A hook changes what is shown, never the session.

## What a terminal type is

The validator returns `true` to accept an output. It is checked when the graph loads: an unregistered type or a registered type with invalid content is rejected. The static code in this example is only presentation data, not a credential or a real pickup authorization. A type does not add new fields: you work with `type`, `content`, `label`, `url`, `open_behavior` and `lang`.

In the frontend, handle your type explicitly and insert values with `textContent`. Here `payload` is the accepted terminal payload and the page has an element with ID `results`.

```js
for (const output of payload.outputs ?? []) {
  if (output.type !== 'pickup-code') continue;
  const button = document.createElement('button');
  button.textContent = `${output.label}: ${output.content}`;
  button.onclick = async () => {
    try {
      await navigator.clipboard.writeText(output.content);
    } catch {
      button.textContent = 'Copy manually: ' + output.content;
    }
  };
  document.getElementById('results').append(button);
}
```

Clipboard access requires an appropriate browser security context and permission; handle failure in your interface. A hook or output type is not a transition rule, a side-effect handler or a substitute for application authorization. See the [extension contracts](https://docs.execkernel.org/reference/plugin-extension-contracts/) for validation and registration details.
