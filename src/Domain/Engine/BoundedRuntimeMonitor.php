<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

/** Bounded, passive, graph/revision-scoped sample storage. */
abstract class BoundedRuntimeMonitor implements RuntimeMonitorInterface
{
    protected array $buckets=[];
    protected array $sessions=[];
    private int $dropped=0;

    protected function __construct(
        protected readonly MonitorTelemetrySinkInterface $sink,
        protected readonly bool $lightweight,
        private readonly int $maxBuckets=256,
        private readonly int $maxSessions=4096,
    ) {
        self::positive($maxBuckets,4096);
        self::positive($maxSessions,65536);
    }

    protected static function positive(int $value,int $max=10000):void
    {
        if ($value<1 || $value>$max) { throw new \InvalidArgumentException('Invalid monitor capacity or sample count.'); }
    }

    protected static function finite(float $value,float $min=0.0,float $max=PHP_FLOAT_MAX):void
    {
        if (!is_finite($value)||$value<$min||$value>$max) { throw new \InvalidArgumentException('Invalid monitor threshold.'); }
    }

    protected static function percentiles(array $values):void
    {
        if (!array_is_list($values)||count($values)>10) { throw new \InvalidArgumentException('Invalid monitor percentiles.'); }
        foreach ($values as $value) {
            if (!is_int($value)&&!is_float($value)) { throw new \InvalidArgumentException('Invalid percentile.'); }
            self::finite((float)$value,0.0,1.0);
        }
    }

    final public function onEvent(string $eventName,array $payload):void
    {
        if (isset($payload['canonical_event']) && $payload['canonical_event']!==$eventName) { return; }
        if (str_starts_with($eventName,'EK:monitor.')) { return; }
        $scope=self::scope($payload);
        if ($scope===null) { return; }
        $this->process($eventName,$payload,$scope);
    }

    abstract protected function process(string $event,array $p,array $scope):void;

    protected static function scope(array $p):?array
    {
        $code=$p['graph_code'] ?? null;
        $version=$p['graph_version'] ?? '';
        if (!self::identifier($code)||($version!==''&&!self::identifier($version))) { return null; }
        return ['graph_code'=>$code,'graph_version'=>$version];
    }

    protected static function identifier(mixed $value):bool
    {
        return is_string($value)&&$value!==''&&strlen($value)<=128&&preg_match('//u',$value)===1
            &&preg_match('/[\x00-\x1f\x7f]/',$value)!==1;
    }

    protected static function node(array $p):?int
    {
        $value=$p['node_id'] ?? $p['node'] ?? null;
        return is_int($value)?$value:null;
    }

    protected static function edge(array $p):?int
    {
        $value=$p['edge_id'] ?? $p['edge'] ?? null;
        return is_int($value)?$value:null;
    }

    protected static function number(mixed $value):?float
    {
        return (is_int($value)||is_float($value))&&is_finite((float)$value)&&$value>=0 ? (float)$value:null;
    }

    protected static function key(array $labels):string
    {
        ksort($labels);
        return hash('sha256',serialize($labels));
    }

    protected function bucket(array $labels,array $initial=[]):?string
    {
        $key=self::key($labels);
        if (!isset($this->buckets[$key])) {
            if (count($this->buckets)>=$this->maxBuckets) { $this->drop();return null; }
            $this->buckets[$key]=['labels'=>$labels]+$initial;
        }
        return $key;
    }

    protected function sessionKey(array $scope,array $p):?string
    {
        $id=$p['session_id'] ?? null;
        return self::identifier($id)?self::key($scope+['session'=>$id]):null;
    }

    protected function track(string $key,array $data):bool
    {
        if (!isset($this->sessions[$key])&&count($this->sessions)>=$this->maxSessions) {
            $this->drop();return false;
        }
        $this->sessions[$key]=$data;
        return true;
    }

    protected function drop():void
    {
        if ($this->dropped<PHP_INT_MAX) { ++$this->dropped; }
    }

    protected static function push(array &$samples,mixed $value,int $limit):void
    {
        $samples[]=$value;
        if (count($samples)>$limit) { array_shift($samples); }
    }

    protected static function percentile(array $samples,float $p):float
    {
        sort($samples,SORT_NUMERIC);
        return (float)$samples[max(0,(int)ceil(count($samples)*$p)-1)];
    }

    protected function metric(string $name,float|int $value,array $labels):void
    {
        if (!is_finite((float)$value)) { return; }
        try { $this->sink->recordMetric($name,$value,$labels); } catch (\Throwable) {}
    }

    protected function alert(string $name,array $labels,array $data=[]):void
    {
        if ($this->lightweight) { return; }
        try { $this->sink->emitEvent($name,$labels+$data); } catch (\Throwable) {}
    }

    public function diagnostics():array
    {
        return ['buckets'=>count($this->buckets),'tracked_sessions'=>count($this->sessions),'dropped'=>$this->dropped];
    }

    public function flush():void
    {
        $this->buckets=[];$this->sessions=[];$this->dropped=0;
    }
}
