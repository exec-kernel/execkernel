<?php
declare(strict_types=1);

use ExecKernel\Domain\Engine\StopwatchInterface;
use ExecKernel\Domain\Engine\StopwatchRunningInterface;
use ExecKernel\Domain\Engine\NullStopwatch;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Session\SessionLockInterface;
use ExecKernel\Exception\DependencyFailureException;
use ExecKernel\Exception\SessionLockNotAcquiredException;
use ExecKernel\Exception\SessionPersistenceConflictException;
use ExecKernel\Exception\SessionPersistenceTimeoutException;
use ExecKernel\SessionStore\LockingSessionStore;
use ExecKernel\SessionStore\SessionPersistenceResult;
use ExecKernel\SessionStore\SessionStoreInterface;
use ExecKernel\SessionStore\TimeoutAwareSessionStore;
use ExecKernel\Observability\MetricsAdapterInterface;
use ExecKernel\Observability\RuntimeMetricNames;
use PHPUnit\Framework\TestCase;

final class PersistenceConfirmationAuditTest extends TestCase {
    private function state(int $node): SessionState {
        return new SessionState('1',$node,new Context(),new History([],[$node]),0,0,0,flowId:1);
    }
    private function inner(?\Throwable $error=null): AuditPersistenceStore {
        return new AuditPersistenceStore($this->state(1),$error);
    }
    private function clock(float ...$times): StopwatchInterface {
        return new class($times) implements StopwatchInterface {
            public function __construct(private array $times) {}
            public function start(): StopwatchRunningInterface {
                return new class($this->times) implements StopwatchRunningInterface {
                    public function __construct(private array $times) {}
                    public function elapsedMs(): float {
                        return count($this->times)>1?array_shift($this->times):$this->times[0];
                    }
                };
            }
        };
    }
    public function testConfirmedSlowSaveCannotBecomeStatelessOrFailure(): void {
        foreach ([false,true] as $fallback) {
            $inner=$this->inner();
            $store=new TimeoutAwareSessionStore($inner,$this->clock(0,21),statelessOnFailure:$fallback);
            $result=$store->save('id',$this->state(2));
            self::assertTrue($result->persisted);
            self::assertSame(2,$inner->load('id')->currentNodeId);
            self::assertSame(1,$inner->writes);
        }
    }
    public function testSlowReadStillReportsBudgetExceeded(): void {
        $inner=$this->inner();
        $store=new TimeoutAwareSessionStore($inner,$this->clock(0,21));
        $this->expectException(SessionPersistenceTimeoutException::class);
        $store->load('id');
    }
    public function testConfirmedSlowDeleteCannotBeReportedAsFailed(): void {
        $inner=$this->inner();
        $store=new TimeoutAwareSessionStore($inner,$this->clock(0,21));
        $store->delete('id');
        self::assertNull($inner->load('id'));
        self::assertSame(1,$inner->deletes);
    }
    public function testTimeoutBeforeWriteHasNoCommit(): void {
        $inner=$this->inner();
        $store=new TimeoutAwareSessionStore($inner,$this->clock(21));
        try {
            $store->save('id',$this->state(2));
            self::fail('Expected timeout');
        } catch(SessionPersistenceTimeoutException $e) {
            self::assertSame('EK-PERSIST-003',$e->ekCode);
        }
        self::assertSame(0,$inner->writes);
        self::assertSame(1,$inner->load('id')->currentNodeId);
    }
    public function testConflictsAndInnerTimeoutAreNotMaskedByFallback(): void {
        foreach ([new SessionPersistenceConflictException('id'),new SessionLockNotAcquiredException('id'),new SessionPersistenceTimeoutException('save',21,20,'id')] as $error) {
            foreach ([true,false] as $fallback) {
                $inner=$this->inner($error);
                $store=new TimeoutAwareSessionStore($inner,new NullStopwatch(),statelessOnFailure:$fallback);
                try {
                    $store->save('id',$this->state(2));
                    self::fail('Failure must not become fallback');
                } catch (\Throwable $actual) {
                    self::assertSame($error,$actual);
                }
                self::assertSame(1,$inner->load('id')->currentNodeId);
                self::assertSame(1,$inner->writes);
            }
        }
    }
    public function testDefaultMonotonicClockMeasuresSlowAcknowledgedWrite(): void {
        $inner=new AuditPersistenceStore($this->state(1),delayUs:30_000);
        $metrics=new class implements MetricsAdapterInterface {
            public array $histograms=[];
            public function incrementCounter(string $metricName,array $labels=[],int $amount=1): void {}
            public function observeHistogram(string $metricName,float $value,array $labels=[]): void { $this->histograms[$metricName][]=$value; }
            public function setGauge(string $metricName,float $value,array $labels=[]): void {}
        };
        $store=new TimeoutAwareSessionStore($inner,metricsCollector:$metrics);
        self::assertTrue($store->save('id',$this->state(2))->persisted);
        self::assertCount(1,$metrics->histograms[RuntimeMetricNames::SESSION_WRITE_TIME]);
        self::assertGreaterThan(20,$metrics->histograms[RuntimeMetricNames::SESSION_WRITE_TIME][0]);
        self::assertSame(2,$inner->load('id')->currentNodeId);
    }
    public function testInvalidClockCannotDisableBudgetBeforeWriting(): void {
        $inner=$this->inner();
        $store=new TimeoutAwareSessionStore($inner,$this->clock(NAN));
        try { $store->save('id',$this->state(2));self::fail('Invalid clock'); }
        catch(\UnexpectedValueException) {}
        self::assertSame(0,$inner->writes);
        self::assertSame(1,$inner->load('id')->currentNodeId);
    }
    public function testInvalidClockAfterConfirmedWriteDoesNotUndoConfirmation(): void {
        $inner=$this->inner();
        $store=new TimeoutAwareSessionStore($inner,$this->clock(0,NAN));
        self::assertTrue($store->save('id',$this->state(2))->persisted);
        self::assertSame(2,$inner->load('id')->currentNodeId);
    }
    public function testUnknownOutcomeDoesNotImplyRollbackOrRetry(): void {
        foreach ([false,true] as $fallback) {
            $inner=new class($this->state(1)) implements SessionStoreInterface {
                public int $writes=0;
                public function __construct(private SessionState $state) {}
                public function save(string $sessionId,SessionState $state): SessionPersistenceResult {
                    ++$this->writes;$this->state=$state;
                    throw new \RuntimeException('Acknowledgement lost');
                }
                public function load(string $sessionId): ?SessionState { return $this->state; }
                public function delete(string $sessionId): void {}
            };
            $store=new TimeoutAwareSessionStore($inner,new NullStopwatch(),statelessOnFailure:$fallback);
            if ($fallback) self::assertFalse($store->save('id',$this->state(2))->persisted);
            else {
                try { $store->save('id',$this->state(2));self::fail('Expected dependency failure'); }
                catch(DependencyFailureException $e) { self::assertSame('EK-SYS-002',$e->ekCode); }
            }
            self::assertSame(1,$inner->writes);
            self::assertSame(2,$inner->load('id')->currentNodeId);
        }
    }
    public function testLockedDeleteCannotRaceWithSave(): void {
        $inner=$this->inner();
        $lock=new class implements SessionLockInterface {
            public bool $held=true;
            public int $releases=0;
            public function acquire(string $sessionId): bool { if($this->held)return false; $this->held=true;return true; }
            public function release(string $sessionId): void { $this->held=false; ++$this->releases; }
        };
        $store=new LockingSessionStore($inner,$lock);
        try { $store->delete('id');self::fail('Expected lock rejection'); }
        catch(SessionLockNotAcquiredException $e) { self::assertSame('EK-LOCK-001',$e->ekCode); }
        self::assertSame(0,$inner->deletes);
        self::assertSame(0,$lock->releases);
        $lock->held=false;
        $store->delete('id');
        self::assertNull($inner->load('id'));
        self::assertSame(1,$lock->releases);
    }
}
final class AuditPersistenceStore implements SessionStoreInterface {
    public int $writes=0;
    public int $deletes=0;
    public function __construct(private ?SessionState $state,private ?\Throwable $error=null,private int $delayUs=0) {}
    public function save(string $sessionId,SessionState $state): SessionPersistenceResult {
        ++$this->writes;
        if($this->error!==null)throw $this->error;
        if($this->delayUs>0)usleep($this->delayUs);
        $this->state=$state;
        return SessionPersistenceResult::persisted($state);
    }
    public function load(string $sessionId): ?SessionState { return $this->state; }
    public function delete(string $sessionId): void { ++$this->deletes;$this->state=null; }
}
