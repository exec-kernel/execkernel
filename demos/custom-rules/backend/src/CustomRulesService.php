<?php
declare(strict_types=1);

namespace Showcase\CustomRules;

use ExecKernel\Client\{ExecKernelLocalAdapter, ExecKernelLocalClient};
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\DTO\{NodePayloadDTO, SessionStateDTO, TerminalPayloadDTO};
use ExecKernel\Exceptions\ExecKernelException as SdkException;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Loader\{ArrayGraphLoader, GraphChecksumCalculator};
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;
use ExecKernel\SessionStore\{HashStateVersioning, SessionStatePersistenceSerializer};
use PDO;
use RuntimeException;
use Showcase\Infrastructure\VisitorStore;
use Throwable;

final class Problem extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $error, public readonly ?string $ekCode = null)
    {
        parent::__construct($error);
    }
}

/** One local SDK run per visitor. A SQLite transaction owns the whole committed snapshot. */
final class CustomRulesService
{
    private const CODE = 'custom-rules';
    private const TTL = RuleRegistration::TTL;
    private const INITIAL = ['quantity'=>1];
    private PDO $db;
    private VisitorStore $visitors;
    private ArrayGraphLoader $loader;
    private Graph $graph;
    private string $checksum;
    private string $digest;
    private string $sourceJson;
    private string $handlerSource;
    private string $registrationSource;
    private string $extensionChecksum;
    private SessionStatePersistenceSerializer $serializer;
    private \Closure $beforeCommit;

    public function __construct(string $dataDir, string $root, ?callable $beforeCommit = null)
    {
        $raw = file_get_contents($root.'/graphs/custom-rules.v1.json');
        if ($raw === false) throw new RuntimeException('Missing graph');
        $this->sourceJson = $raw;
        $this->handlerSource = RuleRegistration::handlerSource();
        $registration = file_get_contents(__DIR__.'/RuleRegistration.php');
        if ($registration === false) throw new RuntimeException('Missing registration source');
        $this->registrationSource = $registration;
        $this->extensionChecksum = hash('sha256', json_encode([$this->handlerSource,$this->registrationSource], JSON_THROW_ON_ERROR));
        $this->digest = hash('sha256', hash('sha256',$raw).':'.$this->extensionChecksum);
        $definition = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        // Keep this experiment fixed, including typed operands. No user-defined rule input.
        $expected = [
            ['edge_id'=>102,'rule'=>'context_value','params'=>['key'=>'quantity','operator'=>'>=','value'=>RuleRegistration::BOX_SIZE]],
            ['edge_id'=>103,'rule'=>'context_value','params'=>['key'=>'quantity','operator'=>'>=','value'=>RuleRegistration::BOX_SIZE]],
            ['edge_id'=>103,'rule'=>'custom_rule','params'=>['handler'=>RuleRegistration::HANDLER,'args'=>['box_size'=>RuleRegistration::BOX_SIZE]]],
        ];
        if (($definition['conditions']??null)!==$expected || ($definition['strict_validation']??null)!==true) throw new RuntimeException('Unexpected fixed conditions');
        $this->loader = RuleRegistration::loader($definition);
        $this->graph = $this->loader->load(self::CODE);
        if ($this->graph->graphId !== 62105 || $this->graph->graphVersion !== '1.0.0') throw new RuntimeException('Unexpected graph');
        $this->checksum = GraphChecksumCalculator::calculate($this->graph);
        $this->serializer = new SessionStatePersistenceSerializer();
        $this->beforeCommit = $beforeCommit === null ? static fn()=>null : \Closure::fromCallable($beforeCommit);
        $this->db = new PDO('sqlite:'.$dataDir.'/workspace.sqlite');
        $this->visitors = new VisitorStore($this->db, self::TTL);
        $this->db->exec('CREATE TABLE IF NOT EXISTS custom_rule_runs (
            owner_hash TEXT PRIMARY KEY REFERENCES visitors(token_hash) ON DELETE CASCADE,
            handle TEXT NOT NULL UNIQUE, engine_id TEXT NOT NULL UNIQUE,
            definition_digest TEXT NOT NULL, state_json TEXT NOT NULL, revision TEXT NOT NULL
        )');
    }

