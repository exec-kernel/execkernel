<?php

declare(strict_types=1);

namespace ExecKernel\Benchmarks\Scenarios;

use ExecKernel\Benchmarks\ScenarioWorkload;

final class ScenarioBench
{
    private ScenarioWorkload $workload;
    public function setupS1():void { $this->workload=new ScenarioWorkload('S1'); }
    public function setupS2():void { $this->workload=new ScenarioWorkload('S2'); }
    public function setupS3():void { $this->workload=new ScenarioWorkload('S3'); }
    public function setupS4():void { $this->workload=new ScenarioWorkload('S4'); }
    public function setupS5():void { $this->workload=new ScenarioWorkload('S5'); }

    /**
     * @BeforeMethods({"setupS1"})
     * @Revs(200)
     * @Iterations(5)
     * @Groups({"S1"})
     */
    public function benchS1():void { $this->workload->run(false); }

    /**
     * @BeforeMethods({"setupS2"})
     * @Revs(100)
     * @Iterations(5)
     * @Groups({"S2"})
     */
    public function benchS2():void { $this->workload->run(false); }

    /**
     * @BeforeMethods({"setupS3"})
     * @Revs(25)
     * @Iterations(3)
     * @Groups({"S3"})
     */
    public function benchS3():void { $this->workload->run(false); }

    /**
     * @BeforeMethods({"setupS4"})
     * @Revs(25)
     * @Iterations(3)
     * @Groups({"S4"})
     */
    public function benchS4():void { $this->workload->run(false); }

    /**
     * @BeforeMethods({"setupS5"})
     * @Revs(50)
     * @Iterations(3)
     * @Groups({"S5"})
     */
    public function benchS5():void { $this->workload->run(false); }
}
