<?php
declare(strict_types=1);

namespace Showcase\ChartLab;

use ExecKernel\Domain\Engine\PayloadOutputHookInterface;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\SessionState;
use RuntimeException;

/** Pure, bounded presentation extension; no mutation, IO or rule evaluation. */
final class ChartPayloadHook implements PayloadOutputHookInterface
{
    public const KEYS = ['department_a','department_b','department_c','department_d'];

    public function apply(Graph $graph, SessionState $state, string $lang, array $payload): array
    {
        $context = $state->context->toArray();
        $series = [];
        foreach (self::KEYS as $i=>$key) {
            if (!array_key_exists($key,$context)) continue;
            $value = $context[$key];
            if (!is_int($value) || $value<0 || $value>1000) throw new RuntimeException('Unexpected chart input');
            $series[] = ['department'=>chr(65+$i),'quantity'=>$value];
        }
        $values = array_column($series,'quantity');
        $count = count($values);
        $total = array_sum($values);
        foreach ($series as &$point) {
            $point['sharePercent'] = $total===0 ? null : round(100*$point['quantity']/$total,2);
        }
        unset($point);
        $payload['extras'] ??= [];
        if (!is_array($payload['extras']) || array_key_exists('chart',$payload['extras'])) throw new RuntimeException('Chart extras collision');
        $payload['extras']['chart'] = [
            'schema'=>'chart-lab.v1',
            'unit'=>'units',
            'series'=>$series,
            'statistics'=>[
                'count'=>$count,
                'total'=>$total,
                'average'=>$count===0 ? null : round($total/$count,2),
                'max'=>$count===0 ? null : max($values),
            ],
            'complete'=>$count===4,
        ];
        return $payload;
    }
}
