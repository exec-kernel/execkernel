<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

final class SessionPersistenceHealthCheck implements HealthCheckInterface
{
    /**
     * @var callable|null
     */
    private $statusProvider;

    /**
     * Configure the health check with an optional status provider.
     *
     * @param callable|null $statusProvider Callable that returns availability status.
     * @param string $checkName Name used in health reports.
     */
    public function __construct(?callable $statusProvider = null, private readonly string $checkName = 'session_persistence')
    {
        $this->statusProvider = $statusProvider;
    }

    /**
     * Return the health check name.
     */
    public function name(): string
    {
        return $this->checkName;
    }

    /**
     * Evaluate session persistence availability and return a health report.
     */
    public function check(): HealthReport
    {
        if ($this->statusProvider === null) {
            return HealthReport::skipped($this->name());
        }

        try {
            $available = ($this->statusProvider)();
        } catch (\Throwable $exception) {
            return HealthReport::unhealthy($this->name(), ['session_persistence_error'], [
                'exception_class' => $exception::class,
            ]);
        }

        if (!is_bool($available)) {
            return HealthReport::unhealthy($this->name(),['check_invalid_response'],['status'=>'invalid_response']);
        }
        if ($available) {
            return HealthReport::healthy($this->name(), [
                'status' => 'available',
            ]);
        }

        return HealthReport::unhealthy($this->name(), ['session_persistence_unavailable'], [
            'status' => 'unavailable',
        ]);
    }
}
