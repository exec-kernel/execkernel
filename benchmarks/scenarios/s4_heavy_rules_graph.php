<?php

declare(strict_types=1);

use ExecKernel\Tests\Fixtures\Benchmarks\GraphFixtures;

require_once __DIR__ . '/../bootstrap.php';

return GraphFixtures::heavyRulesGraph();
