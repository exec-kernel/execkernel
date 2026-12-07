<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

$engine = (new ExecKernelFactory())->build();
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');
$state = $engine->start($graph, 'en', new Context(['delivery_available' => false]), timestamp: 1700000000)->state;

file_put_contents(
    __DIR__ . '/state.json',
    json_encode($state->toArray(), JSON_THROW_ON_ERROR),
);
