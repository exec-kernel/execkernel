<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

/** Bounded in-process delivery limiter. Event timestamps never control quota. */
final class RateLimitedErrorTelemetryEmitter implements ErrorTelemetryEmitterInterface
{
    private const DEFAULT_WINDOW_SECONDS=5;
    private const DEFAULT_MAX_PER_SESSION=50;
    private const DEFAULT_MIN_SEVERITY='RULE_FAILURE';
    private const RANKS=['INFO'=>1,'WARNING'=>2,'RULE_FAILURE'=>3,'BLOCKER'=>4,'FATAL'=>5];

    private static ?\WeakMap $shared=null;
    private \Closure $clock;
    private ?\Closure $failureObserver;
    private array $lastEmittedAt=[];
    private array $sessionBuckets=[];
    private ?int $lastClock=null;
    private ?int $lastSweep=null;
    private ?int $minSeverityRank=null;
    private ?array $allowedSeverities=null;
    private bool $delivering=false;
    private array $statistics=['attempted'=>0,'suppressed_duplicate'=>0,'suppressed_quota'=>0,
        'suppressed_severity'=>0,'suppressed_capacity'=>0,'suppressed_invalid_identity'=>0,'suppressed_reentrant'=>0,'failed'=>0];

    public function __construct(
        private readonly ErrorTelemetryEmitterInterface $inner,
        private readonly int $windowSeconds=self::DEFAULT_WINDOW_SECONDS,
        private readonly int $maxPerSession=self::DEFAULT_MAX_PER_SESSION,
        private bool $debug=false,
        ?callable $clock=null,
        ?string $minSeverity=self::DEFAULT_MIN_SEVERITY,
        ?array $allowedSeverities=null,
        private readonly int $maxBuckets=4096,
        private readonly int $maxFingerprints=8192,
        ?callable $failureObserver=null,
    ) {
        if ($windowSeconds<1 || $maxPerSession<0 || $maxBuckets<1 || $maxFingerprints<1) {
            throw new \InvalidArgumentException('Invalid error telemetry limits.');
        }
        // Injected clock returns seconds of delivery time, not event time.
        $this->clock=$clock===null ? static fn():int => intdiv(hrtime(true),1_000_000_000) : \Closure::fromCallable($clock);
        $this->failureObserver=$failureObserver===null ? null : \Closure::fromCallable($failureObserver);
        $this->setSeverityPolicy($minSeverity,$allowedSeverities);
    }

    public static function wrap(
        ?ErrorTelemetryEmitterInterface $emitter,
        bool $debug=false,
        int $windowSeconds=self::DEFAULT_WINDOW_SECONDS,
        int $maxPerSession=self::DEFAULT_MAX_PER_SESSION,
        ?callable $clock=null,
        ?string $minSeverity=self::DEFAULT_MIN_SEVERITY,
        ?array $allowedSeverities=null,
    ): ErrorTelemetryEmitterInterface {
        if ($emitter===null || $emitter instanceof NullErrorTelemetryEmitter) {
            return $emitter ?? new NullErrorTelemetryEmitter();
        }
        if ($emitter instanceof self) { return $emitter; } // preserve explicit configuration
        // Default direct composition shares the same limiter for an emitter.
        if (func_num_args()===1) {
            self::$shared??=new \WeakMap();
            $existing=(self::$shared[$emitter] ?? null)?->get();
            if ($existing!==null) { return $existing; }
            $result=new self($emitter);
            self::$shared[$emitter]=\WeakReference::create($result);
            return $result;
        }
        return new self($emitter,$windowSeconds,$maxPerSession,$debug,$clock,$minSeverity,$allowedSeverities);
    }

    public function setDebug(bool $debug):void { $this->debug=$debug; }

    public function setSeverityPolicy(?string $minSeverity,?array $allowedSeverities=null):void
    {
        $rank=null;
        if ($minSeverity!==null) {
            $normalized=ErrorTelemetrySeverityMapper::normalize($minSeverity);
            if ($normalized===null) { throw new \InvalidArgumentException('Invalid minimum error severity.'); }
            $rank=self::RANKS[$normalized];
        }
        $allowed=null;
        if ($allowedSeverities!==null) {
            if (!array_is_list($allowedSeverities)) { throw new \InvalidArgumentException('Invalid severity list.'); }
            $allowed=[];
            foreach ($allowedSeverities as $value) {
                $severity=ErrorTelemetrySeverityMapper::normalize($value);
                if ($severity===null) { throw new \InvalidArgumentException('Invalid allowed error severity.'); }
                $allowed[$severity]=true;
            }
        }
        // An explicit empty list rejects all severities, not all filters.
        $this->minSeverityRank=$rank;
        $this->allowedSeverities=$allowed;
    }

