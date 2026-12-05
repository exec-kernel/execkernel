<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Sandbox\PHPDisabledFunctionsDriver;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Observability\LoggerAdapterInterface;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class CredentialProviderTest extends TestCase
{
    public function testCustomRuleDoesNotLeakContextSecrets(): void
    {
        $secret = 'TOPSECRET';
        $logger = new CollectingLogger();

        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'custom_rule',
                'params' => ['handler' => 'needs_secret'],
            ],
        ]);
        $state = $this->buildState(new Context(['secret' => $secret]));
        $edge = $graph->edgesById[10];

        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $evaluator = new ConditionEvaluator(
            [
                'needs_secret' => 'return $api->context->get("secret") === "ALLOWED";',
            ],
            new FlowEventsDispatcher(),
            $timeProvider,
            logger: $logger,
            stopwatch: new \ExecKernel\Domain\Engine\NullStopwatch(),
            sandboxDriver: new PHPDisabledFunctionsDriver(),
        );

        $result = $evaluator->evaluateEdge($graph, $edge, $state);

        self::assertFalse($result->allowed);
        self::assertSame('custom_rule', $result->rule);
        self::assertSame(['secret' => $secret], $state->context->all());
        self::assertNotEmpty($logger->entries);

        foreach ($logger->entries as $entry) {
            self::assertStringNotContainsString($secret, $entry['message']);
            self::assertStringNotContainsString($secret, json_encode($entry['context'], JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     */
    private function buildGraph(array $conditions = []): Graph
    {
        $payload = [
            'graph_id' => 1,
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            'conditions' => $conditions,
        ];

        return (new ArrayGraphLoader($payload))->load(1);
    }

    private function buildState(?Context $context = null): SessionState
    {
        $timestamp = 1_700_000_000;

        return new SessionState('1', 1, $context ?? new Context(), new History(), $timestamp, $timestamp, $timestamp, flowId: 1);
    }
}

final class CollectingLogger implements LoggerAdapterInterface
{
    /** @var array<int, array{level: string, message: string, context: array<string, mixed>}> */
    public array $entries = [];

    public function log(string $level, string $message, array $context = []): void
    {
        $this->entries[] = [
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ];
    }
}
