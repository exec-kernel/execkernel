import {createHash,randomBytes} from 'node:crypto';
import {DatabaseSync} from 'node:sqlite';
import {ExecKernelClient,ExecKernelError,type Session,type Context,type GraphInspectResponse} from '@execkernel/sdk';
import {VisitorStore} from './shared/visitor-store';
import {initialContext,materialize,slotFacts,type Agenda} from './agenda';
export type Lang='en'|'es';
export type Engine=Pick<ExecKernelClient,'startSession'|'restoreSession'|'destroy'|'inspect'>;
export type EngineFactory=(lang:Lang)=>Engine;
export class Problem extends Error{
 constructor(public readonly status:number,public readonly code:string,public readonly ekCode?:string){super(code);}
}
const graphCode='booking-assistant',version='1.0.0',ttl=3600,unknownBudget=20;
const hash=(s:string)=>createHash('sha256').update(s).digest('hex');
const seconds=()=>Math.floor(Date.now()/1000);
const keys=['service_code','slot_id','slot_start_epoch','slot_service_available','lead_seconds','slot_reselected'] as const;
type Phase='starting'|'active'|'advancing'|'deleting';
type Row={handle:string;owner_hash:string;engine_id:string;expires_at:number;service_id:string;phase:Phase;confirmed_revision:string|null;intent:string|null};
type Owner={token_hash:string;expires_at:number};
type Intent={revision:string;edgeId:number;target:number|null;nodes:number[];edges:number[];context:Context;createdAt:number};
type Recovery='start_uncertain'|'transition_uncertain'|'delete_uncertain'|'case_reconciliation_required'|null;
function canonical(v:unknown):unknown{
 if(Array.isArray(v))return v.map(canonical);
 if(v!==null&&typeof v==='object')return Object.fromEntries(Object.keys(v).sort().map(k=>[k,canonical((v as Record<string,unknown>)[k])]));
 return v;
}
const same=(a:unknown,b:unknown)=>JSON.stringify(canonical(a))===JSON.stringify(canonical(b));
const ek=(e:unknown)=>e instanceof ExecKernelError?e.ekCode:undefined;
const uncertain=(e?:unknown)=>new Problem(503,'case_reconciliation_required',ek(e));
function knownRejection(e:unknown){
 return e instanceof ExecKernelError&&((e.ekCode==='EK-SEC-NAV-002'&&e.context.http===403)||(e.ekCode==='EK-SEC-NAV-001'&&e.context.http===400)||(e.ekCode==='EK-SEC-CYC-001'&&e.context.http===409));
}
const selectRows=`SELECT o.handle,o.owner_hash,o.engine_id,o.expires_at,c.service_id,c.phase,c.confirmed_revision,c.intent
 FROM owned_sessions o JOIN booking_cases c ON c.handle=o.handle WHERE o.graph_code=?`;
