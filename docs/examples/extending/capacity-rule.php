<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Engine\Rules\RuleInterface;
use ExecKernel\Domain\Graph\Condition;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\EdgeLabel;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Metadata;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Domain\Graph\TerminalOutput;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Exception\InvalidRuleFormatException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;

final class CapacityRule implements RuleInterface
{
    public function getType(): string
    {
        return 'app_capacity';
    }

    public function evaluate(
        array $params,
        Edge $edge,
        SessionState $state,
        ?DateTimeImmutable $now = null,
    ): ConditionEvaluationResult {
        $values = [];
        foreach (['first', 'second', 'capacity'] as $parameter) {
            $key = $params[$parameter] ?? null;
            if (!is_string($key) || trim($key) === '') {
                throw new InvalidRuleFormatException(
                    'Capacity rule requires nonempty context keys.',
                    ['rule' => $this->getType(), 'parameter' => $parameter],
                );
            }
            $value = $state->context->get($key);
            if (!is_int($value) || $value < 0) {
                return ConditionEvaluationResult::blocked(
                    $this->getType(),
                    'capacity_input_invalid',
                    ['field' => $key],
                );
            }
            $values[$parameter] = $value;
        }

        $first = $values['first'];
        $second = $values['second'];
        $capacity = $values['capacity'];

        // Equivalent to first + second > capacity, without integer overflow.
        if ($first > $capacity || $second > $capacity - $first) {
            return ConditionEvaluationResult::blocked(
                $this->getType(),
                'capacity_exceeded',
                $values,
            );
        }

        return ConditionEvaluationResult::allowed();
    }
}

final class CapacityPlugin implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addRule(CapacityRule::class);
    }

    public function boot(): void
    {
    }
}

$plugins = new PluginRegistry(
    engineVersion: '0.2.0',
    compatibilityMode: CompatibilityMode::STRICT,
);
$plugins->registerPlugin(new CapacityPlugin(), [
    'name' => 'app-capacity',
    'version' => '1.0.0',
    'requires' => ['execkernel' => '0.2.0'],
    'provides' => ['rules' => [CapacityRule::class]],
]);
$engine = (new ExecKernelFactory())->build(pluginRegistry: $plugins);

$condition = new Condition('app_capacity', [
    'first' => 'adultPlaces',
    'second' => 'childPlaces',
    'capacity' => 'availablePlaces',
]);
$graph = new Graph(
    graphCode: 'capacity-request',
    nodesById: [10 => new Node(10), 20 => new Node(20, isTerminal: true)],
    rootNodeId: 10,
    edgesFrom: [10 => [new Edge(101, 10, 20)]],
    conditionsByEdge: [101 => [$condition]],
    labelsByEdge: [
        101 => [
            'en' => new EdgeLabel(101, 'en', 'Continue with these places'),
            'es' => new EdgeLabel(101, 'es', 'Continuar con estas plazas'),
        ],
    ],
    metadataByNode: [
        10 => [
            'en' => new Metadata(1, 10, 'en', 'How many places do you need?'),
            'es' => new Metadata(2, 10, 'es', '¿Cuántas plazas necesitas?'),
        ],
        20 => [
            'en' => new Metadata(3, 20, 'en', 'Your request fits the capacity'),
            'es' => new Metadata(4, 20, 'es', 'Tu solicitud cabe en el aforo'),
        ],
    ],
    outputsByNode: [
        20 => [
            new TerminalOutput(nodeId: 20, type: 'content', lang: 'en',
                content: 'The requested places fit within the supplied capacity.'),
            new TerminalOutput(nodeId: 20, type: 'content', lang: 'es',
                content: 'Las plazas solicitadas caben en el aforo recibido.'),
        ],
    ],
    defaultLang: 'en',
    allowedLangs: ['en', 'es'],
);

$lang = $argv[1] ?? 'en';
if (!in_array($lang, ['en', 'es'], true)) {
    throw new InvalidArgumentException('Use en or es.');
}

$cases = [
    ['adultPlaces' => 3, 'childPlaces' => 2, 'availablePlaces' => 6],
    ['adultPlaces' => 4, 'childPlaces' => 2, 'availablePlaces' => 6],
    ['adultPlaces' => 5, 'childPlaces' => 2, 'availablePlaces' => 6],
    ['adultPlaces' => '3', 'childPlaces' => 2, 'availablePlaces' => 6],
];

$results = [];
foreach ($cases as $input) {
    $start = $engine->start($graph, $lang, new Context($input));
    $row = [
        'input' => $input,
        'preview' => $start->payload['edges'][0]['availability'],
    ];
    try {
        $result = $engine->choose($graph, $start->state, 101, $lang);
        $row += [
            'result' => 'accepted',
            'node_id' => $result->state->currentNodeId,
            'message' => $result->payload['title'],
        ];
    } catch (ForbiddenEdgeException $error) {
        $messages = [
            'en' => [
                'capacity_exceeded' => 'Reduce the number of requested places.',
                'capacity_input_invalid' => 'Check the place counts and capacity: use nonnegative integers.',
            ],
            'es' => [
                'capacity_exceeded' => 'Reduce el número de plazas solicitadas.',
                'capacity_input_invalid' => 'Revisa las plazas y el aforo: usa enteros no negativos.',
            ],
        ];
        $row += [
            'result' => 'rejected',
            'node_id' => $start->state->currentNodeId,
            'reason' => $error->reason,
            'ek_code' => $error->ekCode,
            'blocked_ek_code' => $error->blockedEkCode,
            'details' => $error->details,
            'message' => $messages[$lang][$error->reason] ?? $error->getMessage(),
        ];
    }
    $results[] = $row;
}

echo json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
