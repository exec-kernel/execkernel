<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Security\FlowSecurityPolicy;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\ContextValidationPolicy;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

$engine = (new ExecKernelFactory())->build(
    securityPolicy: new FlowSecurityPolicy(
        forbiddenEdges: [20],
        maxDepth: 20,
        maxSessionStateSize: 8192,
        contextPolicy: new ContextValidationPolicy(keyWhitelist: ['delivery_available']),
    ),
);
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');

$start = $engine->start($graph, 'en', new Context(['delivery_available' => true]));
foreach ($start->payload['edges'] as $edge) {
    echo $edge['id'], ' ', $edge['availability'], PHP_EOL;
}

try {
    $engine->start($graph, 'en', new Context(['unexpected_key' => 'example']));
} catch (ExecKernelException $e) {
    echo $e->ekCode, PHP_EOL;
}
