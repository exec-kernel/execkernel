<?php
declare(strict_types=1);

namespace Showcase\WebhookLab;

use ExecKernel\Domain\Engine\{EngineResult,RuntimeEventBatch};
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\{Context,SessionState};
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Loader\{ArrayGraphLoader,GraphChecksumCalculator};
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;
use ExecKernel\Infrastructure\Webhooks\WebhookTransportInterface;
use ExecKernel\SessionStore\{HashStateVersioning,SessionStatePersistenceSerializer};
use PDO;
use RuntimeException;
use Showcase\Infrastructure\VisitorStore;
use Throwable;

final class Problem extends RuntimeException
{
    public function __construct(public readonly int $status,public readonly string $error,public readonly ?string $ekCode=null)
    { parent::__construct($error); }
}

/**
 * Real local SDK runtime with deferred result events. Persist the transition
 * first, then consume the batch exactly once in this process. A crash between
 * these boundaries leaves an explicitly unconfirmed receipt, never a replay.
 */
final class WebhookLabService
{
    private const CODE='webhook-lab';
    private const NODES=[10,20,90];
    private const EDGES=[101,201];
    private const PRODUCTS=['monitor-27','keyboard','mouse'];
    private const WAREHOUSES=['valencia','madrid','barcelona'];
    private const PRIORITIES=['standard','urgent'];
    private PDO $db;
    private VisitorStore $visitors;
    private Graph $graph;
    private string $checksum;
    private string $digest;
    private string $sourceJson;
    private array $definition;
    private SessionStatePersistenceSerializer $serializer;
    private \Closure $beforeCommit;
    private \Closure $newDelivery;

    public function __construct(string $dataDir,string $root,?callable $beforeCommit=null,?callable $newDelivery=null)
    {
        $raw=file_get_contents($root.'/graphs/webhook-lab.v1.json');
        if($raw===false)throw new RuntimeException('Missing graph');
        $this->sourceJson=$raw;
        $this->definition=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        $this->graph=(new ArrayGraphLoader($this->definition,compatibilityMode:CompatibilityMode::STRICT))->load(self::CODE);
        if($this->graph->graphId!==62107||$this->graph->graphVersion!=='1.0.0'||$this->graph->rootNodeId!==10
            ||array_keys($this->graph->nodesById)!==self::NODES||array_keys($this->graph->edgesById)!==self::EDGES
            ||$this->graph->graphWebhooks!==[]||$this->graph->webhooksByEdge!==[]
            ||($this->graph->webhooksByNode[90]??null)!==[['url'=>Delivery::URL,'events'=>[Delivery::EVENT],'secret'=>null]]
            ||array_keys(array_filter($this->graph->webhooksByNode))!==[90]
            ||array_filter($this->graph->conditionsByEdge)!==[]||array_filter($this->graph->outputsByNode)!==[]
        )throw new RuntimeException('Unexpected fixed graph');
        foreach(self::EDGES as $i=>$id){
            $edge=$this->graph->edgesById[$id];
            if($edge->fromNode!==self::NODES[$i]||$edge->toNode!==self::NODES[$i+1])throw new RuntimeException('Unexpected fixed topology');
        }
        $this->checksum=GraphChecksumCalculator::calculate($this->graph);
        $this->digest=hash('sha256',$raw);
        $this->serializer=new SessionStatePersistenceSerializer();
        $this->beforeCommit=$beforeCommit===null?static fn()=>null:\Closure::fromCallable($beforeCommit);
        $this->newDelivery=$newDelivery===null?static fn()=>new Delivery():\Closure::fromCallable($newDelivery);
        $this->db=new PDO('sqlite:'.$dataDir.'/workspace.sqlite');
        $this->visitors=new VisitorStore($this->db,Delivery::TTL);
        $this->db->exec('CREATE TABLE IF NOT EXISTS webhook_lab_runs (
            owner_hash TEXT PRIMARY KEY REFERENCES visitors(token_hash) ON DELETE CASCADE,
            handle TEXT NOT NULL UNIQUE, definition_digest TEXT NOT NULL,
            state_json TEXT NOT NULL, revision TEXT NOT NULL,
            delivery_json TEXT NOT NULL, delivery_digest TEXT NOT NULL
        )');
    }

