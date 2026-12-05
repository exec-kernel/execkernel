<?php
declare(strict_types=1);

namespace Showcase\ChartLab;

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
final class ChartLabService
{
    private const CODE = 'chart-lab';
    private const TTL = PluginRegistration::TTL;
    private const INITIAL = ['dataset'=>'production'];
    private const NODES=[10,20,30,40,90];
    private const EDGES=[101,201,301,401];
    private PDO $db;
    private VisitorStore $visitors;
    private ArrayGraphLoader $loader;
    private Graph $graph;
    private string $checksum;
    private string $digest;
    private string $sourceJson;
    private array $extensionFiles;
    private string $extensionChecksum;
    private SessionStatePersistenceSerializer $serializer;
    private \Closure $beforeCommit;

    public function __construct(string $dataDir, string $root, ?callable $beforeCommit = null)
    {
        $raw = file_get_contents($root.'/graphs/chart-lab.v1.json');
        if ($raw === false) throw new RuntimeException('Missing graph');
        $this->sourceJson = $raw;
        $this->extensionFiles=PluginRegistration::sources();
        $this->extensionChecksum=hash('sha256',json_encode($this->extensionFiles,JSON_THROW_ON_ERROR));
        $this->digest=hash('sha256',hash('sha256',$raw).':'.$this->extensionChecksum);
        $definition=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        if (($definition['conditions']??null)!==[] || ($definition['outputs']??null)!==[] ||
            ($definition['strict_validation']??null)!==true) throw new RuntimeException('Unexpected fixed graph');
        $this->loader = PluginRegistration::loader($definition);
        $this->graph = $this->loader->load(self::CODE);
        if ($this->graph->graphId !== 62106 || $this->graph->graphVersion !== '1.0.0') throw new RuntimeException('Unexpected graph');
        $this->checksum = GraphChecksumCalculator::calculate($this->graph);
        $this->serializer = new SessionStatePersistenceSerializer();
        $this->beforeCommit = $beforeCommit === null ? static fn()=>null : \Closure::fromCallable($beforeCommit);
        $this->db = new PDO('sqlite:'.$dataDir.'/workspace.sqlite');
        $this->visitors = new VisitorStore($this->db, self::TTL);
        $this->db->exec('CREATE TABLE IF NOT EXISTS chart_lab_runs (
            owner_hash TEXT PRIMARY KEY REFERENCES visitors(token_hash) ON DELETE CASCADE,
            handle TEXT NOT NULL UNIQUE, engine_id TEXT NOT NULL UNIQUE,
            mode TEXT NOT NULL CHECK(mode IN (\'base\',\'plugin\')), definition_digest TEXT NOT NULL, state_json TEXT NOT NULL, revision TEXT NOT NULL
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
        $row = $this->query('SELECT * FROM chart_lab_runs WHERE owner_hash=?', [$owner])->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function engine(string $mode): ExecKernel
    {
        return PluginRegistration::engine($mode);
    }

    private function client(InMemorySessionStore $store, string $mode='base', ?string $id = null): ExecKernelLocalClient
    {
        $engine = $this->engine($mode);
        return new ExecKernelLocalClient(new ExecKernelLocalAdapter($engine, $this->loader, $store, sessionIdFactory:$id === null ? null : static fn()=>$id));
    }

    private function revision(SessionState $state, string $handle, string $mode): string
    {
        return (new HashStateVersioning(new InMemorySessionStore(),$handle.':'.$mode))->hash($state) ?? throw new RuntimeException('Missing state hash');
    }

    private function snapshot(SessionState $state): string
    {
        return json_encode($this->serializer->serialize($state, graphCode:self::CODE, engineVersion:'1.0.0'), JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
    }

    private function hydrate(array $row): SessionState
    {
        if (!in_array($row['mode'],['base','plugin'],true) || !hash_equals($row['definition_digest'],hash('sha256',$this->digest.':'.$row['mode']))) throw new Problem(503, 'definition_changed');
        try {
            $state = $this->serializer->deserialize($this->serializer->decode($row['state_json']));
            $history = $state->history->toArray();
            if ($state->graphCode !== self::CODE || $state->flowId !== $this->graph->graphId ||
                $state->graphVersion !== $this->graph->graphVersion || $state->dslVersion !== $this->graph->dslVersion ||
                !self::validContext($state->context->toArray(),$state->currentNodeId) || count($history['nodes']) !== count($history['edges'])+1 ||
                $history['nodes'][0] !== $this->graph->rootNodeId || end($history['nodes']) !== $state->currentNodeId ||
                !isset($this->graph->nodesById[$state->currentNodeId]) ||
                $history['nodes']!==array_slice(self::NODES,0,count($history['nodes'])) ||
                $history['edges']!==array_slice(self::EDGES,0,count($history['edges'])) ||
                !hash_equals($row['revision'],$this->revision($state,$row['handle'],$row['mode']))) throw new RuntimeException('Invalid snapshot');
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
        $client = $this->client($store,$row['mode']);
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
        $extra=$payload->extras??[];
        if (array_key_exists('chart',$extra)!==($row['mode']==='plugin')) throw new RuntimeException('Unexpected extension payload');
        if ($row['mode']==='plugin' && (!is_array($extra['chart']) || ($extra['chart']['schema']??null)!=='chart-lab.v1')) throw new RuntimeException('Unexpected chart schema');
        return [
            'workspaceId'=>$workspace, 'runId'=>$row['handle'], 'revision'=>$row['revision'],
            'graphCode'=>self::CODE, 'graphRevision'=>$this->graph->graphVersion, 'definitionChecksum'=>$this->checksum,'extensionChecksum'=>$this->extensionChecksum,
            'lang'=>$dto->lang,'mode'=>$row['mode'],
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
            'extension'=>['name'=>'showcase-chart-lab','version'=>'1.0.0','capability'=>'output_hook','modes'=>['base','plugin'],'files'=>PluginRegistration::FILES]];
    }

    /** Only the exact, already loaded fixture and its canonical RC2 export. */
    public function source(): array
    {
        return ['graphCode'=>self::CODE,'graphRevision'=>$this->graph->graphVersion,'checksum'=>$this->checksum,'extensionChecksum'=>$this->extensionChecksum,
            'json'=>$this->sourceJson,'dsl'=>(new FlowDslExporter())->export($this->graph),
            'files'=>$this->extensionFiles];
    }

    private function fresh(array $owner, string $lang, string $mode): array
    {
        $row = ['handle'=>bin2hex(random_bytes(16)), 'engine_id'=>bin2hex(random_bytes(20)), 'mode'=>$mode];
        $store = new InMemorySessionStore();
        $dto = $this->client($store,$mode,$row['engine_id'])->start(self::CODE, self::INITIAL, $lang);
        $state = $store->load($row['engine_id']) ?? throw new RuntimeException('SDK start not stored');
        $row['revision'] = $this->revision($state,$row['handle'],$row['mode']);
        $this->query('INSERT INTO chart_lab_runs VALUES(?,?,?,?,?,?,?)',
            [$owner['hash'],$row['handle'],$row['engine_id'],$mode,hash('sha256',$this->digest.':'.$mode),$this->snapshot($state),$row['revision']]);
        return $this->view($row,$state,$dto,$owner['id']);
    }

    // Automatic entry calls start once a workspace is known; reload resumes instead of discarding progress.
    public function start(?string $token, string $workspaceId, string $lang, string $mode): array
    {
        $mode=self::mode($mode);
        return $this->tx(function() use ($token,$workspaceId,$lang,$mode) {
            $owner = $this->owner($token,$workspaceId);
            $row = $this->row($owner['hash']);
            if ($row === null) return $this->fresh($owner,$lang,$mode);
            if ($row['mode']!==$mode) throw new Problem(409,'mode_changed');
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

    private static function validContext(array $v,int $node): bool
    {
        $index=array_search($node,self::NODES,true);
        if ($index===false || ($v['dataset']??null)!=='production' ||
            array_keys($v)!==['dataset',...array_slice(ChartPayloadHook::KEYS,0,$index)]) return false;
        foreach (array_slice($v,1) as $quantity) if (!is_int($quantity)||$quantity<0||$quantity>1000) return false;
        return true;
    }

    private static function mode(string $mode): string
    {
        if (!in_array($mode,['base','plugin'],true)) throw new Problem(400,'invalid_mode');
        return $mode;
    }

    public function choose(?string $token, string $workspaceId, string $handle, string $revision, int $edgeId, string $lang, int $quantity): array
    {
        if ($quantity<0||$quantity>1000) throw new Problem(400,'invalid_quantity');
        return $this->tx(function() use ($token,$workspaceId,$handle,$revision,$edgeId,$lang,$quantity) {
            $owner = $this->owner($token,$workspaceId);
            $row = $this->requireRun($owner,$handle,$revision);
            $state = $this->hydrate($row);
            [$store,$client,$dto] = $this->restore($row,$state,$lang);
            if ($dto->isTerminal) throw new Problem(409, 'run_terminal');
            $index=array_search($state->currentNodeId,self::NODES,true);
            if ($index===false || (self::EDGES[$index]??null)!==$edgeId) throw new Problem(400,'invalid_edge');
            $candidate=[ChartPayloadHook::KEYS[$index]=>$quantity];
            $expected=array_merge($state->context->toArray(),$candidate);
            try { $nextDto = $client->navigate($dto,$edgeId,$candidate); }
            catch (SdkException $e) {
                if ($store->load($row['engine_id'])?->toArray() === $state->toArray() &&
                    in_array($e->code(),['EK-SEC-NAV-001','EK-SEC-NAV-002','EK-SEC-CYC-001'],true)) throw new Problem(422,'transition_rejected',$e->code());
                throw new Problem(503,'run_reconciliation_required',$e->code());
            }
            $next = $store->load($row['engine_id']) ?? throw new RuntimeException('SDK navigation not stored');
            if ($next->context->toArray()!==$expected||!self::validContext($expected,$next->currentNodeId)) throw new Problem(503,'run_reconciliation_required');
            $row['revision'] = $this->revision($next,$handle,$row['mode']);
            $this->query('UPDATE chart_lab_runs SET state_json=?,revision=? WHERE handle=?',
                [$this->snapshot($next),$row['revision'],$handle]);
            return $this->view($row,$next,$nextDto,$owner['id']);
        });
    }

    public function reset(?string $token, string $workspaceId, string $handle, string $revision, string $lang, string $mode): array
    {
        $mode=self::mode($mode);
        return $this->tx(function() use ($token,$workspaceId,$handle,$revision,$lang,$mode) {
            $owner = $this->owner($token,$workspaceId);
            $row = $this->requireRun($owner,$handle,$revision);
            // Explicit reset replaces exactly this owned run, not the visitor or any other demo.
            $this->query('DELETE FROM chart_lab_runs WHERE handle=?',[$row['handle']]);
            return $this->fresh($owner,$lang,$mode);
        });
    }
}
