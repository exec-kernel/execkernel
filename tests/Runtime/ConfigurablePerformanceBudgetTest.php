<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Domain\Engine\StopwatchInterface;
use ExecKernel\Domain\Engine\StopwatchRunningInterface;
use ExecKernel\Domain\Security\SandboxDriverInterface;
use ExecKernel\Domain\Security\SandboxResult;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Sandbox\DockerIsolatedDriver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigurablePerformanceBudgetTest extends TestCase
{
    private function graph(): \ExecKernel\Domain\Graph\Graph
    {
        return (new ArrayGraphLoader([
            'graph_code' => 'configurable-budget',
            'root_node_id' => 1,
            'default_lang' => 'en',
            'nodes' => [['id' => 1], ['id' => 2, 'is_terminal' => true]],
            'edges' => [['id' => 10, 'from' => 1, 'to' => 2]],
            'conditions' => [['edge_id' => 10, 'rule' => 'custom_rule', 'params' => ['handler' => 'check']]],
        ], allowedCustomHandlers: ['check']))->load('configurable-budget');
    }

    public static function budgets(): iterable
    {
        yield 'default' => [new PerformanceBudget(), null, null];
        yield 'exact boundary' => [new PerformanceBudget(250, 250, 250, 250), null, null];
        yield 'custom' => [new PerformanceBudget(customRuleMaxMs: 249), 'EK-PERF-002', 249.0];
        yield 'general' => [new PerformanceBudget(ruleMaxMs: 249), 'EK-RULE-004', 249.0];
        yield 'general first' => [new PerformanceBudget(customRuleMaxMs: 248, ruleMaxMs: 249), 'EK-RULE-004', 249.0];
        yield 'navigation' => [new PerformanceBudget(navigationMaxMs: 249), 'EK-PERF-001', 249.0];
        yield 'operation' => [new PerformanceBudget(operationMaxMs: 249), 'EK-PERF-001', 249.0];
        yield 'operation first in navigation' => [new PerformanceBudget(navigationMaxMs: 248, operationMaxMs: 249), 'EK-PERF-001', 249.0];
        yield 'inner rule first' => [new PerformanceBudget(customRuleMaxMs: 249, operationMaxMs: 100), 'EK-PERF-002', 249.0];
    }

    #[DataProvider('budgets')]
    public function testConfiguredThresholdsReachAllRuntimeLayers(PerformanceBudget $budget, ?string $code, ?float $max): void
    {
        $clock = new ConfigurableBudgetClock();
        $sandbox = new class($clock) implements SandboxDriverInterface {
            public function __construct(private ConfigurableBudgetClock $clock) {}
            public function execute(string $code, array $context): SandboxResult
            {
                $this->clock->ms += 250.0;
                return new SandboxResult(true, null);
            }
        };
        $factory = new ExecKernelFactory();
        $args = [
            'customRules' => ['check' => 'return true;'],
            'sandboxDriver' => $sandbox,
            'stopwatch' => $clock,
            'timeProvider' => FixedTimeProvider::fromTimestamp(1700000000),
        ];
        $engine = $factory->build(...($args + ['performanceBudget' => $budget]));
        $graph = $this->graph();
        $state = $engine->start($graph, 'en')->state;
        $before = $state->toArray();
        $events = 0;
        $engine->on('engine.transitioned', function () use (&$events): void { ++$events; });
        try {
            $result = $engine->choose($graph, $state, 10, 'en');
            self::assertNull($code, 'Expected a budget rejection');
            self::assertSame(2, $result->state->currentNodeId);
        } catch (ExecKernelException $error) {
            self::assertSame($code, $error->ekCode);
            self::assertSame($max, $error->context['max_ms']);
            self::assertSame(250.0, $error->context['duration_ms']);
            self::assertSame(0, $events);
        }
        self::assertSame($before, $state->toArray());
        // A separate instance must not inherit the configured thresholds.
        $other = $factory->build(...$args);
        $otherState = $other->start($graph, 'en')->state;
        self::assertSame(2, $other->choose($graph, $otherState, 10, 'en')->state->currentNodeId);
    }

    public static function invalidLimits(): iterable
    {
        foreach (['customRuleMaxMs', 'ruleMaxMs', 'navigationMaxMs', 'operationMaxMs'] as $name) {
            foreach ([0.0, -1.0, INF, NAN] as $value) {
                yield [$name, $value];
            }
        }
    }

    #[DataProvider('invalidLimits')]
    public function testInvalidThresholdRejected(string $name, float $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PerformanceBudget(...[$name => $value]);
    }

    public function testSandboxDeadlineRemainsIndependent(): void
    {
        $driver = new DockerIsolatedDriver(
            executor: static function (): array {
                usleep(25_000);
                return ['allowed' => true];
            },
            timeoutMs: 1,
        );
        self::assertSame('SANDBOX_TIMEOUT', $driver->execute('return true;', [])->errorCode);
        $engine = (new ExecKernelFactory())->build(
            customRules: ['check' => 'return true;'], sandboxDriver: $driver,
            performanceBudget: new PerformanceBudget(),
        );
        $graph = $this->graph();
        $state = $engine->start($graph, 'en')->state;
        $before = $state->toArray();
        try {
            $engine->choose($graph, $state, 10, 'en');
            self::fail('Sandbox timeout was ignored.');
        } catch (\ExecKernel\Exception\SandboxRuntimeException $error) {
            self::assertSame($before, $state->toArray());
        }
    }
}

final class ConfigurableBudgetClock implements StopwatchInterface
{
    public float $ms = 0.0;

    public function start(): StopwatchRunningInterface
    {
        return new class($this, $this->ms) implements StopwatchRunningInterface {
            public function __construct(private ConfigurableBudgetClock $clock, private float $start) {}
            public function elapsedMs(): float { return $this->clock->ms - $this->start; }
        };
    }
}
