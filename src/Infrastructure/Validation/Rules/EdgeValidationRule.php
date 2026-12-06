<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation\Rules;

use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Infrastructure\Validation\GraphValidationRuleInterface;
use ExecKernel\Infrastructure\Validation\RawGraphData;

final class EdgeValidationRule implements GraphValidationRuleInterface
{
    public function validate(RawGraphData $data): void
    {
        $seenConnections = [];
        foreach ($data->edges() as $edge) {
            $from = $edge['from'] ?? null;
            $to = $edge['to'] ?? null;
            if (!is_int($from) || !is_int($to)) {
                throw new GraphValidationException(
                    'Edge has invalid nodes.',
                    ['edge' => $edge],
                    'EK-GRAPH-030'
                );
            }
            if ($from === $to) {
                throw new GraphValidationException(
                    'Direct self-loop is not allowed.',
                    ['edge' => $edge],
                    'EK-GRAPH-031'
                );
            }

            $key = $from . '-' . $to;
            if (array_key_exists($key, $seenConnections)) {
                throw new GraphValidationException(
                    'Duplicate edge between nodes.',
                    ['from' => $from, 'to' => $to],
                    'EK-GRAPH-032'
                );
            }

            $seenConnections[$key] = true;
        }
    }
}
