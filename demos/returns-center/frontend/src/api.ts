import {projectSession,type Scalar,type Availability,type SessionView,type OutputView} from '../shared/contracts/inspection';
import type {Locale} from '../shared/ui/locale';

export type Reason='changed_mind'|'defective';
export type Item={id:string;name:Record<Locale,string>;sku:string;price_minor:number;quantity:number;artwork:string};
export type Order={id:string;deliveredAt:string;items:Item[]};
export type Catalog={simulationClock:string;currency:string;orders:Order[]};
export type Edge={id:number;availability?:Availability;enabled?:boolean;disabledReason?:string;label:string};
export type Payload={type:'node'|'terminal';nodeId:number;title:string;edges:Edge[];outputs:OutputView[]};
export type CaseView={caseId:string;revision:string;graphCode:string;simulationClock:string;currency:string;order:Omit<Order,'items'>;item:Item;state:SessionView;payload:Payload};
export type Candidate={caseId:string;revision:string;reason:Reason;payload:Payload};
export const contextKeys=['order_id','item_id','delivered_at','ordinary_returnable','replacement_available','repair_supported','exception_available','reason'] as const;
const invalid=():never=>{throw new Error('invalid_response');};
function record(v:unknown):Record<string,unknown>{return v!==null&&typeof v==='object'&&!Array.isArray(v)?v as Record<string,unknown>:invalid();}
function string(v:unknown):string{return typeof v==='string'&&v.length<=16384?v:invalid();}
function integer(v:unknown):number{return typeof v==='number'&&Number.isSafeInteger(v)?v:invalid();}
function list(v:unknown):unknown[]{return Array.isArray(v)&&v.length<=1000?v:invalid();}
function hex(v:unknown,n:number):string{const x=string(v);return x.length===n&&/^[a-f0-9]+$/.test(x)?x:invalid();}
function date(v:unknown):string{const x=string(v);return Number.isFinite(Date.parse(x))?x:invalid();}
function parseItem(v:unknown):Item{const x=record(v),n=record(x.name);const price=integer(x.price_minor),qty=integer(x.quantity);if(price<0||qty!==1)return invalid();return {id:string(x.id),name:{en:string(n.en),es:string(n.es)},sku:string(x.sku),price_minor:price,quantity:qty,artwork:string(x.artwork)};}
function parseOrder(v:unknown):Omit<Order,'items'>{const o=record(v);return{id:string(o.id),deliveredAt:date(o.deliveredAt)};}
export function parseCatalog(v:unknown):Catalog{
 const x=record(v);if(x.currency!=='EUR')return invalid();
 return{simulationClock:date(x.simulationClock),currency:'EUR',orders:list(x.orders).map(o=>({...parseOrder(o),items:list(record(o).items).map(parseItem)}))};
}
export function parsePayload(v:unknown):Payload{
 const p=record(v);if(p.type!=='node'&&p.type!=='terminal')return invalid();
 const view=projectSession({nodeId:p.nodeId,isTerminal:p.type==='terminal'},p,[]);
 if(p.type==='node'&&!Array.isArray(p.edges)||p.type==='terminal'&&!Array.isArray(p.outputs))return invalid();
 const edges=(view.edges??[]).map((e,i)=>{
   const row=record(list(p.edges)[i]);const labels=row.labels===undefined?[]:list(row.labels);
   const label=labels.length?string(record(labels[0]).text):'#'+e.id;
   return {...e,label};
 });
 return{type:p.type,nodeId:view.nodeId,title:p.title==null?'#'+view.nodeId:string(p.title),edges,outputs:view.outputs??[]};
}
export function parseCase(v:unknown):CaseView|null{
 const x=record(v).case;if(x===null)return null;
 const c=record(x),payload=parsePayload(c.payload),state=projectSession(c.state,c.payload,contextKeys);
 if(c.graphCode!=='returns-center'||c.currency!=='EUR'||state.nodeId!==payload.nodeId)return invalid();
 return{caseId:hex(c.caseId,32),revision:hex(c.revision,64),graphCode:'returns-center',simulationClock:date(c.simulationClock),currency:'EUR',order:parseOrder(c.order),item:parseItem(c.item),state,payload};
}
export function parseCandidate(v:unknown,c:CaseView,reason:Reason):Candidate{
 const x=record(v),candidate=record(x.candidate),payload=parsePayload(x.payload);
 if(x.caseId!==c.caseId||x.revision!==c.revision||candidate.reason!==reason||x.provenance!=='candidate-preview'||payload.nodeId!==c.state.nodeId||payload.type!=='node')return invalid();
 return{caseId:c.caseId,revision:c.revision,reason,payload};
}
export const selectable=(e:Edge)=>e.availability==='available'&&e.enabled!==false;
export function singleAvailable(p:Payload):Edge|undefined{const e=p.edges.filter(selectable);return e.length===1?e[0]:undefined;}
export class ApiError extends Error{
 constructor(public status:number,public code:string,public ekCode?:string){super(code);}
}
async function request(path:string,body?:object,signal?:AbortSignal):Promise<unknown>{
 const r=await fetch('/returns/api/'+path,{method:body===undefined?'GET':'POST',credentials:'same-origin',cache:'no-store',
   headers:body===undefined?{}:{'Content-Type':'application/json'},body:body===undefined?undefined:JSON.stringify(body),
   signal:signal??AbortSignal.timeout(15000)});
 let result:unknown;
 try{result=await r.json();}catch{throw new ApiError(r.status,'invalid_response');}
 if(!r.ok){const e=record(result);throw new ApiError(r.status,typeof e.error==='string'?e.error:'request_failed',typeof e.ekCode==='string'?e.ekCode:undefined);}
 return result;
}
const requireCase=(v:unknown)=>parseCase(v)??invalid();
export const api={
 workspace:()=>request('workspace'),
 orders:async()=>parseCatalog(await request('orders')),
 read:async(lang:Locale)=>parseCase(await request('case?lang='+lang)),
 start:async(orderId:string,itemId:string,lang:Locale)=>requireCase(await request('case',{orderId,itemId,lang})),
 preview:async(c:CaseView,reason:Reason,lang:Locale,signal?:AbortSignal)=>parseCandidate(await request('case/preview',{caseId:c.caseId,revision:c.revision,reason,lang},signal),c,reason),
 next:async(c:CaseView,edgeId:number,lang:Locale,reason?:Reason)=>requireCase(await request('case/next',{caseId:c.caseId,revision:c.revision,edgeId,lang,...(reason===undefined?{}:{reason})})),
 reset:()=>request('workspace/reset',{}),
 inspection:(lang:Locale,signal:AbortSignal)=>request('inspection?lang='+lang,undefined,signal)
};
export type ContextValue=Scalar;
