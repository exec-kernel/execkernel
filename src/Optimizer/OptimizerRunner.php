<?php

declare(strict_types=1);

namespace ExecKernel\Optimizer;

use ExecKernel\Domain\Graph\Graph;

final class OptimizerRunner
{
    public const MODE_STRICT = 'strict';
    public const MODE_PERMISSIVE = 'permissive';

    /**
     * @var OptimizerRulePluginInterface[]
     */
    private array $plugins;

    public function __construct(
        private readonly GraphScanner $scanner = new GraphScanner(),
        private readonly RulesInspector $inspector = new RulesInspector(),
        private readonly Simulator $simulator = new Simulator(),
        array $plugins = [],
    ) {
        $this->plugins = [];
        foreach ($plugins as $plugin) {
            if (!$plugin instanceof OptimizerRulePluginInterface) {
                throw new \InvalidArgumentException('Invalid optimizer plugin.');
            }
            $this->registerPlugin($plugin);
        }
    }

    public function registerPlugin(OptimizerRulePluginInterface $plugin): void
    {
        $this->plugins[] = $plugin;
    }

    public function run(Graph $graph, int $maxPaths = 1000, int $maxWork = Simulator::DEFAULT_MAX_WORK): OptimizerReport
    {
        $report = new OptimizerReport();

        foreach ($this->scanner->scan($graph) as $finding) {
            $report->addStructureFinding($finding);
        }

        foreach ($this->inspector->inspect($graph) as $finding) {
            $report->addSemanticFinding($finding);
        }

        $simulation = $this->simulator->simulate($graph, $maxPaths, maxWork: $maxWork);
        $report->setSimulation($simulation);
        foreach ($simulation['findings'] ?? [] as $finding) {
            $report->addDynamicFinding($finding);
        }

        foreach ($this->plugins as $plugin) {
            foreach ($plugin->analyze($graph) as $finding) {
                $this->addPluginFinding($report, $finding);
            }
        }

        return $report;
    }

    public function statusCode(OptimizerReport $report, string $mode = self::MODE_STRICT, int|bool|null $warningTolerance = null): int
    {
        if (!in_array($mode,[self::MODE_STRICT,self::MODE_PERMISSIVE],true)
            || (is_int($warningTolerance) && $warningTolerance<0)) {
            throw new \InvalidArgumentException('Invalid optimizer status policy.');
        }
        $summary = $report->summary();

        if ($mode === self::MODE_PERMISSIVE) {
            if ($this->hasFatal($report)) {
                return 2;
            }

            return 0;
        }

        if ($this->hasFatal($report)) {
            return 2;
        }

        if (($summary['errors'] ?? 0) > 0) {
            return 1;
        }

        if ($this->warningsExceedTolerance($summary, $warningTolerance)) {
            return 1;
        }

        return 0;
    }

    private function hasFatal(OptimizerReport $report): bool
    {
        foreach (array_merge($report->structure(), $report->semantic(), $report->dynamic()) as $finding) {
            $severity = strtoupper((string) ($finding['severity'] ?? ''));
            if ($severity === OptimizerReport::SEVERITY_FATAL) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, int> $summary
     */
    private function warningsExceedTolerance(array $summary, int|bool|null $warningTolerance): bool
    {
        if ($warningTolerance === null || $warningTolerance === false) {
            return false;
        }

        $warnings = $summary['warnings'] ?? 0;

        if ($warningTolerance === true) {
            return $warnings > 0;
        }

        return $warnings > $warningTolerance;
    }

    /**
     * @param array<string, mixed> $finding
     */
    private function addPluginFinding(OptimizerReport $report, array $finding): void
    {
        $category=$finding['category']??'semantic';
        if (!is_string($category) || !in_array(strtolower($category),['structure','semantic','dynamic','recommendation'],true)) {
            throw new \InvalidArgumentException('Invalid optimizer plugin category.');
        }
        $category=strtolower($category);

        switch ($category) {
            case 'structure':
                $report->addStructureFinding($finding);
                break;
            case 'dynamic':
                $report->addDynamicFinding($finding);
                break;
            case 'recommendation':
                $report->addRecommendation($finding);
                break;
            case 'semantic':
            default:
                $report->addSemanticFinding($finding);
                break;
        }
    }
}