    private function query(string $sql,array $params=[]):\PDOStatement
    { $q=$this->db->prepare($sql);$q->execute($params);return $q; }
    private function tx(callable $fn):mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try{$value=$fn();($this->beforeCommit)();$this->db->exec('COMMIT');return $value;}
        catch(Throwable $e){try{$this->db->exec('ROLLBACK');}catch(Throwable){}throw $e;}
    }
    private static function json(array $v):string
    {return json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);}
    public function health():void{$this->visitors->health();}
    public function workspace(?string $token):array{return $this->visitors->open($token);}
    private function owner(?string $token,?string $workspaceId=null):array
    {
        if($token===null||!preg_match('/^[a-f0-9]{64}$/D',$token))throw new Problem(409,'workspace_required');
        $hash=hash('sha256',$token);
        $row=$this->query('SELECT workspace_id FROM visitors WHERE token_hash=? AND expires_at>?',[$hash,time()])->fetch(PDO::FETCH_ASSOC);
        if($row===false)throw new Problem(409,'workspace_required');
        if($workspaceId!==null&&!hash_equals($row['workspace_id'],$workspaceId))throw new Problem(409,'workspace_changed');
        return ['hash'=>$hash,'id'=>$row['workspace_id']];
    }
    private function row(string $owner):?array
    {
        $r=$this->query('SELECT * FROM webhook_lab_runs WHERE owner_hash=?',[$owner])->fetch(PDO::FETCH_ASSOC);
        return $r===false?null:$r;
    }
    private function requireRun(array $owner,string $handle,string $revision):array
    {
        $r=$this->row($owner['hash']);
        if($r===null||!hash_equals($r['handle'],$handle))throw new Problem(404,'run_not_found');
        if(!hash_equals($r['revision'],$revision))throw new Problem(409,'stale_revision');
        return $r;
    }

    private static function candidate(int $node,array $values):array
    {
        if($node===10){
            if(count($values)!==2||!in_array($values['product']??null,self::PRODUCTS,true)
                ||!is_int($values['quantity']??null)||$values['quantity']<1||$values['quantity']>100)
                throw new Problem(400,'invalid_product_details');
            return ['product'=>$values['product'],'quantity'=>$values['quantity']];
        }
        if($node===20){
            if(count($values)!==2||!in_array($values['warehouse']??null,self::WAREHOUSES,true)
                ||!in_array($values['priority']??null,self::PRIORITIES,true))
                throw new Problem(400,'invalid_dispatch_details');
            return ['warehouse'=>$values['warehouse'],'priority'=>$values['priority']];
        }
        throw new Problem(409,'run_terminal');
    }
    private static function validContext(array $v,int $node):bool
    {
        try{
            if($node===10)return $v===[];
            if($node===20)return $v===self::candidate(10,$v);
            if($node===90)return $v===array_merge(self::candidate(10,array_slice($v,0,2,true)),self::candidate(20,array_slice($v,2,2,true)));
        }catch(Problem){}
        return false;
    }
    private function revision(SessionState $state,string $handle):string
    {
        return (new HashStateVersioning(new InMemorySessionStore(),$handle))->hash($state)??throw new RuntimeException('Missing state hash');
    }
    private function snapshot(SessionState $state):string
    {
        return self::json($this->serializer->serialize($state,graphCode:self::CODE,engineVersion:'1.0.0'));
    }
    private function setDelivery(array $row,array $delivery):array
    {
        $row['delivery_json']=self::json($delivery);
        $row['delivery_digest']=hash('sha256',$row['revision'].':'.$row['delivery_json']);
        return $row;
    }
    private function receipt(array $row,SessionState $state):array
    {
        $v=json_decode($row['delivery_json'],true,16,JSON_THROW_ON_ERROR);
        if(!hash_equals($row['delivery_digest'],hash('sha256',$row['revision'].':'.$row['delivery_json']))
            ||!is_array($v)||array_keys($v)!==array_keys(Delivery::initial()))throw new RuntimeException('Invalid receipt integrity');
        if($state->currentNodeId!==90){
            if($v!==Delivery::initial())throw new RuntimeException('Premature receipt');
            return $v;
        }
        if($v===Delivery::initial('unconfirmed'))return $v;
        if(!in_array($v['status'],['unconfirmed','received','rejected'],true)||$v['attemptsObserved']!==1
            ||!is_array($v['request'])||array_keys($v['request'])!==['method','url','contentType','body']
            ||$v['request']['method']!=='POST'||$v['request']['url']!==Delivery::URL||$v['request']['contentType']!=='application/json'
            ||!is_string($v['request']['body'])||strlen($v['request']['body'])>8192)throw new RuntimeException('Invalid delivery');
        $body=json_decode($v['request']['body'],true,16,JSON_THROW_ON_ERROR);
        if(!is_array($body)||($body['event']??null)!==Delivery::EVENT||($body['version']??null)!=='1.0'
            ||($body['graph']??null)!==self::CODE||($body['graph_version']??null)!==$this->graph->graphVersion
            ||($body['session_id']??null)!==$row['handle']||($body['node_id']??null)!==90||($body['context_scope']??null)!=='result'
            ||($body['context']??null)!==$state->context->toArray()||($body['outputs']??null)!==[]
            ||!is_string($body['delivery_id']??null)||!preg_match('/^[a-f0-9]{64}$/D',$body['delivery_id'])
            ||!is_string($body['event_id']??null)||!preg_match('/^[a-f0-9]{64}$/D',$body['event_id'])
        )throw new RuntimeException('Receipt does not match committed execution');
        if($v['httpStatus']!==null&&(!is_int($v['httpStatus'])||$v['httpStatus']<100||$v['httpStatus']>599))throw new RuntimeException('Invalid HTTP status');
        if($v['status']==='received'){
            if($v['httpStatus']!==200||$v['receivedBody']!==$v['request']['body'])throw new RuntimeException('Unverified receipt');
        }elseif($v['receivedBody']!==null||($v['status']==='rejected'&&($v['httpStatus']===null||($v['httpStatus']>=200&&$v['httpStatus']<300))))throw new RuntimeException('Invalid receipt status');
        return $v;
    }
    private function hydrate(array $row):SessionState
    {
        if(!hash_equals($row['definition_digest'],$this->digest))throw new Problem(503,'definition_changed');
        try{
            $state=$this->serializer->deserialize($this->serializer->decode($row['state_json']));
            $i=array_search($state->currentNodeId,self::NODES,true);
            $h=$state->history->toArray();
            if($i===false||$state->graphCode!==self::CODE||$state->flowId!==$this->graph->graphId
                ||$state->graphVersion!==$this->graph->graphVersion||$state->dslVersion!==$this->graph->dslVersion
                ||$h['nodes']!==array_slice(self::NODES,0,$i+1)||$h['edges']!==array_slice(self::EDGES,0,$i)
                ||!self::validContext($state->context->toArray(),$state->currentNodeId)
                ||!hash_equals($row['revision'],$this->revision($state,$row['handle'])))throw new RuntimeException('Invalid snapshot');
            $this->receipt($row,$state);
            return $state;
        }catch(Throwable){throw new Problem(503,'run_reconciliation_required');}
    }
    private function view(array $row,SessionState $state,array $payload,string $workspace,string $lang):array
    {
        $terminal=$state->currentNodeId===90;
        if(($payload['node_id']??null)!==$state->currentNodeId||($payload['type']??null)!==($terminal?'terminal':'node')
            ||($payload['outputs']??[])!==[])throw new RuntimeException('Unexpected engine payload');
        return ['workspaceId'=>$workspace,'runId'=>$row['handle'],'revision'=>$row['revision'],
            'graphCode'=>self::CODE,'graphRevision'=>$this->graph->graphVersion,'definitionChecksum'=>$this->checksum,'lang'=>$lang,
            'state'=>['nodeId'=>$state->currentNodeId,'isTerminal'=>$terminal,'history'=>$state->history->toArray(),'context'=>$state->context->toArray()],
            'payload'=>['nodeId'=>$payload['node_id'],'title'=>$payload['title'],'subtitle'=>$payload['subtitle'],'description'=>$payload['description'],
                'extras'=>$payload['extras'],'type'=>$payload['type'],'edges'=>$payload['edges']??[],'outputs'=>$payload['outputs']??[]],
            'delivery'=>$this->receipt($row,$state)];
    }
    private function restore(array $row,SessionState $state,string $lang):array
    {
        // No webhook listener on read. Resume itself is not a new terminal event.
        $r=(new ExecKernelFactory())->build(sessionTtlSeconds:Delivery::TTL)->resume($this->graph,$state,$lang,sessionId:$row['handle'],deferEvents:true);
        $r->eventBatch?->discard();
        if($r->state->toArray()!==$state->toArray())throw new Problem(503,'run_reconciliation_required');
        return $r->payload;
    }
    public function definition():array
    {
        $metadata=[];$labels=[];$nodes=[];$edges=[];
        foreach($this->graph->nodesById as $n)$nodes[]=['id'=>$n->id,'isTerminal'=>$n->isTerminal];
        foreach($this->graph->edgesById as $e)$edges[]=['id'=>$e->id,'fromNode'=>$e->fromNode,'toNode'=>$e->toNode];
        foreach($this->graph->metadataByNode as $byLang)foreach($byLang as $m)$metadata[]=['nodeId'=>$m->nodeId,'lang'=>$m->lang,'title'=>$m->title,'subtitle'=>$m->subtitle,'description'=>$m->description,'extras'=>$m->extras];
        foreach($this->graph->labelsByEdge as $byLang)foreach($byLang as $l)$labels[]=['edgeId'=>$l->edgeId,'lang'=>$l->lang,'text'=>$l->text,'description'=>$l->description];
        return ['graphCode'=>self::CODE,'graphRevision'=>$this->graph->graphVersion,'checksum'=>$this->checksum,
            'rootNodeId'=>$this->graph->rootNodeId,'nodes'=>$nodes,'edges'=>$edges,'metadata'=>$metadata,'labels'=>$labels,'conditions'=>[],
            'initialContext'=>[],'webhook'=>['nodeId'=>90,'event'=>Delivery::EVENT,'url'=>Delivery::URL]];
    }
    public function source():array
    {
        return ['graphCode'=>self::CODE,'graphRevision'=>$this->graph->graphVersion,'checksum'=>$this->checksum,
            'json'=>$this->sourceJson,'dsl'=>(new FlowDslExporter())->export($this->graph)];
    }
    private function fresh(array $owner,string $lang):array
    {
        $row=['handle'=>bin2hex(random_bytes(16)),'definition_digest'=>$this->digest];
        $r=(new ExecKernelFactory())->build(sessionTtlSeconds:Delivery::TTL)->start($this->graph,$lang,new Context([]),sessionId:$row['handle'],deferEvents:true);
        $r->eventBatch?->discard(); // No terminal subscription at the root.
        $row['revision']=$this->revision($r->state,$row['handle']);
        $row=$this->setDelivery($row,Delivery::initial());
        $this->query('INSERT INTO webhook_lab_runs VALUES(?,?,?,?,?,?,?)',[$owner['hash'],$row['handle'],$row['definition_digest'],$this->snapshot($r->state),$row['revision'],$row['delivery_json'],$row['delivery_digest']]);
        return $this->view($row,$r->state,$r->payload,$owner['id'],$lang);
    }
    public function start(?string $token,string $workspaceId,string $lang):array
    {
        return $this->tx(function()use($token,$workspaceId,$lang){
            $owner=$this->owner($token,$workspaceId);$row=$this->row($owner['hash']);
            if($row===null)return $this->fresh($owner,$lang);
            $state=$this->hydrate($row);
            return $this->view($row,$state,$this->restore($row,$state,$lang),$owner['id'],$lang);
        });
    }
    public function read(?string $token,string $lang):?array
    {
        $owner=$this->owner($token);$row=$this->row($owner['hash']);if($row===null)return null;
        $state=$this->hydrate($row);return $this->view($row,$state,$this->restore($row,$state,$lang),$owner['id'],$lang);
    }
    public function choose(?string $token,string $workspaceId,string $handle,string $revision,int $edgeId,string $lang,array $values):array
    {
        $delivery=($this->newDelivery)();
        if(!$delivery instanceof Delivery)throw new RuntimeException('Invalid delivery adapter');
        $batch=null;
        try{
            $saved=$this->tx(function()use($token,$workspaceId,$handle,$revision,$edgeId,$lang,$values,$delivery,&$batch){
                $owner=$this->owner($token,$workspaceId);$row=$this->requireRun($owner,$handle,$revision);$state=$this->hydrate($row);
                if($state->currentNodeId===90)throw new Problem(409,'run_terminal');
                $i=array_search($state->currentNodeId,self::NODES,true);
                if(self::EDGES[$i]!==$edgeId)throw new Problem(400,'invalid_edge');
                $candidate=self::candidate($state->currentNodeId,$values);
                $r=$delivery->engine($this->graph)->choose($this->graph,$state,$edgeId,$lang,new Context($candidate),sessionId:$handle,deferEvents:true);
                $batch=$r->eventBatch;
                if(!$batch instanceof RuntimeEventBatch||$r->state->currentNodeId!==self::NODES[$i+1]
                    ||$r->state->context->toArray()!==array_merge($state->context->toArray(),$candidate)
                    ||!self::validContext($r->state->context->toArray(),$r->state->currentNodeId))throw new RuntimeException('Unexpected transition');
                $row['revision']=$this->revision($r->state,$handle);
                $row=$this->setDelivery($row,Delivery::initial($r->state->currentNodeId===90?'unconfirmed':'not_triggered'));
                $this->query('UPDATE webhook_lab_runs SET state_json=?,revision=?,delivery_json=?,delivery_digest=? WHERE handle=?',[$this->snapshot($r->state),$row['revision'],$row['delivery_json'],$row['delivery_digest'],$handle]);
                return [$owner,$row,$r->state,$r->payload];
            });
        }catch(Throwable $e){$batch?->discard();throw $e;}
        // No HTTP while a SQLite write transaction is held. Publication is
        // deliberately single-shot, after the committed terminal snapshot.
        [$owner,$row,$state,$payload]=$saved;
        try{$batch->publish();}catch(Throwable){}
        if($state->currentNodeId===90){
            $row=$this->setDelivery($row,$delivery->result());
            $this->receipt($row,$state);
            // Conditional update avoids writing a late acknowledgement into a
            // replaced/reset run. No retry of the engine operation or event.
            $count=$this->query('UPDATE webhook_lab_runs SET delivery_json=?,delivery_digest=? WHERE owner_hash=? AND handle=? AND revision=?',
                [$row['delivery_json'],$row['delivery_digest'],$owner['hash'],$handle,$row['revision']])->rowCount();
            if($count!==1)throw new Problem(409,'run_changed');
        }elseif($delivery->result()['attemptsObserved']!==null)throw new Problem(503,'run_reconciliation_required');
        return $this->view($row,$state,$payload,$owner['id'],$lang);
    }
    public function reset(?string $token,string $workspaceId,string $handle,string $revision,string $lang):array
    {
        return $this->tx(function()use($token,$workspaceId,$handle,$revision,$lang){
            $owner=$this->owner($token,$workspaceId);$this->requireRun($owner,$handle,$revision);
            $this->query('DELETE FROM webhook_lab_runs WHERE owner_hash=?',[$owner['hash']]);return $this->fresh($owner,$lang);
        });
    }
}
