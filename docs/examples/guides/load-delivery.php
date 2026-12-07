<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

// By graph code
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');
echo $graph->graphCode, PHP_EOL;

// By path, checking that it is the graph you expect
$graph = (new JsonGraphLoader())->load(
    __DIR__ . '/graphs/delivery-options.json',
    expectedIdentity: 'delivery-options',
);
echo $graph->graphCode, PHP_EOL;
