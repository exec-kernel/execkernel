---
title: "Rules as plugins"
description: "Write a reusable condition in PHP and register it with a plugin."
---

Suppose your shop wants another condition for the [delivery graph](../getting-started/first-graph.md): home delivery only if the order has no more than a given number of items. You will write it as a class, package it in a plugin and use it from the graph.

This is different from [`custom_rule`](../guides/custom-rules.md), which runs a source string through a sandbox driver. A rule plugin is a normal PHP class, with your own parameters and rejection reasons, running in your process without the custom-rule sandbox or handler-specific circuit. The general evaluation and operation budgets still apply when configured.

## One script, start to finish

Save [max-items-rule.php](https://docs.execkernel.org/examples/extending/max-items-rule.php) beside `vendor/`, with the delivery graph under `graphs/`. This example replaces the original delivery condition to isolate the new rule. In a real checkout you could keep both conditions.

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Engine\Rules\RuleInterface;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Exception\InvalidRuleFormatException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;

final class MaxItemsRule implements RuleInterface
{
    public function getType(): string
    {
        return 'app_max_items';
    }

    public function evaluate(
        array $params,
        Edge $edge,
        SessionState $state,
        ?DateTimeImmutable $now = null,
    ): ConditionEvaluationResult {
        $max = $params['max'] ?? null;
        if (!is_int($max) || $max < 1) {
            throw new InvalidRuleFormatException('max must be a positive integer.', [
                'rule' => $this->getType(),
                'parameter' => 'max',
            ]);
        }

        $items = $state->context->get('items');
        if (!is_int($items) || $items < 1) {
            return ConditionEvaluationResult::blocked(
                $this->getType(), 'items_invalid',
            );
        }

        if ($items <= $max) {
            return ConditionEvaluationResult::allowed();
        }

        return ConditionEvaluationResult::blocked(
            $this->getType(), 'too_many_items', ['max' => $max],
        );
    }
}

final class DeliveryPlugin implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addRule(MaxItemsRule::class);
    }

    public function boot(): void
    {
    }
}

$plugins = new PluginRegistry(engineVersion: '{{CORE_VERSION}}', compatibilityMode: CompatibilityMode::STRICT);
$plugins->registerPlugin(new DeliveryPlugin(), [
    'name' => 'delivery-rules',
    'version' => '1.0.0',
    'requires' => ['execkernel' => '{{CORE_VERSION}}'],
    'provides' => ['rules' => [MaxItemsRule::class]],
]);

$definition = json_decode(
    file_get_contents(__DIR__ . '/graphs/delivery-options.json'),
    true, 512, JSON_THROW_ON_ERROR,
);
$definition['conditions'] = [[
    'edge_id' => 20,
    'rule' => 'app_max_items',
    'params' => ['max' => 5],
]];

$graph = (new ArrayGraphLoader(
    $definition, pluginRegistry: $plugins, engineVersion: '{{CORE_VERSION}}',
))->load('delivery-options');
$engine = (new ExecKernelFactory())->build(pluginRegistry: $plugins);

foreach ([3, 8] as $items) {
    $start = $engine->start($graph, 'en', new Context(['items' => $items]));
    try {
        $result = $engine->choose($graph, $start->state, 20, 'en');
        echo $items, ': ', $result->payload['title'], PHP_EOL;
    } catch (ForbiddenEdgeException $e) {
        echo $items, ': ', $e->reason, PHP_EOL;
    }
}
```

Run `php max-items-rule.php`. The output is:

```text
3: Home delivery selected
8: too_many_items
```

## What to notice

**Parameters configure, context informs.** `max` is written in the graph; `items` arrives with the session. Validate both: a form value such as `"3"` is a string until your application converts it. The rule also rejects missing, noninteger or nonpositive item counts, and treats an invalid `max` parameter as a configuration error.

**Blocked is a normal answer.** Return `blocked()` with a reason your interface can translate. Throw for a technical failure or misconfiguration, rather than disguising it as a business rejection. The rule decides; it does not reserve stock or change anything.

**Previews defer external rules.** Before the choice, the option shows as `pending` when the other checks pass. An earlier condition or navigation check can prevent the rule from running. The class is evaluated when someone chooses.

**Register before you build.** Building an engine or loading through the registry **seals** it. The same registry goes to the loader and to the factory.

If your rule needs a service, pass a factory: `$registry->addRule(MaxItemsRule::class, fn () => new MaxItemsRule())`. For the manifest fields and registration checks, see [plugins](plugins.md).
