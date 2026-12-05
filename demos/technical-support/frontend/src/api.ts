import {projectSession,parseInspection,type GraphView,type InspectorModel,type SessionView,type EdgeStatus,type OutputView} from '../shared/contracts/inspection';
import type {Locale} from '../shared/ui/locale';
export type Scenario={id:string;name:Record<Locale,string>;description:Record<Locale,string>};
export type Edge=EdgeStatus & {label:string};
export type Payload={type:'node'|'terminal';nodeId:number;title:string;edges:Edge[];outputs:OutputView[]};
export type CaseView={caseId:string;revision:string;graphCode:'technical-support';scenario:Scenario;state:SessionView;payload:Payload};
export type Recovery='start_uncertain'|'transition_uncertain'|'delete_uncertain'|null;
export type CaseResult={case:CaseView|null;recovery:Recovery};
export const contextKeys=['scenario_id','scope','wifi_connected','operator_incident','router_online','dns_ok','connection_restored'] as const;
function invalid():never{throw new Error('invalid_response');}
function obj(v:unknown):Record<string,unknown>{return v!==null&&typeof v==='object'&&!Array.isArray(v)?v as Record<string,unknown>:invalid();}
function str(v:unknown):string{return typeof v==='string'&&v.length<=16384?v:invalid();}
function hex(v:unknown,n:number):string{const s=str(v);return s.length===n&&/^[a-f0-9]+$/.test(s)?s:invalid();}
function list(v:unknown):unknown[]{return Array.isArray(v)&&v.length<=1000?v:invalid();}
function translated(v:unknown):Record<Locale,string>{const x=obj(v);return {en:str(x.en),es:str(x.es)};}
function scenario(v:unknown):Scenario{const x=obj(v);return{id:str(x.id),name:translated(x.name),description:translated(x.description)};}
export function parseCatalog(v:unknown):Scenario[]{
 const result=list(obj(v).scenarios).map(scenario);if(new Set(result.map(s=>s.id)).size!==result.length)return invalid();return result;
}
export function parseResult(v:unknown):CaseResult{
 const x=obj(v),r=x.recovery;
 if(r!==null&&r!=='start_uncertain'&&r!=='transition_uncertain'&&r!=='delete_uncertain')return invalid();
 if(x.case===null){if(r==='transition_uncertain')return invalid();return {case:null,recovery:r};}
 if(r==='start_uncertain'||r==='delete_uncertain')return invalid();
 const c=obj(x.case),p=obj(c.payload);
 if(c.graphCode!=='technical-support'||(p.type!=='node'&&p.type!=='terminal'))return invalid();
 const state=projectSession(c.state,p,contextKeys);
 if(state.graphVersion!=='1.0.0'||!state.history?.nodes||!state.history.edges||state.history.nodes.at(-1)!==state.nodeId||state.history.nodes.length!==state.history.edges.length+1)return invalid();
 const sc=scenario(c.scenario);
 if(state.context?.scenario_id!==sc.id)return invalid();
 const edges=(state.edges??[]).map((e,i)=>{
   const raw=obj(list(p.edges)[i]);
   const labels=raw.labels===undefined?[]:list(raw.labels);
   const label=typeof raw.label==='string'&&raw.label.length?raw.label:labels.length?str(obj(labels[0]).text):'#'+e.id;
   return {...e,label};
 });
 if(p.type==='node'&&!Array.isArray(p.edges)||p.type==='terminal'&&!Array.isArray(p.outputs))return invalid();
 return {recovery:r,case:{caseId:hex(c.caseId,32),revision:hex(c.revision,64),graphCode:'technical-support',scenario:sc,state,
  payload:{type:p.type,nodeId:state.nodeId,title:state.title??'#'+state.nodeId,edges,outputs:state.outputs??[]}}};
}
export const selectable=(e:Edge)=>e.availability==='available'&&e.enabled!==false;
export class ApiError extends Error{
 constructor(public readonly status:number,public readonly code:string,public readonly ekCode?:string){super(code);}
}
async function request(path:string,body?:object,signal?:AbortSignal):Promise<unknown>{
 const response=await fetch('/support/api/'+path,{method:body===undefined?'GET':'POST',credentials:'same-origin',cache:'no-store',
  headers:body===undefined?{}:{'Content-Type':'application/json'},body:body===undefined?undefined:JSON.stringify(body),
  signal:signal??AbortSignal.timeout(20000)});
 let value:unknown;try{value=await response.json();}catch{throw new ApiError(response.status,'invalid_response');}
 if(!response.ok){const e=obj(value);throw new ApiError(response.status,typeof e.error==='string'?e.error:'request_failed',typeof e.ekCode==='string'?e.ekCode:undefined);}
 return value;
}
export function decodeInspection(v:unknown):InspectorModel{
 const result=parseInspection(v,contextKeys);
 if(result.mode!=='remote'||result.graphCode!=='technical-support'||result.provenance==='isolated-sample')return invalid();
 return result;
}
export type Workspace={workspaceId:string;expiresAt:number};
export function parseWorkspace(v:unknown):Workspace{
 const x=obj(v);
 if(x.app!=='technical-support'||typeof x.expiresAt!=='number'||!Number.isSafeInteger(x.expiresAt))return invalid();
 return {workspaceId:hex(x.workspaceId,32),expiresAt:x.expiresAt};
}
export const api={
 workspace:async()=>parseWorkspace(await request('workspace')),
 scenarios:async()=>parseCatalog(await request('scenarios')),
 read:async(lang:Locale)=>parseResult(await request('case?lang='+lang)),
 start:async(id:string,lang:Locale)=>parseResult(await request('case',{scenarioId:id,lang})),
 next:async(c:CaseView,edgeId:number,lang:Locale)=>parseResult(await request('case/next',{caseId:c.caseId,revision:c.revision,edgeId,lang})),
 reset:async(acknowledgeUnknown:boolean)=>parseWorkspace(await request('workspace/reset',{acknowledgeUnknown})),
 inspect:async(lang:Locale,signal?:AbortSignal)=>decodeInspection(await request('inspection?lang='+lang,undefined,signal)),
};
export type {GraphView};
