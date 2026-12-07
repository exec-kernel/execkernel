<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/VersionsReviewedUpgrade.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;

$loader = new JsonGraphLoader();
$old = $loader->load(__DIR__ . '/delivery-v1.json');
$new = $loader->load(__DIR__ . '/delivery-v2.json');

$engine = (new ExecKernelFactory())->build(
    versionUpgradePolicy: new VersionsReviewedUpgrade('1.0.0', $new),
);

$state = $engine->start($old, 'en', new Context([]))->state;
$state = $engine->choose($new, $state, 10, 'en')->state;

echo $state->toArray()['graph_version'], PHP_EOL;
