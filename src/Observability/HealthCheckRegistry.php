<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

/** Explicit readiness checks; liveness does not probe dependencies. */
final class HealthCheckRegistry
{
    private array $checks=[];

    public function register(HealthCheckInterface $check,bool $required=true):void
    {
        $name=$check->name();
        if (preg_match('/^[A-Za-z0-9_.-]{1,64}$/D',$name)!==1||isset($this->checks[$name])) {
            throw new \InvalidArgumentException('Invalid or duplicate health check name.');
        }
        if (count($this->checks)>=128) { throw new \InvalidArgumentException('Health check registry capacity exceeded.'); }
        $this->checks[$name]=['check'=>$check,'required'=>$required];
    }

    public function all():array { return array_column(array_values($this->checks),'check'); }

    public function run(string $reportName='execkernel.health'):HealthReport
    {
        return $this->readiness($reportName);
    }

    public function readiness(string $reportName='execkernel.readiness'):HealthReport
    {
        $reports=[];
        foreach ($this->checks as $name=>$entry) {
            try {
                $report=HealthReport::safe((string)$name,$entry['check']->check());
                if ($report->status==='skipped'&&$entry['required']) {
                    $report=HealthReport::unhealthy((string)$name,['check_not_configured']);
                }
            } catch (\Throwable $failure) {
                $report=HealthReport::unhealthy((string)$name,['check_exception'],['exception_class'=>$failure::class]);
            }
            // Optional means it need not exist; a configured failing probe
            // still appears as a failure, rather than silently passing.
            $reports[]=$report;
        }
        return HealthReport::aggregate($reportName,$reports);
    }

    public function liveness():HealthReport
    {
        return HealthReport::healthy('execkernel.liveness',['status'=>'checked']);
    }
}
