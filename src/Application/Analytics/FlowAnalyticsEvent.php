<?php

declare(strict_types=1);

namespace ExecKernel\Application\Analytics;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use JsonException;

/**
 * Detached declarative FAE. This DTO neither publishes events nor certifies
 * confirmation, pseudonymization or the consumer's privacy policy.
 */
final class FlowAnalyticsEvent
{
    public readonly array $context;
    public readonly array $metadata;
    public readonly DateTimeImmutable $timestamp;

    public function __construct(
        public readonly string $sessionId,
        public readonly int $flowId,
        public readonly string $eventType,
        public readonly int $nodeId,
        public readonly ?int $edgeId,
        array $context,
        array $metadata,
        DateTimeImmutable $timestamp,
    ) {
        if(trim($sessionId)===''||preg_match('//u',$sessionId)!==1
            ||preg_match('/[\x00-\x1f\x7f]/',$sessionId)===1)
            throw new InvalidArgumentException('Invalid FAE session identifier.');
        if(!in_array($eventType,['flow_start','node_view','edge_visible','edge_selected','flow_end','flow_abandon'],true))
            throw new InvalidArgumentException('Unknown FAE event type.');
        $requiresEdge=in_array($eventType,['edge_visible','edge_selected'],true);
        if($requiresEdge!==($edgeId!==null))throw new InvalidArgumentException('Invalid FAE edge identity.');
        $this->context=self::map($context);
        $this->metadata=self::map($metadata);
        foreach(['label','graphCode'] as $key){
            if(array_key_exists($key,$this->metadata)&&!is_string($this->metadata[$key]))
                throw new InvalidArgumentException('Invalid FAE metadata field.');
        }
        $this->timestamp=DateTimeImmutable::createFromInterface($timestamp);
        $year=$this->timestamp->format('Y');
        if(preg_match('/^[0-9]{4}$/D',$year)!==1||$year==='0000'
            ||$this->timestamp->getOffset()%60!==0||abs($this->timestamp->getOffset())>=86400)
            throw new InvalidArgumentException('FAE timestamp not representable as RFC3339.');
    }

    private static function map(array $value):array
    {
        foreach($value as $key=>$_)if(!is_string($key))throw new InvalidArgumentException('FAE map requires string keys.');
        $copy=self::copy($value,0);
        try{json_encode((object)$copy,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);}
        catch(JsonException){throw new InvalidArgumentException('Invalid FAE JSON data.');}
        return $copy;
    }

    private static function copy(array $value,int $depth):array
    {
        // Bound recursion even when a caller supplies a cyclic PHP reference.
        if($depth>=510)throw new InvalidArgumentException('FAE data nesting exceeds JSON limit.');
        $copy=[];
        foreach($value as $key=>$item){
            if(is_array($item))$copy[$key]=self::copy($item,$depth+1);
            elseif(is_scalar($item)||$item===null)$copy[$key]=$item;
            else throw new InvalidArgumentException('FAE data must be declarative JSON.');
        }
        return $copy;
    }

    /** Wire-ready array envelope; each map is an independent JSON object. */
    public function toArray():array
    {
        $timestamp=$this->timestamp->format('u')==='000000'
            ?$this->timestamp->format(DateTimeInterface::RFC3339)
            :$this->timestamp->format('Y-m-d\TH:i:s.uP');
        return [
            'sessionId'=>$this->sessionId,
            'flowId'=>$this->flowId,
            'eventType'=>$this->eventType,
            'nodeId'=>$this->nodeId,
            'edgeId'=>$this->edgeId,
            'context'=>(object)$this->context,
            'metadata'=>(object)$this->metadata,
            'timestamp'=>$timestamp,
        ];
    }
}
