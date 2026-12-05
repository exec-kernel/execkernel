<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

use ExecKernel\Domain\Graph\GraphLoaderInterface;

final class LoaderHealthCheck implements HealthCheckInterface
{
    /**
     * Create a loader health check for a graph id.
     *
     * @param GraphLoaderInterface $loader Loader to test.
     * @param int|string $graphId Graph identifier to load.
     * @param string $checkName Name used in health reports.
     */
    public function __construct(
        private readonly GraphLoaderInterface $loader,
        private readonly int|string $graphId,
        private readonly string $checkName = 'loader',
    ) {
    }

    /**
     * Return the health check name.
     */
    public function name(): string
    {
        return $this->checkName;
    }

    /**
     * Attempt to load the graph and return a health report.
     */
    public function check(): HealthReport
    {
        try {
            $graph = $this->loader->load($this->graphId);
        } catch (\Throwable $exception) {
            return HealthReport::unhealthy($this->name(), ['loader_unavailable'], [
                'exception_class' => $exception::class,
                'graph_id' => is_int($this->graphId)?$this->graphId:null,
            ]);
        }

        if ((is_int($this->graphId)&&$graph->graphId!==$this->graphId)
            || (is_string($this->graphId)&&$graph->graphCode!==$this->graphId)) {
            return HealthReport::unhealthy($this->name(),['loader_identity_mismatch']);
        }
        return (new GraphHealthCheck($graph,$this->name()))->check();
    }
}