    private function query(string $sql, array $params = []): \PDOStatement
    {
        $q = $this->db->prepare($sql); $q->execute($params); return $q;
    }

    private function tx(callable $fn): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $value = $fn();
            ($this->beforeCommit)();
            $this->db->exec('COMMIT');
            return $value;
        } catch (Throwable $e) {
            try { $this->db->exec('ROLLBACK'); } catch (Throwable) {}
            throw $e;
        }
    }

    public function health(): void { $this->visitors->health(); }
    public function workspace(?string $token): array { return $this->visitors->open($token); }

    private function owner(?string $token, ?string $workspaceId = null): array
    {
        if ($token === null || !preg_match('/^[a-f0-9]{64}$/D', $token)) throw new Problem(409, 'workspace_required');
        $hash = hash('sha256', $token);
        $row = $this->query('SELECT workspace_id FROM visitors WHERE token_hash=? AND expires_at>?', [$hash,time()])->fetch(PDO::FETCH_ASSOC);
        if ($row === false) throw new Problem(409, 'workspace_required');
        if ($workspaceId !== null && !hash_equals($row['workspace_id'], $workspaceId)) throw new Problem(409, 'workspace_changed');
        return ['hash'=>$hash, 'id'=>$row['workspace_id']];
    }

    private function row(string $owner): ?array
    {
        $row = $this->query('SELECT * FROM custom_rule_runs WHERE owner_hash=?', [$owner])->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function engine(): ExecKernel
    {
        return RuleRegistration::engine($this->handlerSource);
    }

    private function client(InMemorySessionStore $store, ?string $id = null): ExecKernelLocalClient
    {
        $engine = $this->engine();
        return new ExecKernelLocalClient(new ExecKernelLocalAdapter($engine, $this->loader, $store, sessionIdFactory:$id === null ? null : static fn()=>$id));
    }

    private function revision(SessionState $state, string $handle): string
    {
        return (new HashStateVersioning(new InMemorySessionStore(),$handle))->hash($state) ?? throw new RuntimeException('Missing state hash');
    }

    private function snapshot(SessionState $state): string
    {
        return json_encode($this->serializer->serialize($state, graphCode:self::CODE, engineVersion:'1.0.0'), JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
    }

    private function hydrate(array $row): SessionState
    {
        if (!hash_equals($row['definition_digest'], $this->digest)) throw new Problem(503, 'definition_changed');
        try {
            $state = $this->serializer->deserialize($this->serializer->decode($row['state_json']));
            $history = $state->history->toArray();
            if ($state->graphCode !== self::CODE || $state->flowId !== $this->graph->graphId ||
                $state->graphVersion !== $this->graph->graphVersion || $state->dslVersion !== $this->graph->dslVersion ||
                !self::validContext($state->context->toArray()) || count($history['nodes']) !== count($history['edges'])+1 ||
                $history['nodes'][0] !== $this->graph->rootNodeId || end($history['nodes']) !== $state->currentNodeId ||
                !isset($this->graph->nodesById[$state->currentNodeId]) ||
                count(array_unique($history['edges'])) !== count($history['edges']) ||
                !hash_equals($row['revision'],$this->revision($state,$row['handle']))) throw new RuntimeException('Invalid snapshot');
            foreach ($history['edges'] as $i=>$id) {
                $edge = $this->graph->edgesById[$id] ?? null;
                if ($edge === null || $edge->fromNode !== $history['nodes'][$i] || $edge->toNode !== $history['nodes'][$i+1] ||
                    $this->graph->nodesById[$edge->fromNode]->isTerminal) throw new RuntimeException('Invalid history');
            }
            return $state;
        } catch (Throwable) { throw new Problem(503, 'run_reconciliation_required'); }
    }

    private function restore(array $row, SessionState $state, string $lang): array
    {
        $store = new InMemorySessionStore();
        $store->save($row['engine_id'], $state);
        $client = $this->client($store);
        $dto = $client->resume($row['engine_id'], $lang);
        if ($store->load($row['engine_id'])?->toArray() !== $state->toArray()) throw new Problem(503, 'run_reconciliation_required');
        return [$store, $client, $dto];
    }

    private function view(array $row, SessionState $state, SessionStateDTO $dto, string $workspace): array
    {
        if ($dto->sessionId !== $row['engine_id'] || $dto->nodeId !== $state->currentNodeId ||
            $dto->history !== $state->history->toArray() || $dto->context !== $state->context->toArray() ||
            $dto->isTerminal !== $this->graph->nodesById[$state->currentNodeId]->isTerminal) throw new Problem(503, 'run_reconciliation_required');
        if (!in_array($dto->lang, ['en','es'], true)) throw new RuntimeException('Unexpected SDK locale');
        $payload = $dto->payload;
        if (!$payload instanceof NodePayloadDTO && !$payload instanceof TerminalPayloadDTO) throw new RuntimeException('Missing SDK payload');
        if ($payload->nodeId !== $dto->nodeId || $dto->isTerminal !== ($payload instanceof TerminalPayloadDTO)) throw new RuntimeException('SDK payload mismatch');
        if ($payload instanceof TerminalPayloadDTO && $payload->outputs !== []) throw new RuntimeException('Unexpected terminal output');
        return [
            'workspaceId'=>$workspace, 'runId'=>$row['handle'], 'revision'=>$row['revision'],
            'graphCode'=>self::CODE, 'graphRevision'=>$this->graph->graphVersion, 'definitionChecksum'=>$this->checksum,'extensionChecksum'=>$this->extensionChecksum,
            'lang'=>$dto->lang,
            'state'=>['nodeId'=>$dto->nodeId,'isTerminal'=>$dto->isTerminal,'history'=>$dto->history,'context'=>$dto->context],
            'payload'=>['nodeId'=>$payload->nodeId,'title'=>$payload->title,'subtitle'=>$payload->subtitle,
                'description'=>$payload->description,'extras'=>$payload->extras,'type'=>$dto->isTerminal?'terminal':'node',
                'edges'=>$payload instanceof NodePayloadDTO ? $payload->edges : [],
                'outputs'=>$payload instanceof TerminalPayloadDTO ? $payload->outputs : []],
        ];
    }

    public function definition(): array
    {
        $dto = $this->client(new InMemorySessionStore())->inspect(self::CODE);
        // The RC2 inspect DTO exposes nodes, edges and edge labels, not node metadata.
        // This extra read-only projection comes from the same strictly loaded domain graph.
        $metadata = [];
        foreach ($this->graph->metadataByNode as $byLang) {
            foreach ($byLang as $entry) {
                $metadata[] = ['nodeId'=>$entry->nodeId,'lang'=>$entry->lang,'title'=>$entry->title,
                    'subtitle'=>$entry->subtitle,'description'=>$entry->description,'extras'=>$entry->extras];
            }
        }
        // The inspect DTO has no condition declarations. Project the same
        // validated definition, in engine evaluation order, not a second evaluator.
        $conditions = [];
        foreach ($this->graph->conditionsByEdge as $edgeId=>$rows) {
            foreach ($rows as $condition) $conditions[] = ['edgeId'=>$edgeId]+$condition->toArray();
        }
        return ['graphCode'=>self::CODE,'graphRevision'=>$this->graph->graphVersion,'checksum'=>$this->checksum,'extensionChecksum'=>$this->extensionChecksum,
            'rootNodeId'=>$this->graph->rootNodeId,'nodes'=>$dto->nodes,'edges'=>$dto->edges,'labels'=>$dto->labels,
            'metadata'=>$metadata,'conditions'=>$conditions,'initialContext'=>self::INITIAL,
            'extension'=>['rule'=>'custom_rule','handler'=>RuleRegistration::HANDLER,'args'=>['box_size'=>RuleRegistration::BOX_SIZE],'driver'=>'FiberTimeoutDriver','execution'=>'trusted-fixed-handler']];
    }

    /** Only the exact, already loaded fixture and its canonical RC2 export. */
    public function source(): array
    {
        return ['graphCode'=>self::CODE,'graphRevision'=>$this->graph->graphVersion,'checksum'=>$this->checksum,'extensionChecksum'=>$this->extensionChecksum,
            'json'=>$this->sourceJson,'dsl'=>(new FlowDslExporter())->export($this->graph),
            'handler'=>$this->handlerSource,'registration'=>$this->registrationSource];
    }

    private function fresh(array $owner, string $lang): array
    {
        $row = ['handle'=>bin2hex(random_bytes(16)), 'engine_id'=>bin2hex(random_bytes(20))];
        $store = new InMemorySessionStore();
        $dto = $this->client($store,$row['engine_id'])->start(self::CODE, self::INITIAL, $lang);
        $state = $store->load($row['engine_id']) ?? throw new RuntimeException('SDK start not stored');
        $row['revision'] = $this->revision($state,$row['handle']);
        $this->query('INSERT INTO custom_rule_runs VALUES(?,?,?,?,?,?)',
            [$owner['hash'],$row['handle'],$row['engine_id'],$this->digest,$this->snapshot($state),$row['revision']]);
        return $this->view($row,$state,$dto,$owner['id']);
    }

    // Automatic entry calls start once a workspace is known; reload resumes instead of discarding progress.
    public function start(?string $token, string $workspaceId, string $lang): array
    {
        return $this->tx(function() use ($token,$workspaceId,$lang) {
            $owner = $this->owner($token,$workspaceId);
            $row = $this->row($owner['hash']);
            if ($row === null) return $this->fresh($owner,$lang);
            $state = $this->hydrate($row);
            [,,$dto] = $this->restore($row,$state,$lang);
            return $this->view($row,$state,$dto,$owner['id']);
        });
    }

    public function read(?string $token, string $lang): ?array
    {
        $owner = $this->owner($token);
        $row = $this->row($owner['hash']);
        if ($row === null) return null;
        $state = $this->hydrate($row);
        [,,$dto] = $this->restore($row,$state,$lang);
        return $this->view($row,$state,$dto,$owner['id']);
    }

    private function requireRun(array $owner, string $handle, string $revision): array
    {
        $row = $this->row($owner['hash']);
        if ($row === null || !hash_equals($row['handle'],$handle)) throw new Problem(404, 'run_not_found');
        if (!hash_equals($row['revision'],$revision)) throw new Problem(409, 'stale_revision');
        return $row;
    }

    private static function validContext(array $v): bool
    {
        return count($v)===1 && isset($v['quantity']) && is_int($v['quantity']) && $v['quantity']>=1 && $v['quantity']<=24;
    }

    private static function candidate(array $v): array
    {
        if (!self::validContext($v)) throw new Problem(400,'invalid_candidate');
        return ['quantity'=>$v['quantity']];
    }

    /** Read-only, revision-bound preview. Use one immutable owned snapshot.
     * Return the actual engine observations, not a local condition evaluator.
     * Only the built-in diagnostic and deferred custom trace of this fixed graph are exposed.
     */
    public function preview(?string $token, string $workspaceId, string $handle, string $revision, string $lang, array $candidate): array
    {
        $candidate = self::candidate($candidate);
        $owner = $this->owner($token,$workspaceId);
        $row = $this->requireRun($owner,$handle,$revision);
        $state = $this->hydrate($row);
        if ($this->graph->nodesById[$state->currentNodeId]->isTerminal) throw new Problem(409,'run_terminal');
        if (!in_array($lang,['en','es'],true)) throw new Problem(400,'invalid_language');
        $before = $state->toArray();
        $raw = $this->engine()->getPayload($this->graph,$state,$lang,debug:true,contextUpdates:new Context($candidate));
        if ($state->toArray() !== $before || ($raw['node_id']??null) !== $state->currentNodeId || ($raw['type']??null)!=='node') throw new Problem(503,'run_reconciliation_required');
        $edges=$raw['edges']??null;
        $debug=$raw['debug']['edges']??null;
        if (!is_array($edges)||!is_array($debug)||array_column($edges,'id')!==[101,102,103]||
            array_column($debug,'edge_id')!==[101,102,103]) throw new Problem(503,'run_reconciliation_required');
        $observations=[];
        foreach ($debug as $i=>$entry) {
            $edge=$edges[$i]; $id=$edge['id'];
            $status=$entry['availability']??null;
            // RC2's read-only preview deliberately defers custom code.
            if (!in_array($status,['available','blocked','pending'],true)||$status!==($edge['availability']??null)||
                ($entry['allowed']??null)!==match($status){'available'=>true,'blocked'=>false,'pending'=>null}||
                ($edge['enabled']??null)!==($status!=='blocked')) throw new Problem(503,'run_reconciliation_required');
            $rows=$entry['conditions']??null;
            $declared=$this->graph->conditionsByEdge[$id]??[];
            if (!is_array($rows)||!array_is_list($rows)||count($rows)>count($declared)) throw new Problem(503,'run_reconciliation_required');
            $traces=[];
            foreach ($rows as $j=>$trace) {
                $rule=$declared[$j]->rule??null;
                if (($trace['rule']??null)!==$rule||!in_array($rule,['context_value','custom_rule'],true)||
                    !in_array($trace['result']??null,['pass','fail','pending'],true)) throw new Problem(503,'run_reconciliation_required');
                if (($rule==='custom_rule')!==($trace['result']==='pending')) throw new Problem(503,'run_reconciliation_required');
                $clean=['rule'=>$rule,'result'=>$trace['result']];
                if ($trace['result']==='fail') {
                    $params=$declared[$j]->params;$ctx=$trace['context']??[];
                    if (($trace['reason']??null)!=='context_value_failed'||($trace['ek_code']??null)!=='EK-RULE-003'||
                        ($ctx['key']??null)!==$params['key']||($ctx['operator']??null)!==$params['operator']||
                        ($ctx['value']??null)!==$params['value']||($ctx['actual']??null)!==$candidate[$params['key']]||
                        ($ctx['has_key']??null)!==true||$j!==count($rows)-1) throw new Problem(503,'run_reconciliation_required');
                    $clean+=['reason'=>$trace['reason'],'ek_code'=>$trace['ek_code'],'context'=>array_intersect_key($ctx,array_flip(['key','operator','value','actual','has_key']))];
                }
                $traces[]=$clean;
            }
            $blocked=$entry['blocked']??null;$pendingReason=$entry['pending_reason']??null;
            if ($status==='available') {
                if ($blocked!==null||$pendingReason!==null||count($traces)!==count($declared)||
                    array_filter($traces,static fn($t)=>$t['result']!=='pass')) throw new Problem(503,'run_reconciliation_required');
                $block=null;
            } elseif ($status==='pending') {
                if ($id!==103||$blocked!==null||$pendingReason!=='evaluation_deferred'||
                    $traces!==[['rule'=>'context_value','result'=>'pass'],['rule'=>'custom_rule','result'=>'pending']])
                    throw new Problem(503,'run_reconciliation_required');
                $block=null;
            } else {
                $last=end($traces);
                if (!is_array($blocked)||!is_array($last)||$last['result']!=='fail'||$pendingReason!==null||
                    ($blocked['type']??null)!=='condition'||($blocked['rule']??null)!==$last['rule']||
                    ($blocked['reason']??null)!==$last['reason']||($blocked['ek_code']??null)!==$last['ek_code']||
                    ($edge['disabled_reason']??null)!==$last['reason']) throw new Problem(503,'run_reconciliation_required');
                $block=['type'=>$blocked['type'],'rule'=>$blocked['rule'],'reason'=>$blocked['reason'],'ek_code'=>$blocked['ek_code'],'context'=>$last['context']];
            }
            $observations[]=['edgeId'=>$id,'availability'=>$status,'allowed'=>$entry['allowed'],'conditions'=>$traces,'blocked'=>$block,'pendingReason'=>$pendingReason];
        }
        // Reject a concurrently replaced run, not claim that the old preview is current.
        $current=$this->requireRun($owner,$handle,$revision);
        if ($current!==$row) throw new Problem(409,'stale_revision');
        return ['workspaceId'=>$workspaceId,'runId'=>$handle,'revision'=>$revision,'graphCode'=>self::CODE,
            'graphRevision'=>$this->graph->graphVersion,'definitionChecksum'=>$this->checksum,'extensionChecksum'=>$this->extensionChecksum,'lang'=>$lang,
            'provenance'=>'candidate-preview','nodeId'=>$state->currentNodeId,'history'=>$state->history->toArray(),
            'confirmedContext'=>$state->context->toArray(),'candidateContext'=>$candidate,
            'edges'=>$edges,'observations'=>$observations];
    }

    /** Explicit trial navigation on a private, disposable SDK store. It is not
     * the engine's read-only preview and never writes a visitor's saved run.
     * Only the fixed, side-effect-free handler and edge #103 may be exercised. */
    public function trial(?string $token, string $workspaceId, string $handle, string $revision, string $lang, array $candidate): array
    {
        $candidate=self::candidate($candidate);
        $owner=$this->owner($token,$workspaceId);
        $row=$this->requireRun($owner,$handle,$revision);
        $state=$this->hydrate($row);
        if ($this->graph->nodesById[$state->currentNodeId]->isTerminal) throw new Problem(409,'run_terminal');
        if (!in_array($lang,['en','es'],true)) throw new Problem(400,'invalid_language');
        [$store,$client,$dto]=$this->restore($row,$state,$lang);
        $before=$state->toArray();
        $result=null;$rejection=null;
        try {
            $next=$client->navigate($dto,103,$candidate);
            $observed=$store->load($row['engine_id']) ?? throw new Problem(503,'run_reconciliation_required');
            if ($next->nodeId!==92||!$next->isTerminal||$observed->currentNodeId!==92||
                $next->context!==$candidate||$observed->context->toArray()!==$candidate||
                $next->history['nodes']!==[10,92]||$next->history['edges']!==[103]||
                $next->history!==$observed->history->toArray()) throw new Problem(503,'run_reconciliation_required');
            $result=['nodeId'=>$next->nodeId,'context'=>$next->context,'history'=>$next->history];
        } catch (SdkException $e) {
            // Keep the actual SDK error code for a failed observation, but
            // never expose exception details from an unexpected runtime error.
            // A budget/driver error is NOT a normal custom-rule rejection.
            $code = preg_match('/^EK-[A-Z0-9-]+$/D',$e->code()) ? $e->code() : null;
            if ($e->code()!=='EK-SEC-NAV-002'||$store->load($row['engine_id'])?->toArray()!==$before) throw new Problem(503,'trial_unverified',$code);
            $info=$e->details();$rule=$info['rule']??null;
            if (($info['edge_id']??null)!==103||($info['blocked_ek_code']??null)!=='EK-RULE-003') throw new Problem(503,'trial_unverified',$code);
            $details=$info['details']??null;
            if ($rule==='custom_rule'&&($info['reason']??null)==='custom_rule_failed'&&
                $details===['handler'=>RuleRegistration::HANDLER,'args'=>['box_size'=>RuleRegistration::BOX_SIZE]]) {
                $safe=$details;
            } elseif ($rule==='context_value'&&($info['reason']??null)==='context_value_failed'&&
                $details===['key'=>'quantity','operator'=>'>=','value'=>RuleRegistration::BOX_SIZE,'actual'=>$candidate['quantity'],'has_key'=>true]) {
                $safe=$details;
            } else throw new Problem(503,'trial_unverified',$code);
            $rejection=['ekCode'=>$e->code(),'rule'=>$rule,'reason'=>$info['reason'],'blockedEkCode'=>$info['blocked_ek_code'],'details'=>$safe];
        }
        // The discarded SDK copy must not be mistaken for a persisted transition.
        if ($state->toArray()!==$before||$this->requireRun($owner,$handle,$revision)!==$row) throw new Problem(409,'stale_revision');
        return ['workspaceId'=>$workspaceId,'runId'=>$handle,'revision'=>$revision,'graphCode'=>self::CODE,
            'graphRevision'=>$this->graph->graphVersion,'definitionChecksum'=>$this->checksum,'extensionChecksum'=>$this->extensionChecksum,
            'lang'=>$lang,'provenance'=>'isolated-trial-navigation','edgeId'=>103,'nodeId'=>$state->currentNodeId,
            'history'=>$state->history->toArray(),'confirmedContext'=>$state->context->toArray(),'candidateContext'=>$candidate,
            'outcome'=>$result===null?'rejected':'accepted','observed'=>$result,'rejection'=>$rejection];
    }

    public function choose(?string $token, string $workspaceId, string $handle, string $revision, int $edgeId, string $lang, array $candidate): array
    {
        $candidate=self::candidate($candidate);
        return $this->tx(function() use ($token,$workspaceId,$handle,$revision,$edgeId,$lang,$candidate) {
            $owner = $this->owner($token,$workspaceId);
            $row = $this->requireRun($owner,$handle,$revision);
            $state = $this->hydrate($row);
            [$store,$client,$dto] = $this->restore($row,$state,$lang);
            if ($dto->isTerminal) throw new Problem(409, 'run_terminal');
            if (!isset($this->graph->edgesById[$edgeId])) throw new Problem(400, 'invalid_edge');
            try { $nextDto = $client->navigate($dto,$edgeId,$candidate); }
            catch (SdkException $e) {
                if ($store->load($row['engine_id'])?->toArray() === $state->toArray() &&
                    in_array($e->code(),['EK-SEC-NAV-001','EK-SEC-NAV-002','EK-SEC-CYC-001'],true)) throw new Problem(422,'transition_rejected',$e->code());
                throw new Problem(503,'run_reconciliation_required',$e->code());
            }
            $next = $store->load($row['engine_id']) ?? throw new RuntimeException('SDK navigation not stored');
            if (self::candidate($next->context->toArray())!==$candidate) throw new Problem(503,'run_reconciliation_required');
            $row['revision'] = $this->revision($next,$handle);
            $this->query('UPDATE custom_rule_runs SET state_json=?,revision=? WHERE handle=?',
                [$this->snapshot($next),$row['revision'],$handle]);
            return $this->view($row,$next,$nextDto,$owner['id']);
        });
    }

    public function reset(?string $token, string $workspaceId, string $handle, string $revision, string $lang): array
    {
        return $this->tx(function() use ($token,$workspaceId,$handle,$revision,$lang) {
            $owner = $this->owner($token,$workspaceId);
            $row = $this->requireRun($owner,$handle,$revision);
            // Explicit reset replaces exactly this owned run, not the visitor or any other demo.
            $this->query('DELETE FROM custom_rule_runs WHERE handle=?',[$row['handle']]);
            return $this->fresh($owner,$lang);
        });
    }
}
