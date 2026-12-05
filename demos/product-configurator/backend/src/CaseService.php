<?php
declare(strict_types=1);

namespace Showcase\Configurator;

use PDO;
use RuntimeException;
use Throwable;
use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Client\ExecKernelLocalClient;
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
    private const GRAPH = 'product-configurator';
    private const CONTEXT_KEYS=['profile','budget_minor','total_minor','remaining_minor','choice','cpu_id','board_id','ram_id','gpu_id','psu_id','cpu_socket','board_memory','ram_gb','gpu_vram_gb','gpu_min_psu_w','psu_w','initial_gpu_id'];
    private const CATEGORIES=[10=>'cpu',20=>'board',30=>'ram',40=>'gpu',50=>'psu',70=>'gpu'];
    private const EDGE_BASE=[10=>101,20=>201,30=>301,40=>401,50=>501,70=>701];
    private const REAL_TTL=3600;
    private readonly PDO $db;
    private readonly VisitorStore $visitors;
    private readonly SessionStoreInterface $store;
    private readonly ArrayGraphLoader $loader;
    private readonly Graph $graph;
    private readonly ExecKernel $engine;
    private readonly array $fixtures;
    private readonly string $definitionDigest;
    private readonly array $parts;
    private readonly \Closure $clock;
    private bool $locked=false;

    public function __construct(private readonly string $dataDir,string $graphFile,string $fixtureFile,
        ?SessionStoreInterface $store=null,?callable $clock=null)
    {
        $this->clock=$clock===null?static fn():int=>time():\Closure::fromCallable($clock);
        $this->fixtures=self::readJson($fixtureFile);
        $this->definitionDigest=hash('sha256',hash_file('sha256',$graphFile).':'.hash_file('sha256',$fixtureFile));
        $parts=[];
        foreach($this->fixtures['components'] as $category=>$items){
            foreach($items as $item){
                if(isset($parts[$item['id']])||!is_int($item['price_minor'])||$item['price_minor']<0)throw new RuntimeException('Invalid component fixture');
                $parts[$item['id']]=$item+['category'=>$category];
            }
        }
        $this->parts=$parts;
        $this->loader=new ArrayGraphLoader(self::readJson($graphFile),compatibilityMode:CompatibilityMode::STRICT);
        $this->graph=$this->loader->load(self::GRAPH);
        $this->engine=(new ExecKernelFactory())->build();
        $this->db=new PDO('sqlite:'.$dataDir.'/workspace.sqlite');
        $this->visitors=new VisitorStore($this->db,self::REAL_TTL);
        $this->db->exec('CREATE TABLE IF NOT EXISTS configurator_cases (
            handle TEXT PRIMARY KEY REFERENCES owned_sessions(handle) ON DELETE CASCADE,
            profile TEXT NOT NULL, budget_minor INTEGER NOT NULL,
            graph_version TEXT NOT NULL, definition_digest TEXT NOT NULL,
            phase TEXT NOT NULL CHECK(phase IN ("starting","active","deleting"))
        ); CREATE UNIQUE INDEX IF NOT EXISTS configurator_one_case_per_visitor
        ON owned_sessions(owner_hash) WHERE graph_code="product-configurator"');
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
        $file=fopen($this->dataDir.'/configurator-operation.lock','c+b');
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
        $row=$this->query('SELECT o.*,c.profile,c.budget_minor,c.graph_version,c.definition_digest,c.phase
          FROM owned_sessions o JOIN configurator_cases c ON c.handle=o.handle
          WHERE o.owner_hash=? AND o.graph_code=?',[$ownerHash,self::GRAPH])->fetch(PDO::FETCH_ASSOC);
        return $row===false?null:$row;
    }
    private function deleteCase(array $row):void
    {
        // Durable deletion intent precedes the external store operation. Retain mapping on uncertainty.
        $this->query('UPDATE configurator_cases SET phase="deleting" WHERE handle=?',[$row['handle']]);
        if(!$this->client()->destroy($row['engine_id'])||$this->store->load($row['engine_id'])!==null){
            throw new Problem(503,'case_reconciliation_required');
        }
        $this->query('DELETE FROM owned_sessions WHERE handle=?',[$row['handle']]);
    }
    public function cleanup():void
    {
        $this->assertLocked();
        $rows=$this->query('SELECT o.*,c.phase FROM owned_sessions o JOIN configurator_cases c ON c.handle=o.handle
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
    public function catalog():array
    {
        return $this->fixtures;
    }
    private function initialContext(string $profile,int $budget):array
    {
        if(!in_array($profile,array_column($this->fixtures['profiles'],'id'),true)||!in_array($budget,$this->fixtures['budgets_minor'],true))
            throw new Problem(400,'invalid_profile_or_budget');
        $total=$this->fixtures['base_bundle']['price_minor'];
        return ['profile'=>$profile,'budget_minor'=>$budget,'total_minor'=>$total,'remaining_minor'=>$budget-$total];
    }
    private function configuration(array $context):array
    {
        $selected=[];$total=$this->fixtures['base_bundle']['price_minor'];
        foreach(['cpu','board','ram','gpu','psu'] as $category){
            $id=$context[$category.'_id']??null;
            if($id===null)continue;
            $part=$this->parts[$id]??null;
            if($part===null||$part['category']!==$category)throw new Problem(503,'case_reconciliation_required');
            $selected[$category]=$part;$total+=$part['price_minor'];
        }
        return ['selected'=>(object)$selected,'baseBundle'=>$this->fixtures['base_bundle'],
            'totalMinor'=>$total,'remainingMinor'=>$context['budget_minor']-$total];
    }
    /** Resolve the candidate from the immutable server catalog, never from browser facts. */
    private function candidate(SessionState $state,string $sku):array
    {
        $node=$state->currentNodeId;
        $category=self::CATEGORIES[$node]??null;
        if($category===null)throw new Problem(409,'preview_not_available');
        $part=$this->parts[$sku]??null;
        if($part===null||$part['category']!==$category)throw new Problem(404,'component_not_found');
        $i=array_search($sku,array_column($this->fixtures['components'][$category],'id'),true);
        if($i===false)throw new Problem(503,'case_reconciliation_required');
        $edge=self::EDGE_BASE[$node]+$i;
        $spec=$part['spec'];
        $patch=['choice'=>$sku,$category.'_id'=>$sku];
        // Facts only; the graph owns every compatibility predicate.
        switch($node){
            case 10:$patch['cpu_socket']=$spec['socket'];break;
            case 20:$patch['board_memory']=$spec['memory'];break;
            case 30:$patch['ram_gb']=$spec['capacity_gb'];break;
            case 40:case 70:
                $patch['gpu_vram_gb']=$spec['vram_gb'];$patch['gpu_min_psu_w']=$spec['min_psu_w'];
                if($node===40)$patch['initial_gpu_id']=$sku;
                break;
            case 50:$patch['psu_w']=$spec['watts'];break;
        }
        $context=$state->context->toArray();
        $summary=$this->configuration(array_replace($context,$patch));
        $patch['total_minor']=$summary['totalMinor'];$patch['remaining_minor']=$summary['remainingMinor'];
        return [$edge,$patch,$summary];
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
            $this->query('UPDATE configurator_cases SET phase="active" WHERE handle=?',[$row['handle']]);
            $row['phase']='active';
        }
        if($state===null)throw new Problem(503,'case_reconciliation_required');
        $this->assertIdentity($row,$state);
        return [$row,$state];
    }
    private function assertIdentity(array $row,SessionState $state):void
    {
        if($row['definition_digest']!==$this->definitionDigest||
            $row['graph_version']!==$this->graph->graphVersion||
            $state->graphCode!==self::GRAPH||$state->graphVersion!==$row['graph_version']||
            $state->context->get('profile')!==$row['profile']||
            $state->context->get('budget_minor')!==(int)$row['budget_minor']){
            throw new Problem(503,'case_reconciliation_required');
        }
        $summary=$this->configuration($state->context->toArray());
        if($state->context->get('total_minor')!==$summary['totalMinor']||
           $state->context->get('remaining_minor')!==$summary['remainingMinor'])throw new Problem(503,'case_reconciliation_required');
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
    public function start(?string $token,string $profile,int $budget,string $lang):array
    {
        $this->owner($token);$this->cleanup();$owner=$this->owner($token);
        if($this->current($token)!==null)throw new Problem(409,'case_exists');
        $context=$this->initialContext($profile,$budget);
        $handle=bin2hex(random_bytes(16));$engineId=bin2hex(random_bytes(20));
        $this->transaction(function()use($owner,$profile,$budget,$handle,$engineId):void{
            $this->query('INSERT INTO owned_sessions(handle,owner_hash,engine_id,graph_code,expires_at) VALUES(?,?,?,?,?)',
                [$handle,$owner['token_hash'],$engineId,self::GRAPH,$owner['expires_at']]);
            $this->query('INSERT INTO configurator_cases VALUES(?,?,?,?,?,"starting")',
                [$handle,$profile,$budget,$this->graph->graphVersion,$this->definitionDigest]);
        });
        $this->client($engineId)->start(self::GRAPH,$context,$lang);
        $result=$this->reconcile($this->caseRow($owner['token_hash']));
        if($result===null)throw new Problem(503,'case_reconciliation_required');
        return $this->view($result[0],$result[1],$lang);
    }
    /** Bounded batch: one category, same revision, independent candidates, no writes. */
    public function preview(?string $token,string $handle,string $revision,?string $sku,string $lang):array
    {
        [$row,$state]=$this->requireCase($token,$handle,$revision);
        $category=self::CATEGORIES[$state->currentNodeId]??null;
        if($category===null)throw new Problem(409,'preview_not_available');
        $skus=$sku===null?array_column($this->fixtures['components'][$category],'id'):[$sku];
        $options=[];
        foreach($skus as $id){
            [$edge,$patch,$summary]=$this->candidate($state,$id);
            $raw=$this->engine->getPayload($this->graph,$state,$lang,contextUpdates:new Context($patch));
            $payload=self::payload($raw);
            $matches=array_values(array_filter($payload['edges'],static fn(array $e)=>$e['id']===$edge));
            if(count($matches)!==1)throw new Problem(503,'case_reconciliation_required');
            $options[]=['sku'=>$id,'edge'=>$matches[0],'candidate'=>$patch,
                'projectedTotalMinor'=>$summary['totalMinor'],'projectedRemainingMinor'=>$summary['remainingMinor'],
                'deltaMinor'=>$summary['totalMinor']-$state->context->get('total_minor')];
        }
        return ['caseId'=>$row['handle'],'revision'=>$revision,'nodeId'=>$state->currentNodeId,'category'=>$category,
            'provenance'=>'candidate-preview','options'=>$options];
    }
    public function next(?string $token,string $handle,string $revision,int $edge,?string $sku,string $lang):array
    {
        [$row,$state]=$this->requireCase($token,$handle,$revision);
        $client=$this->client();
        $dto=$client->resume($row['engine_id'],$lang);
        if($dto->isTerminal)throw new Problem(409,'case_terminal');
        $requiresSku=isset(self::CATEGORIES[$dto->nodeId])&&!($dto->nodeId===70&&$edge===704);
        if($requiresSku!==($sku!==null))throw new Problem(400,'invalid_candidate');
        $patch=[];
        if($requiresSku){
            [$actualEdge,$patch]=$this->candidate($state,$sku);
            if($actualEdge!==$edge)throw new Problem(400,'candidate_edge_mismatch');
        }
        try{
            $client->navigate($dto,$edge,$patch);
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
        return ['caseId'=>$row['handle'],'revision'=>$this->revision($row,$state),'graphCode'=>self::GRAPH,
            'currency'=>$this->fixtures['currency'],'profileId'=>$row['profile'],'budgetMinor'=>(int)$row['budget_minor'],
            'configuration'=>$this->configuration($state->context->toArray()),
            'category'=>self::CATEGORIES[$dto->nodeId]??null,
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
