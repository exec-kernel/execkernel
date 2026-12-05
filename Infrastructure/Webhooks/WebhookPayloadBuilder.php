<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

use DateTimeImmutable;
use DateTimeZone;
use ExecKernel\Domain\Graph\Graph;

final class WebhookPayloadBuilder
{
    public function build(Graph $graph, array $runtime, string $event, array $fields, string $contextScope): array
    {
        return [
            'event'=>$event,
            'version'=>'1.0',
            'graph'=>$graph->graphCode,
            'graph_version'=>$graph->graphVersion,
            'event_id'=>hash('sha256',serialize([$runtime['runtime_event_id'],$event])),
            'runtime_event_id'=>$runtime['runtime_event_id'],
            'operation_id'=>$runtime['operation_id'],
            'timestamp'=>(new DateTimeImmutable('@'.$runtime['timestamp']))
                ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'session_id'=>$runtime['session_id'],
            'context_scope'=>$contextScope,
            'context'=>$runtime['session']['context'],
        ]+$fields;
    }
}
