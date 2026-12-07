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
