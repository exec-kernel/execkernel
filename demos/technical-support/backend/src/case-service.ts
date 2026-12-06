import { createHash, randomBytes } from 'node:crypto';
import { DatabaseSync } from 'node:sqlite';
import { ExecKernelClient, ExecKernelError, type Session, type Context, type GraphInspectResponse } from '@execkernel/sdk';
import { VisitorStore } from './shared/visitor-store';

export type Lang='en'|'es';
export type Scenario={id:string;name:Record<Lang,string>;description:Record<Lang,string>;facts:Context};
export type Engine=Pick<ExecKernelClient,'startSession'|'restoreSession'|'destroy'|'inspect'>;
export type EngineFactory=(lang:Lang)=>Engine;
export class Problem extends Error{
 constructor(public readonly status:number,public readonly code:string,public readonly ekCode?:string){super(code);}
}
const graphCode='technical-support', version='1.0.0';
const ttl=3600;
const unknownBudget=20; // persistent safety cap, not a promise of remote GC
const hash=(v:string)=>createHash('sha256').update(v).digest('hex');
const seconds=()=>Math.floor(Date.now()/1000);
const keys=['scenario_id','scope','wifi_connected','operator_incident','router_online','dns_ok','connection_restored'] as const;
type Phase='starting'|'active'|'advancing'|'deleting';
type Row={handle:string;owner_hash:string;engine_id:string;expires_at:number;scenario_id:string;phase:Phase;expected_revision:string|null};
type Owner={token_hash:string;expires_at:number};
function canonical(v:unknown):unknown{
 if(Array.isArray(v))return v.map(canonical);
 if(v!==null&&typeof v==='object')return Object.fromEntries(Object.keys(v).sort().map(k=>[k,canonical((v as Record<string,unknown>)[k])]));
 return v;
}
function ek(e:unknown):string|undefined{return e instanceof ExecKernelError?e.ekCode:undefined;}
function remoteProblem(e:unknown):Problem{
 return new Problem(503,'case_reconciliation_required',ek(e));
}
function knownRejection(e:unknown):boolean{
 return e instanceof ExecKernelError&&(
  (e.ekCode==='EK-SEC-CYC-001'&&e.context.http===409)||
  (e.ekCode==='EK-SEC-NAV-002'&&e.context.http===403)||
  (e.ekCode==='EK-SEC-NAV-001'&&e.context.http===400)
 );
}
export class CaseService{
 private readonly visitors:VisitorStore;
 private busy=false;
 constructor(private readonly db:DatabaseSync,private readonly scenarios:readonly Scenario[],
  private readonly engine:EngineFactory,private readonly clock:()=>number=seconds){
  this.visitors=new VisitorStore(db,ttl);
  db.exec(`CREATE TABLE IF NOT EXISTS support_cases(
    handle TEXT PRIMARY KEY REFERENCES owned_sessions(handle) ON DELETE CASCADE,
    scenario_id TEXT NOT NULL, phase TEXT NOT NULL CHECK(phase IN ('starting','active','advancing','deleting')),
    expected_revision TEXT
  );
  CREATE UNIQUE INDEX IF NOT EXISTS support_one_case ON owned_sessions(owner_hash) WHERE graph_code='technical-support';
  CREATE TABLE IF NOT EXISTS support_unknown_starts(id INTEGER PRIMARY KEY CHECK(id=1), abandoned INTEGER NOT NULL);
  INSERT OR IGNORE INTO support_unknown_starts VALUES (1,0)`);
 }
 /** One runtime, one serialized operation boundary. Bounded wait; no SQL transaction across await. */
 async run<T>(fn:()=>Promise<T>|T):Promise<T>{
  const deadline=performance.now()+2000;
  while(this.busy){
   if(performance.now()>=deadline)throw new Problem(503,'workspace_busy');
   await new Promise(r=>setTimeout(r,15));
  }
  this.busy=true;
  try{return await fn();}finally{this.busy=false;}
 }
 private tx<T>(fn:()=>T):T{
  this.db.exec('BEGIN IMMEDIATE');
  try{const r=fn();this.db.exec('COMMIT');return r;}
  catch(e){try{this.db.exec('ROLLBACK');}catch{}throw e;}
 }
 health(){this.visitors.health();}
 catalog(){return {scenarios:this.scenarios.map(({id,name,description})=>({id,name,description}))};}
 private scenario(id:string):Scenario{
  const s=this.scenarios.find(x=>x.id===id);
  if(!s)throw new Problem(404,'scenario_not_found');
  return s;
 }
 private owner(token:string|undefined,required=true):Owner|null{
  const row=typeof token==='string'&&/^[a-f0-9]{64}$/.test(token)?
   this.db.prepare('SELECT token_hash,expires_at FROM visitors WHERE token_hash=? AND expires_at>?').get(hash(token),this.clock()):undefined;
  if(!row){if(required)throw new Problem(409,'workspace_required');return null;}
  return {token_hash:String(row.token_hash),expires_at:Number(row.expires_at)};
 }
 private row(owner:string):Row|null{
  return (this.db.prepare(`SELECT o.handle,o.owner_hash,o.engine_id,o.expires_at,c.scenario_id,c.phase,c.expected_revision
    FROM owned_sessions o JOIN support_cases c ON c.handle=o.handle WHERE o.graph_code=? AND o.owner_hash=?`).get(graphCode,owner) as Row|undefined)??null;
 }
 private unknown(row:Row){return row.engine_id==='intent:'+row.handle;}
 private countUnknown():number{
  const n=this.db.prepare('SELECT abandoned FROM support_unknown_starts WHERE id=1').get();
  const pending=this.db.prepare(`SELECT COUNT(*) AS n FROM support_cases WHERE phase='starting'`).get();
  return Number(n?.abandoned)+Number(pending?.n);
 }
 private abandon(row:Row){
  // Retain a durable count of possibly orphaned remote starts even after local reset.
  this.tx(()=>{
   this.db.prepare('UPDATE support_unknown_starts SET abandoned=abandoned+1 WHERE id=1').run();
   this.db.prepare('DELETE FROM owned_sessions WHERE handle=?').run(row.handle);
  });
 }
 private async remove(row:Row){
  if(this.unknown(row)){this.abandon(row);return;}
  this.db.prepare("UPDATE support_cases SET phase='deleting' WHERE handle=?").run(row.handle);
  try{
   if(!await this.engine('en').destroy(row.engine_id))throw new Problem(503,'case_reconciliation_required');
  }catch(e){throw remoteProblem(e);}
  this.db.prepare('DELETE FROM owned_sessions WHERE handle=?').run(row.handle);
 }
 private async cleanup(){
  // One expired mapping per request, bounded remote work. Failed cleanup retains ownership.
  const row=this.db.prepare(`SELECT o.handle,o.owner_hash,o.engine_id,o.expires_at,c.scenario_id,c.phase,c.expected_revision
    FROM owned_sessions o JOIN support_cases c ON c.handle=o.handle
    WHERE o.graph_code=? AND o.expires_at<=? ORDER BY o.expires_at,o.handle LIMIT 1`).get(graphCode,this.clock()) as Row|undefined;
  if(row)try{await this.remove(row);}catch{}
 }
 async workspace(token?:string){
  await this.cleanup();return this.visitors.open(token,this.clock());
 }
 async reset(token:string|undefined,acknowledgeUnknown:boolean){
  const owner=this.owner(token)!;
  const row=this.row(owner.token_hash);
  if(row){
   if(this.unknown(row)&&!acknowledgeUnknown)throw new Problem(409,'start_uncertain');
   await this.remove(row);
  }
  return this.visitors.reset(token,this.clock());
 }
 private validate(row:Row,s:Session){
  const p=s.currentPayload;
  if(s.sessionId!==row.engine_id||s.state.graph_code!==graphCode||s.state.graph_version!==version||!p||
    s.context?.scenario_id!==row.scenario_id)throw new Problem(503,'case_reconciliation_required');
  const fixture=this.scenario(row.scenario_id);
  for(const [k,v] of Object.entries(fixture.facts))if(s.context?.[k]!==v)throw new Problem(503,'case_reconciliation_required');
  const h=s.history;
  if(!h||!('nodes' in h)||!('edges' in h)||!Array.isArray(h.nodes)||!Array.isArray(h.edges))throw new Problem(503,'case_reconciliation_required');
  return {p,h};
 }
 private revision(row:Row,s:Session){return hash(row.handle+':'+JSON.stringify(canonical(s.state)));}
 private view(row:Row,s:Session){
  const {p,h}=this.validate(row,s);
  const scenario=this.scenario(row.scenario_id);
  const common={type:p.type,nodeId:p.nodeId,title:p.title,subtitle:p.subtitle,description:p.description};
  const payload=p.type==='node'?{...common,edges:p.edges.map(e=>({
    id:e.id,from:e.from,to:e.to,label:e.label,labels:e.labels?.map(l=>({text:l.text,description:l.description})),
    availability:e.availability,enabled:e.enabled,disabledReason:e.disabledReason
  }))}:{...common,outputs:p.outputs.map(o=>({type:o.type,label:o.label,content:o.content,lang:o.lang}))};
  const context=Object.fromEntries(keys.filter(k=>Object.hasOwn(s.context??{},k)).map(k=>[k,s.context?.[k]]));
  return {caseId:row.handle,revision:this.revision(row,s),graphCode,
   scenario:{id:scenario.id,name:scenario.name,description:scenario.description},
   state:{nodeId:p.nodeId,isTerminal:p.type==='terminal',context,history:{nodes:h.nodes,edges:h.edges},graphVersion:s.state.graph_version},
   payload};
 }
 private async restore(row:Row,lang:Lang){
  try{const s=await this.engine(lang).restoreSession(row.engine_id);this.validate(row,s);return s;}
  catch(e){throw remoteProblem(e);}
 }
 private setActive(row:Row){this.db.prepare("UPDATE support_cases SET phase='active',expected_revision=NULL WHERE handle=?").run(row.handle);}
 private async current(token:string|undefined,lang:Lang){
  const o=this.owner(token,false);const row=o&&this.row(o.token_hash);
  if(!row)return {row:null,session:null,recovery:null};
  if(this.unknown(row))return {row,session:null,recovery:'start_uncertain' as const};
  if(row.phase==='deleting')return {row,session:null,recovery:'delete_uncertain' as const};
  const session=await this.restore(row,lang);
  if(row.phase==='starting')this.setActive(row);
  if(row.phase==='advancing'){
   // A changed revision confirms progress. Unchanged does not prove an in-flight request failed.
   if(this.revision(row,session)===row.expected_revision)return {row,session,recovery:'transition_uncertain' as const};
   this.setActive(row);
  }
  return {row,session,recovery:null};
 }
 async read(token:string|undefined,lang:Lang){
  const c=await this.current(token,lang);
  return {case:c.row&&c.session?this.view(c.row,c.session):null,recovery:c.recovery};
 }
 async start(token:string|undefined,scenarioId:string,lang:Lang){
  const scenario=this.scenario(scenarioId);
  this.owner(token);await this.cleanup();
  const owner=this.owner(token)!;
  const existing=this.row(owner.token_hash);
  if(existing)throw new Problem(409,this.unknown(existing)?'start_uncertain':'case_exists');
  if(this.countUnknown()>=unknownBudget)throw new Problem(503,'start_capacity_reached');
  const handle=randomBytes(16).toString('hex');
  this.tx(()=>{
   this.db.prepare('INSERT INTO owned_sessions VALUES (?,?,?,?,?)').run(handle,owner.token_hash,'intent:'+handle,graphCode,owner.expires_at);
   this.db.prepare("INSERT INTO support_cases VALUES (?,?,'starting',NULL)").run(handle,scenarioId);
  });
  try{
   const session=await this.engine(lang).startSession({...scenario.facts,scenario_id:scenario.id});
   if(!session.sessionId)throw new Problem(503,'start_uncertain');
   // Persist returned ID before projection or validation, so a later read can reconcile.
   this.db.prepare('UPDATE owned_sessions SET engine_id=? WHERE handle=?').run(session.sessionId,handle);
   const row=this.row(owner.token_hash)!;
   const view=this.view(row,session);
   this.setActive(row);
   return {case:view,recovery:null};
  }catch(e){throw new Problem(503,'start_uncertain',ek(e));}
 }
 async next(token:string|undefined,handle:string,revision:string,edgeId:number,lang:Lang){
  const owner=this.owner(token)!;
  const owned=this.row(owner.token_hash);
  if(!owned||owned.handle!==handle)throw new Problem(404,'case_not_found');
  const c=await this.current(token,lang);
  if(c.recovery)throw new Problem(409,c.recovery);
  if(!c.row||!c.session)throw new Problem(404,'case_not_found');
  const {row,session}=c;
  if(this.revision(row,session)!==revision)throw new Problem(409,'stale_revision');
  if(session.currentPayload?.type==='terminal')throw new Problem(409,'case_terminal');
  // Do not pre-evaluate the graph, including Cycle Breaker; the real SDK/API is authoritative.
  this.db.prepare("UPDATE support_cases SET phase='advancing',expected_revision=? WHERE handle=?").run(revision,handle);
  try{await session.selectEdge(edgeId);}
  catch(e){
   if(knownRejection(e)){
    const actual=await this.restore(row,lang);
    if(this.revision(row,actual)===revision){
     this.setActive(row);throw new Problem(422,'transition_rejected',ek(e));
    }
   }
   throw remoteProblem(e);
  }
  // API next uses the start locale. Restore explicitly for the requested locale.
  // If the read fails, keep advancing intent; read() later reconciles actual progress.
  const actual=await this.restore(row,lang);
  if(this.revision(row,actual)===revision)throw new Problem(503,'case_reconciliation_required');
  const view=this.view(row,actual);this.setActive(row);
  return {case:view,recovery:null};
 }
 private projectGraph(g:GraphInspectResponse){
  return {nodes:g.nodes.map(n=>({id:n.id,isTerminal:n.isTerminal})),
   edges:g.edges.map(e=>({id:e.id,fromNode:e.fromNode,toNode:e.toNode})),
   labels:g.labels.map(l=>({edgeId:l.edgeId,lang:l.lang,text:l.text}))};
 }
 async inspect(token:string|undefined,lang:Lang){
  const graph=this.projectGraph(await this.engine(lang).inspect());
  const result=await this.read(token,lang);
  const base={mode:'remote',graphCode,graph,recovery:result.recovery};
  return result.case?{...base,provenance:'active-session',state:result.case.state,payload:result.case.payload}:
   {...base,provenance:'sdk-inspect'};
 }
}
