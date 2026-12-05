<?php
declare(strict_types=1);

namespace Showcase\QrPass;

use ExecKernel\Domain\Engine\RuntimeEventBatch;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\{Context,SessionState};
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Loader\GraphChecksumCalculator;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;
use ExecKernel\SessionStore\{HashStateVersioning,SessionStatePersistenceSerializer};
use PDO;
use RuntimeException;
use Showcase\Infrastructure\VisitorStore;
use Throwable;

final class Problem extends RuntimeException
{
    public function __construct(public readonly int $status,public readonly string $error,public readonly ?string $ekCode=null)
    {parent::__construct($error);}
}

/** One owned, revision-bound local SDK snapshot. The pure output is generated
 * by the registered hook, not assembled by the HTTP/view adapter. */
final class QrPassService
{
    private const CODE='qr-pass';
    private const NODES=[10,90];
    private const EDGES=[101];
    private PDO $db;
    private VisitorStore $visitors;
    private Graph $graph;
    private string $checksum;
    private string $digest;
    private string $sourceJson;
    private array $extensionFiles;
    private string $extensionChecksum;
    private SessionStatePersistenceSerializer $serializer;
    private \Closure $beforeCommit;

    public function __construct(string $dataDir,string $root,private readonly QrPassType $type,?callable $beforeCommit=null)
    {
        $raw=file_get_contents($root.'/graphs/qr-pass.v1.json');
        if($raw===false)throw new RuntimeException('Missing graph');
        $this->sourceJson=$raw;
        $definition=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        $this->extensionFiles=PluginRegistration::sources();
        $this->extensionChecksum=hash('sha256',json_encode($this->extensionFiles,JSON_THROW_ON_ERROR));
        // A changed trusted origin or extension may not silently change a
        // previously committed pass on resume.
        $this->digest=hash('sha256',hash('sha256',$raw).':'.$this->extensionChecksum.':'.$type->origin);
        $this->graph=PluginRegistration::loader($definition,PluginRegistration::registry($type))->load(self::CODE);
        if(($definition['strict_validation']??null)!==true||$this->graph->graphId!==62108||$this->graph->graphVersion!=='1.0.0'
            ||$this->graph->rootNodeId!==10||array_keys($this->graph->nodesById)!==self::NODES
            ||array_keys($this->graph->edgesById)!==self::EDGES||$this->graph->nodesById[10]->isTerminal
            ||!$this->graph->nodesById[90]->isTerminal||$this->graph->edgesById[101]->fromNode!==10
            ||$this->graph->edgesById[101]->toNode!==90||$this->graph->graphWebhooks!==[]
            ||array_filter($this->graph->webhooksByEdge)!==[]||array_filter($this->graph->webhooksByNode)!==[]
            ||array_filter($this->graph->conditionsByEdge)!==[]||array_filter($this->graph->outputsByNode)!==[]
        )throw new RuntimeException('Unexpected fixed graph');
        $this->checksum=GraphChecksumCalculator::calculate($this->graph);
        $this->serializer=new SessionStatePersistenceSerializer();
        $this->beforeCommit=$beforeCommit===null?static fn()=>null:\Closure::fromCallable($beforeCommit);
        $this->db=new PDO('sqlite:'.$dataDir.'/workspace.sqlite');
        $this->visitors=new VisitorStore($this->db,PluginRegistration::TTL);
        $this->db->exec('CREATE TABLE IF NOT EXISTS qr_pass_runs (
            owner_hash TEXT PRIMARY KEY REFERENCES visitors(token_hash) ON DELETE CASCADE,
            handle TEXT NOT NULL UNIQUE, definition_digest TEXT NOT NULL,
            state_json TEXT NOT NULL, revision TEXT NOT NULL
        )');
    }

