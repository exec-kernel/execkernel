<?php
declare(strict_types=1);

namespace Showcase\Returns;

use DateTimeImmutable;
use PDO;
use RuntimeException;
use Throwable;
use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\DTO\NodePayloadDTO;
use ExecKernel\DTO\SessionStateDTO;
use ExecKernel\DTO\TerminalPayloadDTO;
use ExecKernel\Exceptions\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\SessionStore\FilesystemSessionStore;
use ExecKernel\SessionStore\HashStateVersioning;
use ExecKernel\SessionStore\SessionStoreInterface;
use Showcase\Infrastructure\VisitorStore;

final class Problem extends RuntimeException
{
    public function __construct(public readonly int $status,public readonly string $error,public readonly ?string $ekCode=null)
    { parent::__construct($error); }
}

/**
 * Local single-instance application lock, covering ownership, session writes and reset.
 * No claim of distributed or filesystem CAS. Never hold a SQLite transaction around SDK I/O.
 */
final class CaseService
{
    private const GRAPH = 'returns-center';
    private const CONTEXT_KEYS=['order_id','item_id','delivered_at','ordinary_returnable','replacement_available','repair_supported','exception_available','reason'];
    private const REAL_TTL=3600;
    private readonly PDO $db;
    private readonly VisitorStore $visitors;
    private readonly SessionStoreInterface $store;
    private readonly ArrayGraphLoader $loader;
    private readonly Graph $graph;
    private readonly ExecKernel $engine;
    private readonly array $fixtures;
    private readonly int $simulationTime;
    private readonly \Closure $clock;
    private bool $locked=false;

