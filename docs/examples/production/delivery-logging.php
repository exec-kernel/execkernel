<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\Observability\ArrayAuditLogger;
use ExecKernel\Observability\Psr3LoggerAdapter;

$psr = new class extends Psr\Log\AbstractLogger {
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        echo $level, ' | ', $message, ' | ', $context['operation_id'] ?? '-', ' ', $context['ek_code'] ?? '', PHP_EOL;
    }
};
$audit = new ArrayAuditLogger();
$engine = (new ExecKernelFactory())->build(logger: new Psr3LoggerAdapter($psr), auditLogger: $audit);
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');

$state = $engine->start(
    $graph, 'en', new Context(['delivery_available' => false]),
    sessionId: 'order-1', operationId: 'op-start',
)->state;

try {
    $engine->choose($graph, $state, 20, 'en', sessionId: 'order-1', operationId: 'op-delivery');
} catch (ForbiddenEdgeException $e) {
    echo 'rejected: ', $e->ekCode, PHP_EOL;
}

foreach ($audit->events() as $event) {
    echo $event->event, ' ', $event->ekCode, PHP_EOL;
}
