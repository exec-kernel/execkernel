<?php
declare(strict_types=1);

use ExecKernel\Application\Analytics\FlowAnalyticsEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AnalyticsContractAuditTest extends TestCase
{
    private function event(array $changes=[]):FlowAnalyticsEvent{
        $args=array_replace(['sessionId'=>'fixture-pseudonym','flowId'=>0,'eventType'=>'edge_selected','nodeId'=>-3,'edgeId'=>0,
            'context'=>[],'metadata'=>[],'timestamp'=>new DateTimeImmutable('2025-01-01T12:00:00.123456+00:00')],$changes);
        return new FlowAnalyticsEvent(...$args);
    }
    public static function invalidEvents():iterable{
        foreach([
            'empty session'=>['sessionId'=>''],'blank session'=>['sessionId'=>'  '],
            'control session'=>['sessionId'=>"id\n"],'invalid utf8'=>['sessionId'=>"\xff"],
            'unknown type'=>['eventType'=>'navigation.start'],'missing selected edge'=>['edgeId'=>null],
            'missing visible edge'=>['eventType'=>'edge_visible','edgeId'=>null],
            'unexpected edge'=>['eventType'=>'flow_end'],'context list'=>['context'=>[1,2]],
            'metadata list'=>['metadata'=>['a']],'label type'=>['metadata'=>['label'=>1]],
            'graph code type'=>['metadata'=>['graphCode'=>null]],
            'nonfinite'=>['context'=>['x'=>INF]],'invalid text'=>['context'=>['x'=>"\xff"]],
            'object'=>['context'=>['x'=>new stdClass()]],'year overflow'=>['timestamp'=>new DateTimeImmutable('+10000-01-01T00:00:00Z')],
            'offset seconds'=>['timestamp'=>new DateTimeImmutable('1900-01-01T00:00:00',new DateTimeZone('Europe/Paris'))],
        ] as $name=>$changes)yield $name=>[$changes];
    }
    #[DataProvider('invalidEvents')]
    public function testInvalidEventRejectedBeforeEmission(array $changes):void{
        $this->expectException(InvalidArgumentException::class);
        $this->event($changes);
    }
    public function testEventDetachesReferencesAndDoesNotInvokeObjects():void{
        $v=1.0;$label='Continue';$context=['v'=>&$v,'nested'=>['v'=>&$v]];
        $event=$this->event(['context'=>$context,'metadata'=>['label'=>&$label]]);
        $v=2.0;$label='Changed';
        self::assertSame(1.0,$event->context['v']);self::assertSame(1.0,$event->context['nested']['v']);
        self::assertSame('Continue',$event->metadata['label']);
        $wire=$event->toArray();$wire['metadata']->label='Other';
        self::assertSame('Continue',$event->toArray()['metadata']->label);
        $called=false;
        $obj=new class($called) implements JsonSerializable{
            public function __construct(private bool &$called){}
            public function jsonSerialize():mixed{$this->called=true;return 1;}
        };
        try{$this->event(['context'=>['object'=>$obj]]);self::fail('Object accepted');}
        catch(InvalidArgumentException){self::assertFalse($called);}
        $recursive=[];$recursive['self']=&$recursive;
        $this->expectException(InvalidArgumentException::class);$this->event(['context'=>$recursive]);
    }
    public function testWireMapsAndTimestampAreExact():void{
        $event=$this->event();$wire=$event->toArray();
        self::assertInstanceOf(stdClass::class,$wire['context']);self::assertInstanceOf(stdClass::class,$wire['metadata']);
        self::assertSame('2025-01-01T12:00:00.123456+00:00',$wire['timestamp']);
        $decoded=json_decode(json_encode($wire,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
        self::assertInstanceOf(stdClass::class,$decoded->context);self::assertSame(0,$decoded->flowId);self::assertSame(-3,$decoded->nodeId);self::assertSame(0,$decoded->edgeId);
        $event=$this->event(['eventType'=>'flow_abandon','edgeId'=>null,'context'=>['number'=>1.0,'list'=>[1,false,null]],'metadata'=>['graphCode'=>'fixture']]);
        self::assertSame(1.0,json_decode(json_encode($event->toArray(),JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION),true)['context']['number']);
    }
    public function testCanonicalSchemaCopiesAreIdentical():void{
        $root=dirname(__DIR__,2);
        $canonical=file_get_contents($root.'/resources/schemas/execkernel_analytics_event_schema.json');
        foreach(['/Application/sdk/js/src/analytics/execkernel_analytics_event_schema.json','/Application/sdk/php/resources/analytics/execkernel_analytics_event_schema.json'] as $copy)
            self::assertSame($canonical,file_get_contents($root.$copy));
        self::assertSame('object',json_decode($canonical,true,512,JSON_THROW_ON_ERROR)['properties']['context']['type']);
    }

    public function testDocumentedProjectionUsesOnlyConfirmedResultFields():void{
        require_once dirname(__DIR__,2).'/examples/confirmed-fae.php';
        $e=['event_phase'=>'result','canonical_event'=>'engine.transitioned','session_id'=>'raw-session',
            'graph_code'=>'fixture','flow_id'=>0,'timestamp'=>1700000000,'from_node'=>-3,'edge'=>0,
            'context'=>['private'=>'secret-fixture'],'session'=>['context'=>['private'=>'secret-fixture']]];
        $result=exampleConfirmedFae('engine.transitioned',$e,'pseudonym');
        self::assertNotNull($result);
        self::assertSame(0,$result->flowId);self::assertSame(0,$result->edgeId);self::assertSame(-3,$result->nodeId);
        self::assertSame('pseudonym',$result->sessionId);self::assertSame([],$result->context);
        self::assertSame(['graphCode'=>'fixture'],$result->metadata);
        self::assertStringNotContainsString('raw-session',json_encode($result->toArray(),JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('secret-fixture',json_encode($result->toArray(),JSON_THROW_ON_ERROR));
        foreach(['flow_id','timestamp','graph_code','session_id','from_node','edge','event_phase','canonical_event'] as $key){
            $bad=$e;unset($bad[$key]);self::assertNull(exampleConfirmedFae('engine.transitioned',$bad,'pseudonym'));
        }
        self::assertNull(exampleConfirmedFae('navigation.start',array_replace($e,['event_phase'=>'diagnostic','canonical_event'=>'navigation.start']),'pseudonym'));
    }

}
