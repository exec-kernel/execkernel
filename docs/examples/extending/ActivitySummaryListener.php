<?php
declare(strict_types=1);

namespace App\Extensions;

use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\RuntimeEventListenerInterface;

final class ActivitySummaryListener implements RuntimeEventListenerInterface
{
    private array $summaries = [];

    public function __construct(private readonly string $graphCode) {}

    public function subscribe(FlowEventsDispatcher $dispatcher): void
    {
        $record = function (array $event): void {
            $sessionId = $event['session_id'] ?? null;
            if (!is_string($sessionId)) {
                return;
            }

            $this->summaries[$sessionId] = [
                'node' => $event['node'],
                'payload_type' => $event['payload_type'],
                'operation' => $event['operation_kind'],
            ];
        };

        $dispatcher->onGraph('runtime.session_started', $this->graphCode, $record);
        $dispatcher->onGraph('runtime.node_visited', $this->graphCode, $record);
    }

    public function latest(string $sessionId): ?array
    {
        return $this->summaries[$sessionId] ?? null;
    }
}
