<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

final class PsrLoggerErrorTelemetryEmitter implements ErrorTelemetryEmitterInterface
{
    /**
     * Create the emitter with a logger adapter.
     *
     * @param LoggerAdapterInterface $logger Logger adapter used for output.
     */
    private ObservationFailureReporter $failures;

    public function __construct(private readonly LoggerAdapterInterface $logger,?callable $failureObserver=null)
    {
        $this->failures=new ObservationFailureReporter($failureObserver);
    }

    /**
     * Emit error telemetry via the logger adapter.
     *
     * @param array<string, mixed> $event
     */
    public function emit(array $event): void
    {
        if ($this->failures->isReporting()) { return; }
        try {
            $sanitized = ErrorTelemetrySanitizer::sanitizeEvent($event);
            $level = $this->resolveLevel($sanitized['severity'] ?? 'BLOCKER');
            $message = $this->buildMessage($sanitized);
            $context = $this->buildContext($sanitized);

            $this->logger->log($level, $message, $context);
        } catch (\Throwable $failure) {
            $this->failures->report('psr_error','emit',$failure);
            // Logging must not interrupt the engine flow.
        }
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    private function buildContext(array $event): array
    {
        $context = [
            'error_code' => $event['error_code'],
            'severity' => $event['severity'] ?? 'BLOCKER',
        ];

        foreach (['flow_id', 'node_id', 'edge_id', 'session_id', 'trace_id', 'span_id','graph_code','graph_version','operation_id','operation_kind','observation_id','event_phase','observation_sequence'] as $key) {
            if (isset($event[$key])) {
                $context[$key] = $event[$key];
            }
        }

        if (isset($event['context']) && is_array($event['context'])) {
            $context['context'] = ErrorTelemetrySanitizer::sanitizeContext($event['context']);
        }

        if (isset($event['timestamp'])) {
            $context['timestamp'] = $event['timestamp'];
        }

        return $context;
    }

    /**
     * @param array<string, mixed> $event
     */
    private function buildMessage(array $event): string
    {
        $message = $event['message'] ?? 'ExecKernel error';

        return sprintf('[%s] %s', $event['error_code'], $message);
    }

    private function resolveLevel(string $severity): string
    {
        return match ($severity) {
            'FATAL' => 'critical',
            'BLOCKER' => 'error',
            'RULE_FAILURE', 'WARNING' => 'warning',
            'INFO' => 'info',
            default => 'error',
        };
    }
}
