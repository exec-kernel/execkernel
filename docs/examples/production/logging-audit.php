<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\EngineResult;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Observability\AuditEvent;
use ExecKernel\Observability\AuditLoggerInterface;
use ExecKernel\Observability\Psr3LoggerAdapter;
use ExecKernel\SessionStore\FilesystemSessionStore;
use ExecKernel\SessionStore\SessionStoreInterface;
use Psr\Log\AbstractLogger;

if (!class_exists(ExecKernelFactory::class)) {
    require __DIR__ . '/vendor/autoload.php';
}

/** A small application PSR-3 sink; the supplied stream owns its destination. */
final class ProductionJsonLogger extends AbstractLogger
{
    public function __construct(private $stream) {}

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $line = json_encode([
            'level' => $level,
            'message' => (string) $message,
            'context' => $context,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        if (fwrite($this->stream, $line) !== strlen($line)) {
            throw new RuntimeException('Diagnostic write failed.');
        }
    }
}

/** Application-owned destination for the engine's audit records. */
final class ProductionAuditLogger implements AuditLoggerInterface
{
    public function __construct(private $stream) {}

    public function log(AuditEvent $event): void
    {
        $line = json_encode([
            'event' => $event->event,
            'ek_code' => $event->ekCode,
            'session_id' => $event->sessionId,
            'timestamp' => $event->timestamp->format(DATE_RFC3339),
            'data' => $event->data,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        if (fwrite($this->stream, $line) !== strlen($line)) {
            throw new RuntimeException('Audit write failed.');
        }
    }
}

function loggingConfirmResult(SessionStoreInterface $sessions, string $sessionId, EngineResult $result): void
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

function loggingReadRecords($stream): array
{
    rewind($stream);
    $records = [];
    while (($line = fgets($stream)) !== false) {
        $records[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    }
    return $records;
}

function loggingAuditExample(string $graphPath, string $stateDirectory): array
{
    $definition = json_decode(file_get_contents($graphPath), true, 512, JSON_THROW_ON_ERROR);
    $graph = (new ArrayGraphLoader($definition))->load('learning-path');
    $diagnosticStream = fopen('php://temp', 'w+');
    $auditStream = fopen('php://temp', 'w+');
    if ($diagnosticStream === false || $auditStream === false) {
        throw new RuntimeException('Cannot open observation streams.');
    }
    $logger = new Psr3LoggerAdapter(new ProductionJsonLogger($diagnosticStream));
    $audit = new ProductionAuditLogger($auditStream);
    $engine = (new ExecKernelFactory())->build(logger: $logger, auditLogger: $audit);
    $sessions = new FilesystemSessionStore($stateDirectory);
    $sessionId = 'learning-log-session';

    $start = $engine->start(
        $graph, 'en', new Context(['practiceEnabled' => false]),
        sessionId: $sessionId, timestamp: 1700000000,
        deferEvents: true, operationId: 'learning-start',
    );
    loggingConfirmResult($sessions, $sessionId, $start);

    $rejection = null;
    try {
        $engine->choose(
            $graph, $start->state, 102, 'en',
            sessionId: $sessionId, timestamp: 1700000005,
            deferEvents: true, operationId: 'practice-rejected',
        );
    } catch (ForbiddenEdgeException $failure) {
        $rejection = $failure->ekCode;
    }

    $guide = $engine->choose(
        $graph, $start->state, 101, 'en',
        sessionId: $sessionId, timestamp: 1700000010,
        deferEvents: true, operationId: 'guide-confirmed',
    );
    loggingConfirmResult($sessions, $sessionId, $guide);

    $result = [
        'rejection' => $rejection,
        'saved_node' => $sessions->load($sessionId)?->currentNodeId,
        'diagnostic_records' => loggingReadRecords($diagnosticStream),
        'audit_records' => loggingReadRecords($auditStream),
    ];
    fclose($diagnosticStream);
    fclose($auditStream);
    return $result;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if ($argc !== 3) {
        throw new InvalidArgumentException('Usage: php logging-audit.php graph.json state-directory');
    }
    echo json_encode(loggingAuditExample($argv[1], $argv[2]),
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
}
