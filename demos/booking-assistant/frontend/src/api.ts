import {projectSession,parseInspection,type GraphView,type InspectorModel,type SessionView,type EdgeStatus,type OutputView} from '../shared/contracts/inspection';
import type {Locale} from '../shared/ui/locale';
export type Localized=Record<Locale,string>;
export type Service={id:string;name:Localized;description:Localized;duration_minutes:number};
export type Slot={id:string;dayOffset:number;date:string;timeUtc:string;startEpoch:number;offered:boolean};
export type Agenda={timezone:'UTC';anchorDate:string;slots:Slot[]};
export type Catalog={timezone:'UTC';services:Service[];policy:{minimumLeadSeconds:number;windowSeconds:number}};
export type Edge=EdgeStatus&{label:string;to:number;from:number};
export type Facts={service_code:string;slot_id:string;slot_start_epoch:number;slot_service_available:boolean;lead_seconds:number;slot_reselected:boolean};
export type CaseView={caseId:string;revision:string;graphCode:'booking-assistant';service:Service;createdAt:number;agenda:Agenda;
 state:SessionView&{context:Facts;history:{nodes:number[];edges:number[]}};payload:{type:'node'|'terminal';nodeId:number;title:string;edges:Edge[];outputs:OutputView[]}};
export type Recovery='start_uncertain'|'transition_uncertain'|'delete_uncertain'|'case_reconciliation_required'|null;
export type Result={case:CaseView|null;recovery:Recovery;serverNow:number};
export type Workspace={workspaceId:string;expiresAt:number};
export const contextKeys=['service_code','slot_id','slot_start_epoch','slot_service_available','lead_seconds','slot_reselected'] as const;
const invalid=():never=>{throw new Error('invalid_response');};
function obj(v:unknown):Record<string,unknown>{return v!==null&&typeof v==='object'&&!Array.isArray(v)?v as Record<string,unknown>:invalid();}
function str(v:unknown):string{return typeof v==='string'&&v.length<=16384?v:invalid();}
function bool(v:unknown):boolean{return typeof v==='boolean'?v:invalid();}
function num(v:unknown):number{return typeof v==='number'&&Number.isSafeInteger(v)?v:invalid();}
function positive(v:unknown){const n=num(v);return n>0?n:invalid();}
function list(v:unknown):unknown[]{return Array.isArray(v)&&v.length<=1000?v:invalid();}
export function hex(v:unknown,n:number){const s=str(v);return s.length===n&&/^[a-f0-9]+$/.test(s)?s:invalid();}
function localized(v:unknown):Localized{const x=obj(v);return {en:str(x.en),es:str(x.es)};}
function service(v:unknown):Service{const x=obj(v),id=str(x.id);if(!/^[a-z-]{1,40}$/.test(id))return invalid();return {id,name:localized(x.name),description:localized(x.description),duration_minutes:positive(x.duration_minutes)};}
function date(v:unknown){const s=str(v);if(!/^\d{4}-\d{2}-\d{2}$/.test(s)||!Number.isFinite(Date.parse(s+'T00:00:00Z')))return invalid();return s;}
function parseAgenda(v:unknown,createdAt:number):Agenda{
 const x=obj(v),anchorDate=date(x.anchorDate);
 if(x.timezone!=='UTC'||anchorDate!==new Date(createdAt*1000).toISOString().slice(0,10))return invalid();
 const slots=list(x.slots).map(v=>{
  const s=obj(v),id=str(s.id),dayOffset=num(s.dayOffset),d=date(s.date),timeUtc=str(s.timeUtc),startEpoch=positive(s.startEpoch);
  if(dayOffset<0||dayOffset>3||!/^\d{2}:\d{2}$/.test(timeUtc)||id!=='D'+dayOffset+'-'+timeUtc.replace(':','')||
   Date.parse(d+'T'+timeUtc+':00Z')/1000!==startEpoch||Date.parse(d+'T00:00:00Z')-Date.parse(anchorDate+'T00:00:00Z')!==dayOffset*86400000)return invalid();
  return {id,dayOffset,date:d,timeUtc,startEpoch,offered:bool(s.offered)};
 });
 if(slots.length!==12||new Set(slots.map(s=>s.id)).size!==12||[0,1,2,3].some(day=>slots.filter(s=>s.dayOffset===day).length!==3))return invalid();
 return {timezone:'UTC',anchorDate,slots};
}
export function parseCatalog(v:unknown):Catalog{
 const x=obj(v),p=obj(x.policy),services=list(x.services).map(service);
 if(x.timezone!=='UTC'||services.length!==3||new Set(services.map(s=>s.id)).size!==3)return invalid();
 return {timezone:'UTC',services,policy:{minimumLeadSeconds:positive(p.minimumLeadSeconds),windowSeconds:positive(p.windowSeconds)}};
}
export function parseCase(v:unknown):CaseView{
 const x=obj(v),p=obj(x.payload),s=service(x.service),createdAt=positive(x.createdAt);
 if(x.graphCode!=='booking-assistant'||(p.type!=='node'&&p.type!=='terminal'))return invalid();
 const agenda=parseAgenda(x.agenda,createdAt),state=projectSession(x.state,p,contextKeys),c=obj(state.context),h=state.history;
 if(state.graphVersion!=='1.0.0'||!h?.nodes||!h.edges||h.nodes[0]!==10||h.nodes.at(-1)!==state.nodeId||h.nodes.length!==h.edges.length+1||
   c.service_code!==s.id||(state.isTerminal?![90,91,92].includes(state.nodeId):![10,20,30,40].includes(state.nodeId)))return invalid();
 const facts:Facts={service_code:s.id,slot_id:str(c.slot_id),slot_start_epoch:num(c.slot_start_epoch),slot_service_available:bool(c.slot_service_available),lead_seconds:num(c.lead_seconds),slot_reselected:bool(c.slot_reselected)};
 if(facts.slot_id){
  const slot=agenda.slots.find(q=>q.id===facts.slot_id);if(!slot||slot.startEpoch!==facts.slot_start_epoch||slot.offered!==facts.slot_service_available)return invalid();
 }else if(facts.slot_start_epoch!==0||facts.slot_service_available||facts.lead_seconds!==-1||facts.slot_reselected)return invalid();
 if(h.edges.includes(101)!==!!facts.slot_id||h.edges.includes(301)!==facts.slot_reselected)return invalid();
 const rawEdges=p.type==='node'?list(p.edges):[];
 const edges=(state.edges??[]).map((e,i)=>{
  const raw=obj(rawEdges[i]),from=num(raw.from),to=num(raw.to),labels=raw.labels===undefined?[]:list(raw.labels);
  if(from!==state.nodeId||num(raw.id)!==e.id)return invalid();
  return {...e,from,to,label:typeof raw.label==='string'&&raw.label?raw.label:labels.length?str(obj(labels[0]).text):'#'+e.id};
 });
 if(p.type==='terminal'&&!Array.isArray(p.outputs))return invalid();
 return {caseId:hex(x.caseId,32),revision:hex(x.revision,64),graphCode:'booking-assistant',service:s,createdAt,agenda,
  state:{...state,context:facts,history:{nodes:h.nodes,edges:h.edges}},payload:{type:p.type,nodeId:state.nodeId,title:state.title??'#'+state.nodeId,edges,outputs:state.outputs??[]}};
}
function recovery(v:unknown):Recovery{return v===null||v==='start_uncertain'||v==='transition_uncertain'||v==='delete_uncertain'||v==='case_reconciliation_required'?v:invalid();}
export function parseResult(v:unknown):Result{
 const x=obj(v),r=recovery(x.recovery),c=x.case===null?null:parseCase(x.case);
 if((r==='transition_uncertain'&&!c)||(r!==null&&r!=='transition_uncertain'&&c))return invalid();
 return {case:c,recovery:r,serverNow:positive(x.serverNow)};
}
export function parseWorkspace(v:unknown):Workspace{const x=obj(v);if(x.app!=='booking-assistant')return invalid();return {workspaceId:hex(x.workspaceId,32),expiresAt:positive(x.expiresAt)};}
export const selectable=(e:Edge)=>e.availability==='available'&&e.enabled!==false;
export const candidateEdge=(e:Edge)=>e.id===101||e.id===301;
export const expiryEdge=(e:Edge)=>[103,204,303,403].includes(e.id);
export const cancelledEdge=(e:Edge)=>[102,203,302,402].includes(e.id);
export const expired=(c:CaseView)=>c.payload.edges.some(e=>expiryEdge(e)&&selectable(e));
export class ApiError extends Error{constructor(public readonly status:number,public readonly code:string,public readonly ekCode?:string){super(code);}}
async function request(path:string,body?:object,signal?:AbortSignal):Promise<unknown>{
 const r=await fetch('/booking/api/'+path,{method:body===undefined?'GET':'POST',credentials:'same-origin',cache:'no-store',
  headers:body===undefined?{}:{'Content-Type':'application/json'},body:body===undefined?undefined:JSON.stringify(body),signal:signal??AbortSignal.timeout(15000)});
 let v:unknown;try{v=await r.json();}catch{throw new ApiError(r.status,'invalid_response');}
 if(!r.ok){const e=obj(v);throw new ApiError(r.status,typeof e.error==='string'?e.error:'request_failed',typeof e.ekCode==='string'?e.ekCode:undefined);}
 return v;
}
export type Inspection={model:InspectorModel;recovery:Recovery;serverNow:number};
export function decodeInspection(v:unknown):Inspection{
 const x=obj(v),model=parseInspection(v,contextKeys);
 if(model.mode!=='remote'||model.graphCode!=='booking-assistant'||model.provenance==='isolated-sample'||(model.provenance==='active-session')!==!!model.session)return invalid();
 return {model,recovery:recovery(x.recovery),serverNow:positive(x.serverNow)};
}
export const api={
 workspace:async()=>parseWorkspace(await request('workspace')),
 catalog:async()=>parseCatalog(await request('services')),
 read:async(lang:Locale)=>parseResult(await request('case?lang='+lang)),
 start:async(serviceId:string,lang:Locale)=>parseResult(await request('case',{serviceId,lang})),
 next:async(c:CaseView,e:Edge,lang:Locale,slotId?:string)=>parseResult(await request('case/next',{caseId:c.caseId,revision:c.revision,edgeId:e.id,lang,...(slotId!==undefined?{slotId}:{})})),
 reset:async(acknowledgeUnknown:boolean)=>parseWorkspace(await request('workspace/reset',{acknowledgeUnknown})),
 inspect:async(lang:Locale,signal?:AbortSignal)=>decodeInspection(await request('inspection?lang='+lang,undefined,signal))
};
export type {GraphView};
