<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

interface HealthCheckInterface
{
    /**
     * Return the health check name.
     */
    public function name(): string;

    /**
     * Execute the health check and return a report.
     */
    public function check(): HealthReport;
}
