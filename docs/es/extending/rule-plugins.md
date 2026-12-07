---
title: "Reglas como plugins"
description: "Escribe una condición reutilizable en PHP y regístrala mediante un plugin."
---

Supongamos que tu tienda quiere otra condición para el [grafo de entrega](../getting-started/first-graph.md): entrega a domicilio solo si el pedido no supera un número determinado de artículos. La escribirás como una clase, la empaquetarás en un plugin y la utilizarás desde el grafo.

Esto es distinto de [`custom_rule`](../guides/custom-rules.md), que ejecuta una cadena de código fuente mediante un controlador de sandbox. Una regla de plugin es una clase PHP normal, con tus propios parámetros y motivos de rechazo, que se ejecuta en tu proceso sin el sandbox de las reglas personalizadas ni su circuito específico por handler. Los límites generales de evaluación y operación siguen aplicándose cuando están configurados.

## Un script de principio a fin

Guarda [max-items-rule.php](https://docs.execkernel.org/examples/extending/max-items-rule.php) junto a `vendor/`, con el grafo de entrega en `graphs/`. Este ejemplo sustituye la condición de entrega original para aislar la nueva regla. En un proceso de compra real podrías mantener ambas condiciones.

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

Ejecuta `php max-items-rule.php`. La salida es:

```text
3: Home delivery selected
8: too_many_items
```

## En qué debes fijarte

**Los parámetros configuran, el contexto informa.** `max` se escribe en el grafo; `items` llega con la sesión. Valida ambos: un valor de formulario como `"3"` es una cadena hasta que tu aplicación lo convierte. La regla también rechaza cantidades de artículos ausentes, no enteras o no positivas y trata un parámetro `max` inválido como un error de configuración.

**Un bloqueo es una respuesta normal.** Devuelve `blocked()` con un motivo que tu interfaz pueda traducir. Lanza una excepción ante un fallo técnico o una configuración incorrecta, en lugar de presentarlos como un rechazo de negocio. La regla decide; no reserva existencias ni modifica nada.

**Las consultas previas aplazan las reglas externas.** Antes de la elección, la opción aparece como `pending` cuando se superan las demás comprobaciones. Una condición anterior o una comprobación de navegación puede impedir que se ejecute la regla. La clase se evalúa cuando alguien elige.

**Registra antes de construir.** Construir un motor o cargar mediante el registro lo **sella**. El mismo registro se proporciona al cargador y al factory.

Si tu regla necesita un servicio, pasa un factory: `$registry->addRule(MaxItemsRule::class, fn () => new MaxItemsRule())`. Para conocer los campos del manifiesto y las comprobaciones del registro, consulta [plugins](plugins.md).
