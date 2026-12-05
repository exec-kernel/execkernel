<?php

declare(strict_types=1);

use ExecKernel\Application\Analytics\AnalyticsEmitterInterface;
use ExecKernel\Application\Analytics\FlowAnalyticsEvent;
use ExecKernel\Domain\Engine\EngineResult;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\SessionStore\FilesystemSessionStore;
use ExecKernel\SessionStore\SessionStoreInterface;

if (!class_exists(ExecKernelFactory::class)) {
    require __DIR__ . '/vendor/autoload.php';
}

/** A local JSON-lines destination; replace it with your application's delivery service. */
final class FaeJsonLinesEmitter implements AnalyticsEmitterInterface
{
    public function __construct(private $stream) {}

    public function emit(FlowAnalyticsEvent $event): void
    {
        $line = json_encode($event->toArray(),
            JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n";
        if (fwrite($this->stream, $line) !== strlen($line)) {
            throw new RuntimeException('Analytics delivery failed.');
        }
    }
}

function faeConfirm(SessionStoreInterface $sessions, string $sessionId, EngineResult $result): void
{
    try {
        $saved = $sessions->save($sessionId, $result->state);
        if (!$saved->persisted || $saved->state->toArray() !== $result->state->toArray()) {
            throw new RuntimeException('The store did not confirm the requested state.');
        }
    } catch (Throwable $failure) {
        $result->eventBatch?->discard();
        throw $failure;
    }
    $result->eventBatch?->publish();
}

function faeChooseAndEmit(
    ExecKernel $engine, Graph $graph, SessionStoreInterface $sessions,
    string $sessionId, int $edgeId, string $pseudonym,
    string $operationId, int $timestamp, AnalyticsEmitterInterface $emitter,
): EngineResult {
    if ($graph->graphId === null) {
        throw new InvalidArgumentException('FAE requires a numeric flowId for this projection.');
    }
    $before = $sessions->load($sessionId);
    if ($before === null) {
        throw new RuntimeException('Session not found.');
    }
    $result = $engine->choose(
        $graph, $before, $edgeId, 'en', sessionId: $sessionId,
        timestamp: $timestamp, deferEvents: true, operationId: $operationId,
    );
    faeConfirm($sessions, $sessionId, $result);

    $event = new FlowAnalyticsEvent(
        sessionId: $pseudonym,
        flowId: $graph->graphId,
        eventType: 'edge_selected',
        nodeId: $before->currentNodeId,
        edgeId: $edgeId,
        context: [],
        metadata: [
            'graphCode' => $graph->graphCode,
            'eventKey' => $operationId . ':edge-selected',
        ],
        timestamp: new DateTimeImmutable('@' . $result->state->updatedAt),
    );
    // The state is already saved. A delivery failure must not retry the choice.
    $emitter->emit($event);
    return $result;
}

/** Aggregate this application's validated events, including duplicate deliveries. */
function faeCompletedSteps(array $deliveries): array
{
    $seen = [];
    $counts = [];
    foreach ($deliveries as $event) {
        if ($event['eventType'] !== 'edge_selected') {
            continue;
        }
        $eventKey = $event['metadata']['eventKey'] ?? null;
        if (!is_string($eventKey) || $eventKey === '') {
            throw new InvalidArgumentException('This consumer requires metadata.eventKey.');
        }
        $identity = $event['flowId'] . ':' . $eventKey;
        if (isset($seen[$identity])) {
            continue;
        }
        $seen[$identity] = true;
        $step = $event['flowId'] . ':' . $event['edgeId'];
        $counts[$step] = ($counts[$step] ?? 0) + 1;
    }
    ksort($counts);
    return $counts;
}

function faeConfirmedActivityExample(string $graphPath, string $stateDirectory): array
{
    $definition = json_decode(file_get_contents($graphPath), true, 512, JSON_THROW_ON_ERROR);
    $graph = (new ArrayGraphLoader($definition))->load('learning-path');
    $engine = (new ExecKernelFactory())->build();
    $sessions = new FilesystemSessionStore($stateDirectory);
    $stream = fopen('php://temp', 'w+');
    if ($stream === false) {
        throw new RuntimeException('Cannot open analytics stream.');
    }
    $emitter = new FaeJsonLinesEmitter($stream);

    // This demonstration keeps its session-to-pseudonym mapping only for this run.
    // Your application supplies a mapping with its own lifetime and access policy.
    $aliases = [];
    foreach (['learner-a' => false, 'learner-b' => true] as $sessionId => $practiceEnabled) {
        $aliases[$sessionId] = bin2hex(random_bytes(16));
        $start = $engine->start(
            $graph, 'en', new Context(['practiceEnabled' => $practiceEnabled]),
            sessionId: $sessionId, timestamp: 1700000000, deferEvents: true,
        );
        faeConfirm($sessions, $sessionId, $start);
    }

    $rejection = null;
    try {
        faeChooseAndEmit($engine, $graph, $sessions, 'learner-a', 102,
            $aliases['learner-a'], 'a-practice-rejected', 1700000005, $emitter);
    } catch (ForbiddenEdgeException $failure) {
        $rejection = $failure->ekCode;
    }
    faeChooseAndEmit($engine, $graph, $sessions, 'learner-a', 101,
        $aliases['learner-a'], 'a-guide-confirmed', 1700000010, $emitter);
    faeChooseAndEmit($engine, $graph, $sessions, 'learner-b', 102,
        $aliases['learner-b'], 'b-practice-confirmed', 1700000012, $emitter);

    rewind($stream);
    $events = [];
    $wireEvents = [];
    while (($line = fgets($stream)) !== false) {
        $events[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        $wireEvents[] = json_decode($line, false, 512, JSON_THROW_ON_ERROR);
    }
    fclose($stream);
    $deliveries = [...$events, $events[0]]; // The first event is delivered a second time.
    return [
        'rejection' => $rejection,
        'events' => $wireEvents,
        'delivery_count' => count($deliveries),
        'completed_steps' => faeCompletedSteps($deliveries),
    ];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if ($argc !== 3) {
        throw new InvalidArgumentException('Usage: php fae-confirmed-activity.php graph.json state-directory');
    }
    echo json_encode(faeConfirmedActivityExample($argv[1], $argv[2]),
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
}
