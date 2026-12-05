<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\DependencyFailureException;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;
use ExecKernel\SessionStore\SessionPersistenceResult;
use ExecKernel\SessionStore\SessionStoreInterface;
use ExecKernel\SessionStore\TimeoutAwareSessionStore;

// Place learning-path.json beside this file. Optional first argument: en or es.
$lang = $argv[1] ?? 'en';
$graph = (new JsonGraphLoader())->load(__DIR__ . '/learning-path.json');
$engine = (new ExecKernelFactory())->build();
$state = $engine->start($graph, $lang, new Context(['practiceEnabled' => false]))->state;
$original = $state->toArray();

try {
    $chosen = $engine->choose($graph, $state, 102, $lang);
    $state = $chosen->state;
    $payload = $chosen->payload;
    $message = null;
} catch (ForbiddenEdgeException $error) {
    $practiceBlocked = $error->rule === 'context_value'
        && $error->reason === 'context_value_failed'
        && ($error->context['edge_id'] ?? null) === 102;
    if (!$practiceBlocked) {
        throw $error;
    }
    $payload = $engine->getPayload($graph, $state, $lang);
    $message = $lang === 'es'
        ? 'La práctica no está disponible. Puedes leer la guía.'
        : 'Practice is not available. You can read the guide.';
}
$knownRejection = [
    'state_unchanged' => $state->toArray() === $original,
    'payload' => $payload,
    'application_message' => $message,
];

// A simulation: this backend can store a state and then lose its acknowledgement.
$backend = new class implements SessionStoreInterface {
    public bool $loseAcknowledgement = false;
    private InMemorySessionStore $inner;
    public function __construct() { $this->inner = new InMemorySessionStore(); }
    public function save(string $sessionId, SessionState $state): SessionPersistenceResult {
        $result = $this->inner->save($sessionId, $state);
        if ($this->loseAcknowledgement) {
            throw new RuntimeException('Simulated acknowledgement loss after writing.');
        }
        return $result;
    }
    public function load(string $sessionId): ?SessionState { return $this->inner->load($sessionId); }
    public function delete(string $sessionId): void { $this->inner->delete($sessionId); }
};
$store = new TimeoutAwareSessionStore($backend);
$sessionId = 'recovery-example';
$store->save($sessionId, $state);

$guide = $engine->choose($graph, $state, 101, $lang, sessionId: $sessionId, deferEvents: true);
$backend->loseAcknowledgement = true;
$writeError = null;
try {
    $store->save($sessionId, $guide->state);
    $guide->eventBatch?->publish();
} catch (DependencyFailureException $error) {
    $guide->eventBatch?->discard();
    $writeError = $error->ekCode;
}

$storedState = $store->load($sessionId);
if ($storedState === null) {
    throw new RuntimeException('Session state is unavailable.');
}
$resumed = $engine->resume($graph, $storedState, $lang, sessionId: $sessionId);

echo json_encode([
    'known_rejection' => $knownRejection,
    'simulated_write_error' => $writeError,
    'last_known_node' => $state->currentNodeId,
    'recovered_state' => $resumed->state->toArray(),
    'recovered_payload' => $resumed->payload,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
