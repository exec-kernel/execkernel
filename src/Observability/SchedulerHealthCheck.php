<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

final class SchedulerHealthCheck implements HealthCheckInterface
{
    /**
     * @var callable|null
     */
    private $statusProvider;

    /**
     * Configure the scheduler health check with an optional status provider.
     *
     * @param callable|null $statusProvider Callable that returns scheduler status.
     * @param string $checkName Name used in health reports.
     */
    public function __construct(?callable $statusProvider = null, private readonly string $checkName = 'scheduler')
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
     * Evaluate scheduler availability and return a health report.
     */
    public function check(): HealthReport
    {
        if ($this->statusProvider === null) {
            return HealthReport::skipped($this->name());
        }

        try {
            $active = ($this->statusProvider)();
        } catch (\Throwable $exception) {
            return HealthReport::unhealthy($this->name(), ['scheduler_error'], [
                'exception_class' => $exception::class,
            ]);
        }

        if (!is_bool($active)) {
            return HealthReport::unhealthy($this->name(),['check_invalid_response'],['status'=>'invalid_response']);
        }
        if ($active) {
            return HealthReport::healthy($this->name(), [
                'status' => 'active',
            ]);
        }

        return HealthReport::unhealthy($this->name(), ['scheduler_inactive'], [
            'status' => 'inactive',
        ]);
    }
}
