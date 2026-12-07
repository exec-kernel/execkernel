<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Application\StateExport\StateExporter;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

$engine = (new ExecKernelFactory())->build();
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');
$state = $engine->start($graph, 'en', new Context(['delivery_available' => false]))->state;

$export = (new StateExporter(engineVersion: '{{CORE_VERSION}}', sessionId: 'order-1'))->export($graph, $state, 'en');

echo 'node ', $export['current']['node_id'], PHP_EOL;
echo 'edges ', implode(',', $export['current']['available_edges']), PHP_EOL;
