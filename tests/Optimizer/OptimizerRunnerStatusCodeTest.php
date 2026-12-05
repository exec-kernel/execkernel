<?php

declare(strict_types=1);

use ExecKernel\Optimizer\OptimizerReport;
use ExecKernel\Optimizer\OptimizerRunner;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class OptimizerRunnerStatusCodeTest extends TestCase
{
    public function testStrictAllowsWarningsByDefault(): void
    {
        $report = $this->reportWithWarnings(2);
        $runner = new OptimizerRunner();

        self::assertSame(0, $runner->statusCode($report, OptimizerRunner::MODE_STRICT));
    }

    public function testStrictBlocksWhenWarningsAreNotAllowed(): void
    {
        $report = $this->reportWithWarnings(1);
        $runner = new OptimizerRunner();

        self::assertSame(1, $runner->statusCode($report, OptimizerRunner::MODE_STRICT, true));
    }

    public function testStrictHonorsWarningThreshold(): void
    {
        $runner = new OptimizerRunner();

        self::assertSame(0, $runner->statusCode($this->reportWithWarnings(1), OptimizerRunner::MODE_STRICT, 1));
        self::assertSame(1, $runner->statusCode($this->reportWithWarnings(2), OptimizerRunner::MODE_STRICT, 1));
    }

    public function testPermissiveOnlyBlocksOnFatals(): void
    {
        $runner = new OptimizerRunner();

        self::assertSame(0, $runner->statusCode($this->reportWithWarnings(3), OptimizerRunner::MODE_PERMISSIVE, true));

        $fatalReport = $this->reportWithWarnings(0);
        $fatalReport->addStructureFinding([
            'code' => 'OPT-STR-999',
            'severity' => OptimizerReport::SEVERITY_FATAL,
            'message' => 'Fatal issue for permissive mode.',
        ]);

        self::assertSame(2, $runner->statusCode($fatalReport, OptimizerRunner::MODE_PERMISSIVE, true));
    }

    private function reportWithWarnings(int $count): OptimizerReport
    {
        $report = new OptimizerReport();

        for ($index = 0; $index < $count; $index++) {
            $report->addSemanticFinding([
                'code' => sprintf('OPT-SEM-%03d', $index),
                'severity' => OptimizerReport::SEVERITY_WARNING,
                'message' => 'Warning entry.',
            ]);
        }

        return $report;
    }
}
