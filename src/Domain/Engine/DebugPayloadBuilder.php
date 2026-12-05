<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\SessionState;

/** Render the same read-only observations as the production payload. */
final class DebugPayloadBuilder
{
    /** Full condition details are for explicitly trusted local tooling only. */
    public function __construct(private readonly bool $includeContext=false)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, EdgeAvailability> $availability
     * @return array<string, mixed>
     */
    public function extend(Graph $graph, SessionState $state, array $payload, array $availability): array
    {
        $state->assertGraphCode($graph->graphCode);
        $edges = [];
        foreach ($availability as $edgeId => $observation) {
            $entry = $observation->toDebug($edgeId);
            if (!$this->includeContext) {
                foreach ($entry['conditions'] as &$condition) {
                    $condition = array_intersect_key($condition,array_flip(['rule','result','reason','ek_code']));
                }
                unset($condition);
                if ($entry['blocked'] !== null) {
                    $safe=[];
                    // Lifecycle metadata is operational, not a rule operand.
                    if ($entry['blocked']['type']==='session' && $entry['blocked']['ek_code']==='EK-TIME-002') {
                        $context=$entry['blocked']['context'];
                        if (in_array($context['reason']??null,['ttl','idle_timeout','hard_deadline'],true)) {
                            $safe['reason']=$context['reason'];
                        }
                        foreach (['created_at','last_activity_at','session_age','ttl','idle_age','idle_ttl','hard_expiration','expired_at'] as $key) {
                            if (is_int($context[$key]??null)) $safe[$key]=$context[$key];
                        }
                    }
                    $entry['blocked']['context']=$safe;
                }
            }
            $edges[] = $entry;
        }
        $payload['debug'] = ['edges' => $edges];
        return $payload;
    }
}
