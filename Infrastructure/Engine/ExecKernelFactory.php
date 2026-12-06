<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Engine;

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Engine\DebugPayloadBuilder;
use ExecKernel\Domain\Engine\EventBridgeInterface;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Domain\Engine\PayloadSanitizerInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Engine\MonotonicStopwatch;
use ExecKernel\Domain\Engine\StopwatchInterface;
use ExecKernel\Domain\Engine\TimeProvider;
use ExecKernel\Domain\Security\SandboxDriverInterface;
use ExecKernel\Domain\Security\FlowSecurityPolicy;
use ExecKernel\Domain\Session\HistoryOverflowPolicy;
use ExecKernel\Domain\Session\SessionIntegrityInterface;
use ExecKernel\Domain\Session\SessionLockInterface;
use ExecKernel\Domain\Session\SessionExpirationPolicy;
use ExecKernel\Domain\Session\StateVersioningInterface;
use ExecKernel\Domain\Versioning\SessionVersionUpgradePolicyInterface;
use ExecKernel\Infrastructure\Time\SystemTimeProvider;
use ExecKernel\Observability\AuditLoggerInterface;
use ExecKernel\Observability\ErrorTelemetryEmitterInterface;
use ExecKernel\Observability\LoggerAdapterInterface;
use ExecKernel\Observability\MetricsAdapterInterface;
use ExecKernel\Observability\RateLimitedErrorTelemetryEmitter;
use ExecKernel\Observability\TraceAdapterInterface;

final class ExecKernelFactory
{
    /**
     * @param array<string, string> $customRules
     */
    public function build(
        array $customRules = [],
        ?EventBridgeInterface $eventBridge = null,
        ?PluginRegistry $pluginRegistry = null,
        ?TimeProvider $timeProvider = null,
        ?DateTimeEvaluator $dateTimeEvaluator = null,
        ?StopwatchInterface $stopwatch = null,
        ?int $sessionTtlSeconds = null,
        ?SessionExpirationPolicy $sessionExpirationPolicy = null,
        ?DebugPayloadBuilder $debugPayloadBuilder = null,
        ?LoggerAdapterInterface $logger = null,
        ?TraceAdapterInterface $traceEmitter = null,
        ?ErrorTelemetryEmitterInterface $errorTelemetryEmitter = null,
        ?AuditLoggerInterface $auditLogger = null,
        ?MetricsAdapterInterface $metricsCollector = null,
        ?SessionLockInterface $sessionLock = null,
        ?StateVersioningInterface $stateVersioning = null,
        ?HistoryOverflowPolicy $historyOverflowPolicy = null,
        ?SandboxDriverInterface $sandboxDriver = null,
        ?SessionIntegrityInterface $sessionIntegrity = null,
        ?FlowSecurityPolicy $securityPolicy = null,
        ?PayloadSanitizerInterface $payloadSanitizer = null,
        ?SessionVersionUpgradePolicyInterface $versionUpgradePolicy = null,
        PerformanceBudget $performanceBudget = new PerformanceBudget(),
    ): ExecKernel {
        $dispatcher = new FlowEventsDispatcher($eventBridge);
        $telemetryEmitter = RateLimitedErrorTelemetryEmitter::wrap($errorTelemetryEmitter);
        $timeProvider = $timeProvider ?? new SystemTimeProvider();
        $stopwatch = $stopwatch ?? new MonotonicStopwatch();
        $evaluator = new ConditionEvaluator(
            $customRules,
            $dispatcher,
            $timeProvider,
            $dateTimeEvaluator,
            $stopwatch,
            $sessionTtlSeconds,
            $sessionExpirationPolicy,
            $logger,
            $traceEmitter,
            $telemetryEmitter,
            $metricsCollector,
            null,
            $sandboxDriver,
            $performanceBudget,
        );

        $cycleBreaker = new CycleBreaker($dispatcher, $telemetryEmitter, $metricsCollector);
        $navigator = new Navigator(
            $evaluator,
            $cycleBreaker,
            $dispatcher,
            $stopwatch,
            $logger,
            $traceEmitter,
            $telemetryEmitter,
            $auditLogger,
            $metricsCollector,
            performanceBudget: $performanceBudget,
        );

        return new ExecKernel(
            navigator: $navigator,
            payloadBuilder: new PayloadBuilder($stopwatch,$payloadSanitizer),
            dispatcher: $dispatcher,
            debugPayloadBuilder: $debugPayloadBuilder,
            pluginRegistry: $pluginRegistry,
            logger: $logger,
            traceEmitter: $traceEmitter,
            errorTelemetryEmitter: $telemetryEmitter,
            auditLogger: $auditLogger,
            metricsCollector: $metricsCollector,
            sessionLock: $sessionLock,
            stateVersioning: $stateVersioning,
            historyOverflowPolicy: $historyOverflowPolicy,
            securityPolicy: $securityPolicy,
            sessionIntegrity: $sessionIntegrity,
            versionUpgradePolicy: $versionUpgradePolicy,
            timeProvider: $timeProvider,
            stopwatch: $stopwatch,
            performanceBudget: $performanceBudget,
        );
    }
}
