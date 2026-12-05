<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

/** Bounded cardinality, without relabelling another graph as an overflow graph. */
final class MetricSeriesBudget
{
    private array $series=[];
    private int $dropped=0;

    public function __construct(private readonly int $limit=1024,private readonly int $metricLimit=128)
    {
        if ($limit<1 || $metricLimit<1) { throw new \InvalidArgumentException('Invalid metric series budget.'); }
    }

    public function admits(string $metric,array $labels):bool
    {
        ksort($labels);
        $key=hash('sha256',serialize($labels));
        if (isset($this->series[$metric][$key])) { return true; }
        if ((!isset($this->series[$metric]) && count($this->series)>=$this->metricLimit)
            || count($this->series[$metric] ?? []) >= $this->limit) {
            if ($this->dropped<PHP_INT_MAX) { ++$this->dropped; }
            return false;
        }
        $this->series[$metric][$key]=true;
        return true;
    }

    public function dropped():int { return $this->dropped; }
}
