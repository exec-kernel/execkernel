<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Domain\Engine\StopwatchInterface;
use ExecKernel\Domain\Engine\StopwatchRunningInterface;
use ExecKernel\Domain\Security\SandboxDriverInterface;
use ExecKernel\Domain\Security\SandboxResult;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Importer\SchemaImporter;

/**
 * Test clock only: elapsed time advances when the sandbox double advances it.
 * Each timer measures from its own start, matching nested runtime operations.
 */
final class BudgetProbeStopwatch implements StopwatchInterface
{
    public float $ms = 0.0;

    public function start(): StopwatchRunningInterface
    {
        return new class($this, $this->ms) implements StopwatchRunningInterface {
            public function __construct(
                private BudgetProbeStopwatch $clock,
                private float $started,
            ) {}
            public function elapsedMs(): float
            {
                return $this->clock->ms - $this->started;
            }
        };
    }
}

/** Test double: returns a decision without executing code or sleeping. */
final class BudgetProbeSandbox implements SandboxDriverInterface
{
    public function __construct(
        private BudgetProbeStopwatch $clock,
        private float $costMs,
    ) {}
    public function execute(string $code, array $context): SandboxResult
    {
        $this->clock->ms += $this->costMs;
        return new SandboxResult(true, null);
    }
}

$graph = (new SchemaImporter(
    strict: true,
    allowedCustomHandlers: ['check'],
))->importJson([
    'graph_code' => 'budget-probe',
    'root_node_id' => 1,
    'default_lang' => 'en',
    'allowed_langs' => ['en'],
    'nodes' => [['id' => 1], ['id' => 2, 'is_terminal' => true]],
    'edges' => [['id' => 1, 'from' => 1, 'to' => 2]],
    'conditions' => [[
        'edge_id' => 1,
        'rule' => 'custom_rule',
        'params' => ['handler' => 'check'],
    ]],
    'metadata' => [
        ['node_id' => 1, 'lang' => 'en', 'title' => 'Confirm the choice'],
        ['node_id' => 2, 'lang' => 'en', 'title' => 'Choice accepted'],
    ],
    'labels' => [['edge_id' => 1, 'lang' => 'en', 'text' => 'Continue']],
    'outputs' => [['node_id' => 2, 'type' => 'content', 'content' => 'Choice accepted.']],
]);

$results = [];
foreach ([1.5, 2.5] as $durationMs) {
    $stopwatch = new BudgetProbeStopwatch();
    $sandbox = new BudgetProbeSandbox($stopwatch, $durationMs);
    $engine = (new ExecKernelFactory())->build(
        customRules: ['check' => 'return true;'],
        sandboxDriver: $sandbox,
        stopwatch: $stopwatch,
        performanceBudget: new PerformanceBudget(customRuleMaxMs: 2.0),
        timeProvider: FixedTimeProvider::fromTimestamp(1_800_000_000),
    );
    $state = $engine->start($graph, 'en')->state;
    $before = $state->toArray();
    try {
        $result = $engine->choose($graph, $state, 1, 'en');
        $results[] = [
            'injected_duration_ms' => $durationMs,
            'result' => 'accepted',
            'node_id' => $result->state->currentNodeId,
        ];
    } catch (ExecKernelException $error) {
        $results[] = [
            'injected_duration_ms' => $durationMs,
            'result' => 'error',
            'error' => [
                'class' => $error::class,
                'ek_code' => $error->ekCode,
                'context' => $error->context,
            ],
            'original_node_id' => $state->currentNodeId,
        ];
    }
    if ($state->toArray() !== $before) {
        throw new RuntimeException('The original session snapshot changed.');
    }
}
echo json_encode($results, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