    public function __construct(private readonly string $dataDir,string $graphFile,string $fixtureFile,
        ?SessionStoreInterface $store=null,?callable $clock=null)
    {
        $this->clock=$clock===null?static fn():int=>time():\Closure::fromCallable($clock);
        $this->fixtures=self::readJson($fixtureFile);
        $this->simulationTime=(new DateTimeImmutable($this->fixtures['simulation_clock']))->getTimestamp();
        $this->loader=new ArrayGraphLoader(self::readJson($graphFile),compatibilityMode:CompatibilityMode::STRICT);
        $this->graph=$this->loader->load(self::GRAPH);
        $this->engine=(new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp($this->simulationTime));
        $this->db=new PDO('sqlite:'.$dataDir.'/workspace.sqlite');
        $this->visitors=new VisitorStore($this->db,self::REAL_TTL);
        $this->db->exec('CREATE TABLE IF NOT EXISTS returns_cases (
            handle TEXT PRIMARY KEY REFERENCES owned_sessions(handle) ON DELETE CASCADE,
            order_id TEXT NOT NULL, item_id TEXT NOT NULL,
            graph_version TEXT NOT NULL, simulation_clock TEXT NOT NULL,
            phase TEXT NOT NULL CHECK(phase IN ("starting","active","deleting"))
        ); CREATE UNIQUE INDEX IF NOT EXISTS returns_one_case_per_visitor
        ON owned_sessions(owner_hash) WHERE graph_code="returns-center"');
        $this->store=$store??new FilesystemSessionStore($dataDir.'/sessions');
    }
    private static function readJson(string $path):array
    {
        $contents=file_get_contents($path);
        if($contents===false)throw new RuntimeException('Missing fixture');
        return json_decode($contents,true,512,JSON_THROW_ON_ERROR);
    }
    private function query(string $sql,array $params=[]):\PDOStatement
    {
        $q=$this->db->prepare($sql);$q->execute($params);return $q;
    }
    private function transaction(callable $fn):mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try{$r=$fn();$this->db->exec('COMMIT');return $r;}
        catch(Throwable $e){try{$this->db->exec('ROLLBACK');}catch(Throwable){}throw $e;}
    }
    private function now():int{return ($this->clock)();}
    public function withLock(callable $fn):mixed
    {
        if($this->locked)throw new RuntimeException('Nested operation lock');
        $file=fopen($this->dataDir.'/returns-operation.lock','c+b');
        if($file===false)throw new Problem(503,'workspace_unavailable');
        $deadline=hrtime(true)+2000000000;
        try{
            while(!flock($file,LOCK_EX|LOCK_NB)){
                if(hrtime(true)>=$deadline)throw new Problem(503,'workspace_busy');
                usleep(20000);
            }
            $this->locked=true;
            return $fn($this);
        }finally{
            $this->locked=false;flock($file,LOCK_UN);fclose($file);
        }
    }
    private function assertLocked():void
    {
        if(!$this->locked)throw new RuntimeException('Operation requires lock');
    }
    private function client(?string $id=null):ExecKernelLocalClient
    {
        return new ExecKernelLocalClient(new ExecKernelLocalAdapter(
            $this->engine,$this->loader,$this->store,$id===null?null:static fn():string=>$id
        ));
    }
    public function health():void{$this->visitors->health();}
    private function owner(?string $token,bool $required=true):?array
    {
        $this->assertLocked();
        $row=false;
        if(is_string($token)&&preg_match('/^[a-f0-9]{64}$/D',$token)===1){
            $row=$this->query('SELECT token_hash,workspace_id,expires_at FROM visitors WHERE token_hash=? AND expires_at>?',[hash('sha256',$token),$this->now()])->fetch(PDO::FETCH_ASSOC);
        }
        if($row===false){
            if($required)throw new Problem(409,'workspace_required');
            return null;
        }
        return $row;
    }
    private function caseRow(string $ownerHash):?array
    {
        $row=$this->query('SELECT o.*,c.order_id,c.item_id,c.graph_version,c.simulation_clock,c.phase
          FROM owned_sessions o JOIN returns_cases c ON c.handle=o.handle
          WHERE o.owner_hash=? AND o.graph_code=?',[$ownerHash,self::GRAPH])->fetch(PDO::FETCH_ASSOC);
        return $row===false?null:$row;
    }
    private function deleteCase(array $row):void
    {
        // Durable deletion intent precedes the external store operation. Retain mapping on uncertainty.
        $this->query('UPDATE returns_cases SET phase="deleting" WHERE handle=?',[$row['handle']]);
        if(!$this->client()->destroy($row['engine_id'])||$this->store->load($row['engine_id'])!==null){
            throw new Problem(503,'case_reconciliation_required');
        }
        $this->query('DELETE FROM owned_sessions WHERE handle=?',[$row['handle']]);
    }
    public function cleanup():void
    {
        $this->assertLocked();
        $rows=$this->query('SELECT o.*,c.phase FROM owned_sessions o JOIN returns_cases c ON c.handle=o.handle
          WHERE o.graph_code=? AND o.expires_at<=? ORDER BY o.expires_at,o.handle LIMIT 8',[self::GRAPH,$this->now()])->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as $row){
            try{$this->deleteCase($row);}
            catch(Throwable){
                // The intent and owner mapping remain durable for a later retry.
                // Do not expose another visitor's failure or block unrelated workspaces.
            }
        }
        // VisitorStore owns the visitor table; prune only expired empty workspaces.
        $this->query('DELETE FROM visitors WHERE token_hash IN (SELECT v.token_hash FROM visitors v
          WHERE v.expires_at<=? AND NOT EXISTS(SELECT 1 FROM owned_sessions o WHERE o.owner_hash=v.token_hash)
          ORDER BY v.expires_at,v.token_hash LIMIT 32)',[$this->now()]);
    }
    public function workspace(?string $token):array
    {
        $this->assertLocked();$this->cleanup();
        return $this->visitors->open($token,$this->now());
    }
    public function reset(?string $token):array
    {
        $owner=$this->owner($token);
        $row=$this->caseRow($owner['token_hash']);
        if($row!==null)$this->deleteCase($row);
        $this->cleanup();
        return $this->visitors->reset($token,$this->now());
    }
    public function orders():array
    {
        $orders=[];
        foreach($this->fixtures['orders'] as $o){
            $items=[];
            foreach($o['items'] as $i)$items[]=$this->publicItem($i);
            $orders[]=['id'=>$o['id'],'deliveredAt'=>$o['delivered_at'],'items'=>$items];
        }
        return ['simulationClock'=>$this->fixtures['simulation_clock'],'currency'=>$this->fixtures['currency'],'orders'=>$orders];
    }
    private function publicItem(array $item):array
    {
        return array_intersect_key($item,array_flip(['id','name','sku','price_minor','quantity','artwork']));
    }
    private function item(string $orderId,string $itemId):array
    {
        foreach($this->fixtures['orders'] as $o){
            if($o['id']!==$orderId)continue;
            foreach($o['items'] as $i)if($i['id']===$itemId)return [$o,$i];
        }
        throw new Problem(404,'order_item_not_found');
    }
    private function contextFor(array $order,array $item):array
    {
        return ['order_id'=>$order['id'],'item_id'=>$item['id'],
            'delivered_at'=>(new DateTimeImmutable($order['delivered_at']))->getTimestamp()]+$item['facts'];
    }
    /** Recover only from a durable intent. Do not silently recreate a missing active session. */
    private function reconcile(array $row):?array
    {
        $this->assertLocked();
        if($row['phase']==='deleting'){
            $this->deleteCase($row);return null;
        }
        $state=$this->store->load($row['engine_id']);
        if($row['phase']==='starting'){
            if($state===null){
                $this->query('DELETE FROM owned_sessions WHERE handle=?',[$row['handle']]);return null;
            }
            $this->assertIdentity($row,$state);
            $this->query('UPDATE returns_cases SET phase="active" WHERE handle=?',[$row['handle']]);
            $row['phase']='active';
        }
        if($state===null)throw new Problem(503,'case_reconciliation_required');
        $this->assertIdentity($row,$state);
        return [$row,$state];
    }
    private function assertIdentity(array $row,SessionState $state):void
    {
        if($row['simulation_clock']!==$this->fixtures['simulation_clock']||
            $row['graph_version']!==$this->graph->graphVersion||
            $state->graphCode!==self::GRAPH||$state->graphVersion!==$row['graph_version']||
            $state->context->get('order_id')!==$row['order_id']||
            $state->context->get('item_id')!==$row['item_id']){
            throw new Problem(503,'case_reconciliation_required');
        }
    }
    private function current(?string $token):?array
    {
        $owner=$this->owner($token,false);
        if($owner===null)return null;
        $row=$this->caseRow($owner['token_hash']);
        return $row===null?null:$this->reconcile($row);
    }
    private function revision(array $row,SessionState $state):string
    {
        $hash=(new HashStateVersioning($this->store,$row['handle']))->hash($state);
        if($hash===null)throw new Problem(503,'case_reconciliation_required');
        return $hash;
    }
    private function requireCase(?string $token,string $handle,string $revision):array
    {
        $this->owner($token);
        $current=$this->current($token);
        if($current===null||!hash_equals($current[0]['handle'],$handle))throw new Problem(404,'case_not_found');
        if(!hash_equals($this->revision($current[0],$current[1]),$revision))throw new Problem(409,'stale_revision');
        return $current;
    }
    public function get(?string $token,string $lang):?array
    {
        $current=$this->current($token);
        return $current===null?null:$this->view($current[0],$current[1],$lang);
    }
    public function start(?string $token,string $orderId,string $itemId,string $lang):array
    {
        $this->cleanup();$owner=$this->owner($token);
        if($this->current($token)!==null)throw new Problem(409,'case_exists');
        [$order,$item]=$this->item($orderId,$itemId);
        $handle=bin2hex(random_bytes(16));$engineId=bin2hex(random_bytes(20));
        $this->transaction(function()use($owner,$orderId,$itemId,$handle,$engineId):void{
            $this->query('INSERT INTO owned_sessions(handle,owner_hash,engine_id,graph_code,expires_at) VALUES(?,?,?,?,?)',
                [$handle,$owner['token_hash'],$engineId,self::GRAPH,$owner['expires_at']]);
            $this->query('INSERT INTO returns_cases VALUES(?,?,?,?,?,"starting")',
                [$handle,$orderId,$itemId,$this->graph->graphVersion,$this->fixtures['simulation_clock']]);
        });
        // If the SDK fails after save, the next request reconciles the preassigned ID.
        // Never discard the intent or automatically repeat start on an uncertain result.
        $this->client($engineId)->start(self::GRAPH,$this->contextFor($order,$item),$lang);
        $row=$this->caseRow($owner['token_hash']);
        $result=$this->reconcile($row);
        if($result===null)throw new Problem(503,'case_reconciliation_required');
        return $this->view($result[0],$result[1],$lang);
    }
    public function preview(?string $token,string $handle,string $revision,string $reason,string $lang):array
    {
        [$row,$state]=$this->requireCase($token,$handle,$revision);
        if($state->currentNodeId!==10)throw new Problem(409,'preview_not_available');
        $raw=$this->engine->getPayload($this->graph,$state,$lang,contextUpdates:new Context(['reason'=>$reason]));
        return ['caseId'=>$row['handle'],'revision'=>$revision,'candidate'=>['reason'=>$reason],
            'provenance'=>'candidate-preview','payload'=>self::payload($raw)];
    }
    public function next(?string $token,string $handle,string $revision,int $edge,?string $reason,string $lang):array
    {
        [$row,$state]=$this->requireCase($token,$handle,$revision);
        $client=$this->client();
        $dto=$client->resume($row['engine_id'],$lang);
        if($dto->isTerminal)throw new Problem(409,'case_terminal');
        if(($dto->nodeId===10)!==($reason!==null))throw new Problem(400,'invalid_reason');
        try{
            $client->navigate($dto,$edge,$reason===null?[]:['reason'=>$reason]);
        }catch(ExecKernelException $error){
            $actual=$this->store->load($row['engine_id']);
            // Only classify a known rejection as rejected when persistence is verified unchanged.
            if($error->code()==='EK-SEC-NAV-002'&&$actual!==null&&hash_equals($revision,$this->revision($row,$actual))){
                throw new Problem(422,'transition_rejected',$error->code());
            }
            throw new Problem(503,'case_reconciliation_required',$error->code());
        }
        $actual=$this->store->load($row['engine_id']);
        if($actual===null)throw new Problem(503,'case_reconciliation_required');
        $this->assertIdentity($row,$actual);
        return $this->view($row,$actual,$lang);
    }
    private static function payload(array|NodePayloadDTO|TerminalPayloadDTO $p):array
    {
        $raw=is_array($p)?$p:get_object_vars($p);
        $terminal=array_key_exists('outputs',$raw);
        $view=['type'=>$terminal?'terminal':'node','nodeId'=>$raw['nodeId']??$raw['node_id'],
            'title'=>$raw['title']??null,'subtitle'=>$raw['subtitle']??null,'description'=>$raw['description']??null];
        if($terminal){
            $view['outputs']=array_map(static fn($o)=>array_intersect_key($o,array_flip(['type','label','content','lang','url'])),$raw['outputs']);
        }else{
            $view['edges']=array_map(static function(array $e):array{
                $r=array_intersect_key($e,array_flip(['id','from','to','availability','enabled','disabledReason','disabled_reason']));
                $r['labels']=array_map(static fn($l)=>array_intersect_key($l,array_flip(['text','description'])),$e['labels']??[]);
                return $r;
            },$raw['edges']);
        }
        return $view;
    }
    private function state(SessionState $state,SessionStateDTO $dto):array
    {
        return ['nodeId'=>$state->currentNodeId,'isTerminal'=>$dto->isTerminal,
            'context'=>array_intersect_key($state->context->toArray(),array_flip(self::CONTEXT_KEYS)),
            'history'=>['nodes'=>$state->history->nodes(),'edges'=>$state->history->edges()],
            'graphVersion'=>$state->graphVersion];
    }
    private function view(array $row,SessionState $state,string $lang):array
    {
        $dto=$this->client()->resume($row['engine_id'],$lang);
        if($dto->payload===null)throw new Problem(503,'case_reconciliation_required');
        [$order,$item]=$this->item($row['order_id'],$row['item_id']);
        return ['caseId'=>$row['handle'],'revision'=>$this->revision($row,$state),'graphCode'=>self::GRAPH,
            'simulationClock'=>$row['simulation_clock'],'currency'=>$this->fixtures['currency'],
            'order'=>['id'=>$order['id'],'deliveredAt'=>$order['delivered_at']],'item'=>$this->publicItem($item),
            'state'=>$this->state($state,$dto),'payload'=>self::payload($dto->payload)];
    }
    public function inspect(?string $token,string $lang):array
    {
        $g=$this->client()->inspect(self::GRAPH);
        $response=['mode'=>'local','graphCode'=>self::GRAPH,'provenance'=>'sdk-inspect',
            'graph'=>['nodes'=>$g->nodes,'edges'=>$g->edges,'labels'=>array_map(static fn($l)=>array_intersect_key($l,array_flip(['edgeId','edge_id','lang','text'])),$g->labels)]];
        $case=$this->get($token,$lang);
        if($case===null)return $response;
        $response['provenance']='active-session';
        return $response+['state'=>$case['state'],'payload'=>$case['payload']];
    }
}
