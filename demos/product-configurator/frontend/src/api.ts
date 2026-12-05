import {projectSession,parseInspection,type SessionView,type EdgeStatus,type OutputView,type InspectorModel} from '../shared/contracts/inspection';
import type {Locale} from '../shared/ui/locale';
export const categories=['cpu','board','ram','gpu','psu'] as const;
export type Category=typeof categories[number];
type Localized=Record<Locale,string>;
export type Part={id:string;name:Localized;price_minor:number;spec:Record<string,string|number>};
export type Bundle={name:Localized;price_minor:number};
export type Profile={id:string;name:Localized;description:Localized};
export type Catalog={currency:'EUR';base_bundle:Bundle;profiles:Profile[];budgets_minor:number[];components:Record<Category,Part[]>};
export type Edge=EdgeStatus & {label:string};
export type Payload={type:'node'|'terminal';nodeId:number;title:string;edges:Edge[];outputs:OutputView[]};
export type Configuration={selected:Partial<Record<Category,Part>>;baseBundle:Bundle;totalMinor:number;remainingMinor:number};
export type CaseView={caseId:string;revision:string;graphCode:'product-configurator';currency:'EUR';profileId:string;budgetMinor:number;category:Category|null;configuration:Configuration;state:SessionView;payload:Payload};
export type Option={sku:string;edge:Edge;projectedTotalMinor:number;projectedRemainingMinor:number;deltaMinor:number};
export type Preview={caseId:string;revision:string;nodeId:number;category:Category;options:Option[]};
export const contextKeys=['profile','budget_minor','total_minor','remaining_minor','choice','cpu_id','board_id','ram_id','gpu_id','psu_id','cpu_socket','board_memory','ram_gb','gpu_vram_gb','gpu_min_psu_w','psu_w','initial_gpu_id'] as const;
function invalid():never{throw new Error('invalid_response');}
function obj(v:unknown):Record<string,unknown>{return v!==null&&typeof v==='object'&&!Array.isArray(v)?v as Record<string,unknown>:invalid();}
function str(v:unknown):string{return typeof v==='string'&&v.length<=16384?v:invalid();}
function int(v:unknown):number{return typeof v==='number'&&Number.isSafeInteger(v)?v:invalid();}
function price(v:unknown):number{const n=int(v);return n>=0?n:invalid();}
function list(v:unknown,max=1000):unknown[]{return Array.isArray(v)&&v.length<=max?v:invalid();}
function hex(v:unknown,n:number):string{const s=str(v);return s.length===n&&/^[a-f0-9]+$/.test(s)?s:invalid();}
function local(v:unknown):Localized{const n=obj(v);return {en:str(n.en),es:str(n.es)};}
function bundle(v:unknown):Bundle{const x=obj(v);return{name:local(x.name),price_minor:price(x.price_minor)};}
function part(v:unknown):Part{
 const p=obj(v),spec=obj(p.spec);
 const entries=Object.entries(spec).map(([k,v])=>[k,typeof v==='string'?str(v):int(v)] as const);
 return {id:str(p.id),...bundle(p),spec:Object.fromEntries(entries)};
}
function category(v:unknown):Category{if(typeof v==='string'&&categories.includes(v as Category))return v as Category;return invalid();}
export function parseCatalog(v:unknown):Catalog{
 const x=obj(v),comps=obj(x.components);
 if(x.currency!=='EUR'||x.schema_version!==1)return invalid();
 const components=Object.fromEntries(categories.map(k=>[k,list(comps[k],4).map(part)])) as Catalog['components'];
 const ids=Object.values(components).flat().map(p=>p.id);
 if(new Set(ids).size!==ids.length)return invalid();
 const profiles=list(x.profiles,4).map(p=>{const a=obj(p);return {id:str(a.id),name:local(a.name),description:local(a.description)};});
 const budgets_minor=list(x.budgets_minor,3).map(price);
 if(!profiles.length||!budgets_minor.length)return invalid();
 return{currency:'EUR',base_bundle:bundle(x.base_bundle),profiles,budgets_minor,components};
}
function parseEdge(raw:unknown):Edge{
 const e=obj(raw);
 const projected=projectSession({nodeId:0,isTerminal:false},{type:'node',nodeId:0,edges:[e]},[]).edges?.[0];
 if(!projected)return invalid();
 const labels=e.labels===undefined?[]:list(e.labels);
 return{...projected,label:labels.length?str(obj(labels[0]).text):'#'+projected.id};
}
export function parseCase(v:unknown):CaseView|null{
 const data=obj(v).case;if(data===null)return null;
 const c=obj(data),p=obj(c.payload);
 if(c.graphCode!=='product-configurator'||c.currency!=='EUR'||(p.type!=='node'&&p.type!=='terminal'))return invalid();
 const state=projectSession(c.state,p,contextKeys);
 const cfg=obj(c.configuration),selected=obj(cfg.selected),budgetMinor=price(c.budgetMinor),totalMinor=price(cfg.totalMinor),remainingMinor=int(cfg.remainingMinor);
 const profileId=str(c.profileId);
 if(state.graphVersion!=='1.0.0'||remainingMinor!==budgetMinor-totalMinor||state.context?.profile!==profileId||state.context?.budget_minor!==budgetMinor||state.context?.total_minor!==totalMinor||state.context?.remaining_minor!==remainingMinor)return invalid();
 const committed:Configuration['selected']={};
 for(const [key,value] of Object.entries(selected)){
  const k=category(key),item=part(value);if(state.context?.[k+'_id']!==item.id)return invalid();committed[k]=item;
 }
 const baseBundle=bundle(cfg.baseBundle);
 if(baseBundle.price_minor+Object.values(committed).reduce((sum,p)=>sum+p.price_minor,0)!==totalMinor)return invalid();
 const edges=p.type==='node'?list(p.edges).map(parseEdge):[];
 const outputs=p.type==='terminal'?(state.outputs??[]):[];
 return {caseId:hex(c.caseId,32),revision:hex(c.revision,64),graphCode:'product-configurator',currency:'EUR',profileId,budgetMinor,category:c.category===null?null:category(c.category),
  configuration:{selected:committed,baseBundle,totalMinor,remainingMinor},state,payload:{type:p.type,nodeId:state.nodeId,title:state.title??'#'+state.nodeId,edges,outputs}};
}
export function parsePreview(v:unknown,c:CaseView,cat:Catalog):Preview{
 const x=obj(v);
 if(x.provenance!=='candidate-preview'||x.caseId!==c.caseId||x.revision!==c.revision||x.nodeId!==c.state.nodeId||c.category===null||x.category!==c.category)return invalid();
 const k=c.category,options=list(x.options,4).map(o=>{
  const a=obj(o),sku=str(a.sku),edge=parseEdge(a.edge),candidate=obj(a.candidate),total=price(a.projectedTotalMinor),remaining=int(a.projectedRemainingMinor),delta=int(a.deltaMinor);
  const p=cat.components[k].find(p=>p.id===sku);
  if(!p||!c.payload.edges.some(e=>e.id===edge.id)||candidate.choice!==sku||candidate[k+'_id']!==sku||candidate.total_minor!==total||candidate.remaining_minor!==remaining||remaining!==c.budgetMinor-total||delta!==total-c.configuration.totalMinor||delta!==p.price_minor-(c.configuration.selected[k]?.price_minor??0))return invalid();
  return{sku,edge,projectedTotalMinor:total,projectedRemainingMinor:remaining,deltaMinor:delta};
 });
 if(options.length!==cat.components[k].length||new Set(options.map(o=>o.sku)).size!==options.length||new Set(options.map(o=>o.edge.id)).size!==options.length)return invalid();
 return{caseId:c.caseId,revision:c.revision,nodeId:c.state.nodeId,category:k,options};
}
export const selectable=(edge:Edge)=>edge.availability==='available'&&edge.enabled!==false;
export class ApiError extends Error{constructor(public status:number,public code:string,public ekCode?:string){super(code);}}
async function request(path:string,body?:object,signal?:AbortSignal):Promise<unknown>{
 const r=await fetch('/configurator/api/'+path,{method:body===undefined?'GET':'POST',credentials:'same-origin',cache:'no-store',headers:body===undefined?{}:{'Content-Type':'application/json'},body:body===undefined?undefined:JSON.stringify(body),signal:signal??AbortSignal.timeout(15000)});
 let data:unknown;try{data=await r.json();}catch{throw new ApiError(r.status,'invalid_response');}
 if(!r.ok){const e=obj(data);throw new ApiError(r.status,typeof e.error==='string'?e.error:'request_failed',typeof e.ekCode==='string'?e.ekCode:undefined);}
 return data;
}
function workspace(v:unknown){const x=obj(v);if(x.app!=='product-configurator')return invalid();return{workspaceId:hex(x.workspaceId,32),expiresAt:int(x.expiresAt)};}
export const api={
 workspace:async()=>workspace(await request('workspace')),
 catalog:async()=>parseCatalog(await request('catalog')),
 read:async(lang:Locale)=>parseCase(await request('case?lang='+lang)),
 start:async(profileId:string,budgetMinor:number,lang:Locale)=>parseCase(await request('case',{profileId,budgetMinor,lang}))??invalid(),
 next:async(c:CaseView,edgeId:number,lang:Locale,sku?:string)=>parseCase(await request('case/next',{caseId:c.caseId,revision:c.revision,edgeId,lang,...(sku===undefined?{}:{sku})}))??invalid(),
 preview:async(c:CaseView,cat:Catalog,lang:Locale,signal:AbortSignal)=>parsePreview(await request('case/preview',{caseId:c.caseId,revision:c.revision,lang},signal),c,cat),
 reset:async()=>workspace(await request('workspace/reset',{})),
 inspect:async(lang:Locale,signal:AbortSignal):Promise<InspectorModel>=>{
  const model=parseInspection(await request('inspection?lang='+lang,undefined,signal),contextKeys);
  if(model.graphCode!=='product-configurator'||model.mode!=='local'||model.provenance==='isolated-sample')return invalid();return model;
 }
};