    public function statistics():array
    {
        return $this->statistics+['buckets'=>count($this->sessionBuckets),'fingerprints'=>count($this->lastEmittedAt)];
    }

    private function increment(string $key):void
    {
        if ($this->statistics[$key]<PHP_INT_MAX) { ++$this->statistics[$key]; }
    }

    public function emit(array $event):void
    {
        if ($this->delivering) { $this->increment('suppressed_reentrant');return; }
        $this->delivering=true;
        try {
            $raw=$event;
            $event=ErrorTelemetrySanitizer::sanitizeEvent($event);
            foreach (['graph_code','graph_version','session_id'] as $key) {
                if (isset($raw[$key])&&!isset($event[$key])) {
                    $this->increment('suppressed_invalid_identity');return;
                }
            }
            if (!$this->debug) {
                $severity=$event['severity'];
                if ($this->allowedSeverities!==null ? !isset($this->allowedSeverities[$severity])
                    : ($this->minSeverityRank!==null && self::RANKS[$severity]<$this->minSeverityRank)) {
                    $this->increment('suppressed_severity');return;
                }
                $now=($this->clock)();
                if (!is_int($now)) { throw new \UnexpectedValueException('Invalid telemetry clock.'); }
                $now=$this->lastClock===null?$now:max($this->lastClock,$now);
                $this->lastClock=$now;
                $this->sweep($now);
                $bucket=hash('sha256',serialize([
                    $event['graph_code'] ?? null,$event['graph_version'] ?? null,
                    // Unknown graph identity is not inferred from numeric ID.
                    isset($event['graph_code'])?null:($event['flow_id'] ?? null),
                    $event['session_id'] ?? null,
                ]));
                $fingerprint=hash('sha256',serialize([
                    $bucket,$event['error_code'],$severity,$event['node_id'] ?? null,$event['edge_id'] ?? null,
                ]));
                if (isset($this->lastEmittedAt[$fingerprint]) && !$this->elapsed($now,$this->lastEmittedAt[$fingerprint])) {
                    $this->increment('suppressed_duplicate');return;
                }
                $count=$this->sessionBuckets[$bucket]['count'] ?? 0;
                if ($this->maxPerSession>0 && $count>=$this->maxPerSession) {
                    $this->increment('suppressed_quota');return;
                }
                if ((!isset($this->lastEmittedAt[$fingerprint])&&count($this->lastEmittedAt)>=$this->maxFingerprints)
                    || ($this->maxPerSession>0&&!isset($this->sessionBuckets[$bucket])&&count($this->sessionBuckets)>=$this->maxBuckets)) {
                    $this->increment('suppressed_capacity');return;
                }
                // Reserve before delivery. Failed or reentrant sinks cannot
                // create unbounded retries by throwing or calling us again.
                $this->lastEmittedAt[$fingerprint]=$now;
                if ($this->maxPerSession>0) {
                    $this->sessionBuckets[$bucket]=['start'=>$this->sessionBuckets[$bucket]['start'] ?? $now,'count'=>$count+1];
                }
            }
            $this->increment('attempted');
            $this->inner->emit($event);
        } catch (\Throwable $failure) {
            $this->increment('failed');
            if ($this->failureObserver!==null) {
                try { ($this->failureObserver)(['channel'=>'error_telemetry','exception'=>$failure::class]); }
                catch (\Throwable) {}
            }
        } finally {
            $this->delivering=false;
        }
    }

    private function elapsed(int $now,int $then):bool
    {
        $difference=$now-$then;
        return !is_int($difference) || $difference >= $this->windowSeconds;
    }

    private function sweep(int $now):void
    {
        if ($this->lastSweep===$now) { return; }
        $this->lastSweep=$now;
        foreach ($this->lastEmittedAt as $key=>$at) {
            if ($this->elapsed($now,$at)) { unset($this->lastEmittedAt[$key]); }
        }
        foreach ($this->sessionBuckets as $key=>$bucket) {
            if ($this->elapsed($now,$bucket['start'])) { unset($this->sessionBuckets[$key]); }
        }
    }
}