    private function query(string $sql,array $params=[]):\PDOStatement
    { $q=$this->db->prepare($sql);$q->execute($params);return $q; }
    private function tx(callable $fn):mixed
    {
        $batch=null;
        $this->db->exec('BEGIN IMMEDIATE');
        try{$value=$fn($batch);($this->beforeCommit)();$this->db->exec('COMMIT');}
        catch(Throwable $e){$batch?->discard();try{$this->db->exec('ROLLBACK');}catch(Throwable){}throw $e;}
        // No webhook/listener/side effect registered. Consume the actual
        // deferred runtime result only after the durable state commit.
        $batch?->publish();
        return $value;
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
        $r=$this->query('SELECT * FROM qr_pass_runs WHERE owner_hash=?',[$owner])->fetch(PDO::FETCH_ASSOC);
        return $r===false?null:$r;
    }
    private function requireRun(array $owner,string $handle,string $revision):array
    {
        $r=$this->row($owner['hash']);
        if($r===null||!hash_equals($r['handle'],$handle))throw new Problem(404,'run_not_found');
        if(!hash_equals($r['revision'],$revision))throw new Problem(409,'stale_revision');
        return $r;
    }
    private static function validContext(array $v,int $node):bool
    {
        return $node===10?$v===[]:($node===90&&array_keys($v)===['name']&&QrPassType::validName($v['name']));
    }
    private function revision(SessionState $state,string $handle):string
    {
        return (new HashStateVersioning(new InMemorySessionStore(),$handle))->hash($state)??throw new RuntimeException('Missing state hash');
    }
    private function snapshot(SessionState $state):string
    {return self::json($this->serializer->serialize($state,graphCode:self::CODE,engineVersion:'1.0.0'));}
    private function hydrate(array $row):SessionState
    {
        if(!hash_equals($row['definition_digest'],$this->digest))throw new Problem(503,'definition_changed');
        try{
            $state=$this->serializer->deserialize($this->serializer->decode($row['state_json']));
            $i=array_search($state->currentNodeId,self::NODES,true);$h=$state->history->toArray();
            if($i===false||$state->graphCode!==self::CODE||$state->flowId!==$this->graph->graphId
                ||$state->graphVersion!==$this->graph->graphVersion||$state->dslVersion!==$this->graph->dslVersion
                ||$h['nodes']!==array_slice(self::NODES,0,$i+1)||$h['edges']!==array_slice(self::EDGES,0,$i)
                ||!self::validContext($state->context->toArray(),$state->currentNodeId)
                ||!hash_equals($row['revision'],$this->revision($state,$row['handle'])))throw new RuntimeException('Invalid snapshot');
            return $state;
        }catch(Throwable){throw new Problem(503,'run_reconciliation_required');}
    }
    private function view(array $row,SessionState $state,array $payload,string $workspace,string $lang):array
    {
        $terminal=$state->currentNodeId===90;$context=$state->context->toArray();
        if(!self::validContext($context,$state->currentNodeId)||($payload['node_id']??null)!==$state->currentNodeId
            ||($payload['type']??null)!==($terminal?'terminal':'node'))throw new RuntimeException('Unexpected engine payload');
        $outputs=$payload['outputs']??[];
        if($terminal){
            if(!is_array($outputs)||!array_is_list($outputs)||count($outputs)!==1||!is_array($outputs[0])
                ||!$this->type->validate($outputs[0])||$outputs[0]['content']!==$context['name']||$outputs[0]['lang']!==$lang
                ||($payload['edges']??[])!==[])throw new RuntimeException('Invalid SDK pass');
        }elseif($outputs!==[])throw new RuntimeException('Premature output');
        return ['workspaceId'=>$workspace,'runId'=>$row['handle'],'revision'=>$row['revision'],
            'graphCode'=>self::CODE,'graphRevision'=>$this->graph->graphVersion,'definitionChecksum'=>$this->checksum,
            'extensionChecksum'=>$this->extensionChecksum,'outputOrigin'=>$this->type->origin,'lang'=>$lang,
            'state'=>['nodeId'=>$state->currentNodeId,'isTerminal'=>$terminal,'history'=>$state->history->toArray(),'context'=>$context],
            'payload'=>['nodeId'=>$payload['node_id'],'title'=>$payload['title'],'subtitle'=>$payload['subtitle'],'description'=>$payload['description'],
                'extras'=>$payload['extras'],'type'=>$payload['type'],'edges'=>$payload['edges']??[],'outputs'=>$outputs]];
    }
    private function restore(array $row,SessionState $state,string $lang):array
    {
        $r=PluginRegistration::engine($this->type)->resume($this->graph,$state,$lang,sessionId:$row['handle'],deferEvents:true);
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
            'extensionChecksum'=>$this->extensionChecksum,'rootNodeId'=>$this->graph->rootNodeId,'nodes'=>$nodes,'edges'=>$edges,
            'metadata'=>$metadata,'labels'=>$labels,'conditions'=>[],'initialContext'=>[],
            'extension'=>['name'=>'showcase-qr-pass','version'=>'1.0.0','terminalOutputType'=>QrPassType::TYPE,'outputHook'=>QrPassPayloadHook::class,'files'=>PluginRegistration::FILES],
            'outputOrigin'=>$this->type->origin,'outputPath'=>QrPassType::PATH];
    }
    public function source():array
    {
        return ['graphCode'=>self::CODE,'graphRevision'=>$this->graph->graphVersion,'checksum'=>$this->checksum,
            'extensionChecksum'=>$this->extensionChecksum,'json'=>$this->sourceJson,'dsl'=>(new FlowDslExporter())->export($this->graph),
            'files'=>$this->extensionFiles];
    }
    private function fresh(array $owner,string $lang,?RuntimeEventBatch &$batch):array
    {
        $row=['handle'=>bin2hex(random_bytes(16)),'definition_digest'=>$this->digest];
        $r=PluginRegistration::engine($this->type)->start($this->graph,$lang,new Context([]),sessionId:$row['handle'],deferEvents:true);
        $batch=$r->eventBatch;
        $row['revision']=$this->revision($r->state,$row['handle']);
        $view=$this->view($row,$r->state,$r->payload,$owner['id'],$lang);
        $this->query('INSERT INTO qr_pass_runs VALUES(?,?,?,?,?)',[$owner['hash'],$row['handle'],$row['definition_digest'],$this->snapshot($r->state),$row['revision']]);
        return $view;
    }
    public function start(?string $token,string $workspaceId,string $lang):array
    {
        return $this->tx(function(?RuntimeEventBatch &$batch)use($token,$workspaceId,$lang){
            $owner=$this->owner($token,$workspaceId);$row=$this->row($owner['hash']);
            if($row===null)return $this->fresh($owner,$lang,$batch);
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
        if(array_keys($values)!==['name']||!QrPassType::validName($values['name']))throw new Problem(400,'invalid_name');
        return $this->tx(function(?RuntimeEventBatch &$batch)use($token,$workspaceId,$handle,$revision,$edgeId,$lang,$values){
            $owner=$this->owner($token,$workspaceId);$row=$this->requireRun($owner,$handle,$revision);$state=$this->hydrate($row);
            if($state->currentNodeId===90)throw new Problem(409,'run_terminal');
            if($edgeId!==101)throw new Problem(400,'invalid_edge');
            $r=PluginRegistration::engine($this->type)->choose($this->graph,$state,$edgeId,$lang,new Context($values),sessionId:$handle,deferEvents:true);
            $batch=$r->eventBatch;
            if(!$batch instanceof RuntimeEventBatch||$r->state->currentNodeId!==90||$r->state->context->toArray()!==$values
                ||$r->state->history->toArray()['nodes']!==self::NODES||$r->state->history->toArray()['edges']!==self::EDGES)
                throw new RuntimeException('Unexpected transition');
            $row['revision']=$this->revision($r->state,$handle);
            $view=$this->view($row,$r->state,$r->payload,$owner['id'],$lang);
            $this->query('UPDATE qr_pass_runs SET state_json=?,revision=? WHERE handle=?',[$this->snapshot($r->state),$row['revision'],$handle]);
            return $view;
        });
    }
    public function reset(?string $token,string $workspaceId,string $handle,string $revision,string $lang):array
    {
        return $this->tx(function(?RuntimeEventBatch &$batch)use($token,$workspaceId,$handle,$revision,$lang){
            $owner=$this->owner($token,$workspaceId);$this->requireRun($owner,$handle,$revision);
            $this->query('DELETE FROM qr_pass_runs WHERE owner_hash=?',[$owner['hash']]);return $this->fresh($owner,$lang,$batch);
        });
    }
}
