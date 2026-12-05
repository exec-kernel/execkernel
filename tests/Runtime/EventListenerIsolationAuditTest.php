<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Infrastructure\EventBridge\InMemoryEventBridge;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventListenerIsolationAuditTest extends TestCase
{
    public static function scopes(): iterable
    {
        yield 'global'=>['global'];
        yield 'flow'=>['flow'];
        yield 'session'=>['session'];
    }

    private static function subscribe(FlowEventsDispatcher $d,string $scope,string $event,callable $listener): void
    {
        match ($scope) {
            'global'=>$d->on($event,$listener),
            'flow'=>$d->onFlow($event,42,$listener),
            'session'=>$d->onSession($event,'audit',$listener),
        };
    }

    #[DataProvider('scopes')]
    public function testThrowingObserverCannotPreventSuccessOrLaterListener(string $scope): void
    {
        $d=new FlowEventsDispatcher();
        $clock=FixedTimeProvider::fromTimestamp(1700000000);
        $e=new ExecKernel(new Navigator(new ConditionEvaluator([],$d,$clock),new CycleBreaker($d),$d),new PayloadBuilder(),$d,timeProvider:$clock);
        $g=(new ArrayGraphLoader([
            'graph_code'=>'listener-audit','graph_id'=>42,'root_node_id'=>1,
            'nodes'=>[['id'=>1,'is_terminal'=>false],['id'=>2,'is_terminal'=>true]],
            'edges'=>[['id'=>10,'from'=>1,'to'=>2]],
        ]))->load('listener-audit');
        $received=[];
        foreach (['engine.started','navigation.session.updated','runtime.node_visited'] as $name) {
            self::subscribe($d,$scope,$name,static fn()=>throw new RuntimeException('observer failed'));
            self::subscribe($d,$scope,$name,static function(array $p)use(&$received,$name){$received[]=$name;});
        }
        $start=$e->start($g,'es',sessionId:'audit');
        $snapshot=$start->state->toArray();
        $end=$e->choose($g,$start->state,10,'es',sessionId:'audit');
        self::assertSame(2,$end->state->currentNodeId);
        self::assertSame('terminal',$end->payload['type']);
        self::assertSame(['engine.started','navigation.session.updated','runtime.node_visited'],$received);
        self::assertSame($snapshot,$start->state->toArray());
    }

    #[DataProvider('scopes')]
    public function testObserverCannotRewriteArrayPayloadSeenByOtherListenersOrBridge(string $scope): void
    {
        $bridge=new InMemoryEventBridge();
        $d=new FlowEventsDispatcher($bridge);
        $name='runtime.node_visited';
        $later=null;
        self::subscribe($d,$scope,$name,static function(array &$p):void {
            $p['node']=99;
            $p['available_edges'][]=999;
            throw new Error('observer after mutation');
        });
        self::subscribe($d,$scope,$name,static function(array $p)use(&$later):void{$later=$p;});
        $d->startCapture();
        $d->dispatch($name,['node'=>2,'available_edges'=>[-10,0]],42,'audit',0);
        $captured=$d->stopCapture();
        self::assertSame(2,$later['node']);
        self::assertSame([-10,0],$later['available_edges']);
        self::assertSame($captured[0]['payload'],$later);
        self::assertCount(1,$bridge->events());
        self::assertSame(2,$bridge->events()[0]->data['node_id']);
        self::assertSame([-10,0],$bridge->events()[0]->data['available_edges']);
        self::assertSame(0,$bridge->events()[0]->timestamp);
    }
}
