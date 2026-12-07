<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Application\Analytics\FlowAnalyticsEvent;

$event = new FlowAnalyticsEvent(
    sessionId: bin2hex(random_bytes(16)),
    flowId: 1001,
    eventType: 'edge_selected',
    nodeId: 1,
    edgeId: 10,
    context: [],
    metadata: ['graphCode' => 'delivery-options'],
    timestamp: new DateTimeImmutable('2026-01-15T10:00:00Z'),
);

echo json_encode($event->toArray()), PHP_EOL;