export class BookingService{
 private readonly visitors:VisitorStore;
 private busy=false;
 constructor(private readonly db:DatabaseSync,private readonly agenda:Agenda,private readonly engine:EngineFactory,
  private readonly workspaceClock:()=>number=seconds,private readonly factClock:()=>number=seconds){
  this.visitors=new VisitorStore(db,ttl);
  db.exec(`CREATE TABLE IF NOT EXISTS booking_cases(
   handle TEXT PRIMARY KEY REFERENCES owned_sessions(handle) ON DELETE CASCADE,
   service_id TEXT NOT NULL,phase TEXT NOT NULL CHECK(phase IN ('starting','active','advancing','deleting')),
   confirmed_revision TEXT,intent TEXT
  );
  CREATE UNIQUE INDEX IF NOT EXISTS booking_one_case ON owned_sessions(owner_hash) WHERE graph_code='booking-assistant';
  CREATE TABLE IF NOT EXISTS booking_unknown_starts(id INTEGER PRIMARY KEY CHECK(id=1),abandoned INTEGER NOT NULL);
  INSERT OR IGNORE INTO booking_unknown_starts VALUES(1,0);`);
 }
 async run<T>(fn:()=>Promise<T>|T):Promise<T>{
  const deadline=performance.now()+2000;
  while(this.busy){if(performance.now()>=deadline)throw new Problem(503,'workspace_busy');await new Promise(r=>setTimeout(r,15));}
  this.busy=true;try{return await fn();}finally{this.busy=false;}
 }
 private tx<T>(fn:()=>T):T{
  this.db.exec('BEGIN IMMEDIATE');try{const r=fn();this.db.exec('COMMIT');return r;}catch(e){try{this.db.exec('ROLLBACK');}catch{}throw e;}
 }
 health(){this.visitors.health();}
 catalog(){return {timezone:this.agenda.timezone,services:this.agenda.services,policy:{minimumLeadSeconds:86400,windowSeconds:120}};}
 private service(id:string){
  const s=this.agenda.services.find(x=>x.id===id);if(!s)throw new Problem(404,'service_not_found');return s;
 }
 private owner(token:string|undefined,required=true):Owner|null{
  const r=typeof token==='string'&&/^[a-f0-9]{64}$/.test(token)?
   this.db.prepare('SELECT token_hash,expires_at FROM visitors WHERE token_hash=? AND expires_at>?').get(hash(token),this.workspaceClock()):undefined;
  if(!r){if(required)throw new Problem(409,'workspace_required');return null;}
  return {token_hash:String(r.token_hash),expires_at:Number(r.expires_at)};
 }
 private row(owner:string):Row|null{return (this.db.prepare(selectRows+' AND o.owner_hash=?').get(graphCode,owner) as Row|undefined)??null;}
 private unknown(row:Row){return row.engine_id==='intent:'+row.handle;}
 private countUnknown(){
  const abandoned=Number(this.db.prepare('SELECT abandoned FROM booking_unknown_starts WHERE id=1').get()?.abandoned);
  const pending=Number(this.db.prepare("SELECT COUNT(*) AS n FROM owned_sessions WHERE graph_code=? AND engine_id='intent:'||handle").get(graphCode)?.n);
  return abandoned+pending;
 }
 private async remove(row:Row){
  if(this.unknown(row)){
   this.tx(()=>{this.db.prepare('UPDATE booking_unknown_starts SET abandoned=abandoned+1 WHERE id=1').run();this.db.prepare('DELETE FROM owned_sessions WHERE handle=?').run(row.handle);});
   return;
  }
  this.db.prepare("UPDATE booking_cases SET phase='deleting' WHERE handle=?").run(row.handle);
  try{if(!await this.engine('en').destroy(row.engine_id))throw uncertain();}catch(e){throw uncertain(e);}
  this.db.prepare('DELETE FROM owned_sessions WHERE handle=?').run(row.handle);
 }
 private async cleanup(){
  const r=this.db.prepare(selectRows+' AND o.expires_at<=? ORDER BY o.expires_at,o.handle LIMIT 1').get(graphCode,this.workspaceClock()) as Row|undefined;
  if(r)try{await this.remove(r);}catch{}
 }
 async workspace(token?:string){await this.cleanup();return this.visitors.open(token,this.workspaceClock());}
 async reset(token:string|undefined,acknowledgeUnknown:boolean){
  const owner=this.owner(token)!;const row=this.row(owner.token_hash);
  if(row){if(this.unknown(row)&&!acknowledgeUnknown)throw new Problem(409,'start_uncertain');await this.remove(row);}
  return this.visitors.reset(token,this.workspaceClock());
 }
 private revision(row:Row,s:Session){return hash(row.handle+':'+JSON.stringify(canonical(s.state)));}
 private validate(row:Row,s:Session){
  const p=s.currentPayload,h=s.history,c=s.context,createdAt=s.state.created_at;
  if(s.sessionId!==row.engine_id||s.state.graph_code!==graphCode||s.state.graph_version!==version||!p||
   !h||!('nodes' in h)||!('edges' in h)||!Array.isArray(h.nodes)||!Array.isArray(h.edges)||h.nodes.length!==h.edges.length+1||
   h.nodes[0]!==10||h.nodes.at(-1)!==p.nodeId||!c||Object.keys(c).length!==keys.length||c.service_code!==row.service_id||
   typeof createdAt!=='number'||!Number.isSafeInteger(createdAt)||createdAt<=0||
   typeof c.slot_id!=='string'||typeof c.lead_seconds!=='number'||!Number.isSafeInteger(c.lead_seconds)||
   typeof c.slot_start_epoch!=='number'||!Number.isSafeInteger(c.slot_start_epoch)||typeof c.slot_service_available!=='boolean'||typeof c.slot_reselected!=='boolean')throw uncertain();
  if((p.type==='node'&&![10,20,30,40].includes(p.nodeId))||(p.type==='terminal'&&![90,91,92].includes(p.nodeId)))throw uncertain();
  const calendar=materialize(this.agenda,row.service_id,createdAt);
  // Check identity and integrity of committed fixture facts, not the motor's eligibility predicates.
  const selected=h.edges.includes(101),reselected=h.edges.includes(301);
  if(!selected){
   if(!same(c,initialContext(row.service_id)))throw uncertain();
  }else{
   const slot=calendar.slots.find(x=>x.id===c.slot_id);
   if(!slot||c.slot_start_epoch!==slot.startEpoch||c.slot_service_available!==slot.offered||c.slot_reselected!==reselected)throw uncertain();
  }
  const facts={service_code:row.service_id,slot_id:c.slot_id,slot_start_epoch:c.slot_start_epoch,slot_service_available:c.slot_service_available,lead_seconds:c.lead_seconds,slot_reselected:c.slot_reselected};
  return {p,h:{nodes:h.nodes,edges:h.edges},c:facts,createdAt,calendar};
 }
 private active(row:Row,s:Session){
  this.validate(row,s);
  this.db.prepare("UPDATE booking_cases SET phase='active',confirmed_revision=?,intent=NULL WHERE handle=?").run(this.revision(row,s),row.handle);
 }
 private view(row:Row,s:Session){
  const {p,h,c,createdAt,calendar}=this.validate(row,s);
  const common={type:p.type,nodeId:p.nodeId,title:p.title,subtitle:p.subtitle,description:p.description};
  const payload=p.type==='node'?{...common,edges:p.edges.map(e=>({id:e.id,from:e.from,to:e.to,label:e.label,labels:e.labels?.map(l=>({text:l.text,description:l.description})),availability:e.availability,enabled:e.enabled,disabledReason:e.disabledReason}))}
   :{...common,outputs:p.outputs.map(o=>({type:o.type,label:o.label,content:o.content,lang:o.lang}))};
  return {caseId:row.handle,revision:this.revision(row,s),graphCode,service:this.service(row.service_id),createdAt,agenda:calendar,
   state:{nodeId:p.nodeId,isTerminal:p.type==='terminal',context:c,history:h,graphVersion:s.state.graph_version},payload};
 }
 private async restore(row:Row,lang:Lang){
  try{const s=await this.engine(lang).restoreSession(row.engine_id);this.validate(row,s);return s;}catch(e){throw uncertain(e);}
 }
 private reconcile(row:Row,s:Session):Recovery{
  const {p,h,c,createdAt}=this.validate(row,s),revision=this.revision(row,s);
  if(row.phase==='starting'){
   if(p.nodeId!==10||h.edges.length!==0)throw uncertain();
   this.active(row,s);return null;
  }
  if(row.phase==='advancing'){
   const i=JSON.parse(row.intent??'null') as Intent|null;
   if(!i||i.revision!==row.confirmed_revision)throw uncertain();
   if(revision===i.revision)return 'transition_uncertain';
   // Never attribute an arbitrary revision change to a pending action; compare exact history and facts.
   if(i.target===null||p.nodeId!==i.target||createdAt!==i.createdAt||
     !same(h.nodes,[...i.nodes,i.target])||!same(h.edges,[...i.edges,i.edgeId])||!same(c,i.context))throw uncertain();
   this.active(row,s);return null;
  }
  if(row.phase!=='active'||revision!==row.confirmed_revision)throw uncertain();
  return null;
 }
 private envelope(caseView:ReturnType<BookingService['view']>|null,recovery:Recovery){
  return {case:caseView,recovery,serverNow:this.factClock()};
 }
 async read(token:string|undefined,lang:Lang){
  const o=this.owner(token,false),row=o&&this.row(o.token_hash);
  if(!row)return this.envelope(null,null);
  if(this.unknown(row))return this.envelope(null,'start_uncertain');
  if(row.phase==='deleting')return this.envelope(null,'delete_uncertain');
  try{const s=await this.restore(row,lang),r=this.reconcile(row,s);return this.envelope(this.view(row,s),r);}
  catch{return this.envelope(null,'case_reconciliation_required');}
 }
 async start(token:string|undefined,serviceId:string,lang:Lang){
  this.service(serviceId);this.owner(token);await this.cleanup();
  const owner=this.owner(token)!;const existing=this.row(owner.token_hash);
  if(existing)throw new Problem(409,this.unknown(existing)?'start_uncertain':'case_exists');
  if(this.countUnknown()>=unknownBudget)throw new Problem(503,'start_capacity_reached');
  const handle=randomBytes(16).toString('hex');
  this.tx(()=>{
   this.db.prepare('INSERT INTO owned_sessions VALUES (?,?,?,?,?)').run(handle,owner.token_hash,'intent:'+handle,graphCode,owner.expires_at);
   this.db.prepare("INSERT INTO booking_cases VALUES (?,?,'starting',NULL,NULL)").run(handle,serviceId);
  });
  try{
   const s=await this.engine(lang).startSession(initialContext(serviceId));
   if(!s.sessionId)throw uncertain();
   this.db.prepare('UPDATE owned_sessions SET engine_id=? WHERE handle=?').run(s.sessionId,handle);
   const row=this.row(owner.token_hash)!;
   this.reconcile(row,s);return this.envelope(this.view(row,s),null);
  }catch(e){throw new Problem(503,'start_uncertain',ek(e));}
 }
 async next(token:string|undefined,handle:string,revision:string,edgeId:number,lang:Lang,slotId?:string){
  const owner=this.owner(token)!;const row=this.row(owner.token_hash);
  if(!row||row.handle!==handle)throw new Problem(404,'case_not_found');
  if(this.unknown(row))throw new Problem(409,'start_uncertain');
  if(row.phase==='deleting')throw new Problem(409,'delete_uncertain');
  const s=await this.restore(row,lang),r=this.reconcile(row,s);
  if(r)throw new Problem(409,r);
  if(this.revision(row,s)!==revision)throw new Problem(409,'stale_revision');
  const {p,h,c,createdAt,calendar}=this.validate(row,s);
  if(p.type==='terminal')throw new Problem(409,'case_terminal');
  const choosing=edgeId===101||edgeId===301;
  if(choosing!==(slotId!==undefined))throw new Problem(400,'invalid_slot');
  let updates:Context={};
  if(choosing){
   const slot=calendar.slots.find(x=>x.id===slotId);
   if(!slot)throw new Problem(404,'slot_not_found');
   updates=slotFacts(slot,this.factClock(),edgeId===301);
  }else if(edgeId===201||edgeId===401){
   const slot=calendar.slots.find(x=>x.id===c.slot_id);
   // If attempted from another stage with no slot, let the SDK reject that edge.
   if(slot)updates={lead_seconds:slot.startEpoch-this.factClock()};
  }
  const intent:Intent={revision,edgeId,target:p.edges.find(e=>e.id===edgeId)?.to??null,nodes:h.nodes,edges:h.edges,context:{...c,...updates},createdAt};
  this.db.prepare("UPDATE booking_cases SET phase='advancing',intent=? WHERE handle=?").run(JSON.stringify(intent),handle);
  try{await s.selectEdge(edgeId,updates);}
  catch(e){
   if(knownRejection(e)){
    const actual=await this.restore(row,lang);
    if(this.revision(row,actual)===revision){this.active(row,actual);throw new Problem(422,'transition_rejected',ek(e));}
   }
   throw uncertain(e);
  }
  const pending=this.row(owner.token_hash)!;
  const actual=await this.restore(pending,lang),recovery=this.reconcile(pending,actual);
  if(recovery)throw uncertain();
  return this.envelope(this.view(pending,actual),null);
 }
 private projectGraph(g:GraphInspectResponse){
  return {nodes:g.nodes.map(n=>({id:n.id,isTerminal:n.isTerminal})),edges:g.edges.map(e=>({id:e.id,fromNode:e.fromNode,toNode:e.toNode})),labels:g.labels.map(l=>({edgeId:l.edgeId,lang:l.lang,text:l.text}))};
 }
 async inspect(token:string|undefined,lang:Lang){
  const graph=this.projectGraph(await this.engine(lang).inspect()),result=await this.read(token,lang);
  const base={mode:'remote',graphCode,graph,recovery:result.recovery,serverNow:result.serverNow};
  return result.case?{...base,provenance:'active-session',state:result.case.state,payload:result.case.payload}:{...base,provenance:'sdk-inspect'};
 }
}
