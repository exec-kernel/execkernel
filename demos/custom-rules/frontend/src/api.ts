import {parseGraph,type GraphView} from '../shared/contracts/inspection';
import type {Locale} from '../shared/ui/locale';

export type Context={quantity:number};
export type BuiltInCondition={edgeId:number;rule:'context_value';params:{key:'quantity';operator:'>=';value:6}};
export type CustomCondition={edgeId:number;rule:'custom_rule';params:{handler:'full_boxes';args:{box_size:6}}};
export type Condition=BuiltInCondition|CustomCondition;
export type Extension={rule:'custom_rule';handler:'full_boxes';args:{box_size:6};driver:'FiberTimeoutDriver';execution:'trusted-fixed-handler'};
export type Metadata={title:string;subtitle:null;description:null;extras:null};
export type Label={text:string;description:string;extras:null};
export type NodeMetadata=Metadata&{nodeId:number;lang:Locale};
export type EdgeLabel=Label&{edgeId:number;lang:Locale};
export type Definition={graph:GraphView;graphCode:string;graphRevision:string;checksum:string;extensionChecksum:string;rootNodeId:number;metadata:NodeMetadata[];labels:EdgeLabel[];conditions:Condition[];initialContext:Context;extension:Extension};
export type Workspace={workspaceId:string;expiresAt:number};
export type Availability='available'|'blocked'|'pending';
export type Edge={id:number;from:number;to:number;label:Label;availability:Availability;enabled:boolean;reason:string|null};
export type History={nodes:number[];edges:number[];overflow_policy:'preserve'};
export type Run={workspaceId:string;runId:string;revision:string;graphCode:string;graphRevision:string;checksum:string;extensionChecksum:string;lang:Locale;
 state:{nodeId:number;isTerminal:boolean;history:History;context:Context};metadata:Metadata;edges:Edge[]};
type Operands={key:'quantity';operator:'>=';value:6;actual:number;has_key:true};
type Failure={rule:'context_value';result:'fail';reason:'context_value_failed';ek_code:'EK-RULE-003';context:Operands};
export type Trace={rule:'context_value';result:'pass'}|Failure|{rule:'custom_rule';result:'pending'};
export type Observation={edgeId:number;availability:Availability;allowed:boolean|null;conditions:Trace[];blocked:Omit<Failure,'result'>&{type:'condition'}|null;pendingReason:'evaluation_deferred'|null};
type Scope={workspaceId:string;runId:string;revision:string;checksum:string;extensionChecksum:string;lang:Locale;nodeId:number;history:History;confirmedContext:Context;candidateContext:Context};
export type Preview=Scope&{edges:Edge[];observations:Observation[]};
type Rejection={ekCode:'EK-SEC-NAV-002';blockedEkCode:'EK-RULE-003'}&(
 {rule:'context_value';reason:'context_value_failed';details:Operands}|{rule:'custom_rule';reason:'custom_rule_failed';details:{handler:'full_boxes';args:{box_size:6}}});
export type Trial=Scope&{edgeId:103}&({outcome:'accepted';observed:{nodeId:92;context:Context;history:History};rejection:null}|{outcome:'rejected';observed:null;rejection:Rejection});
const invalid=():never=>{throw new Error('Invalid A01 response');};
const object=(x:unknown):Record<string,unknown>=>x!==null&&typeof x==='object'&&!Array.isArray(x)?x as Record<string,unknown>:invalid();
const list=(x:unknown):unknown[]=>Array.isArray(x)&&x.length<=1000?x:invalid();
const integer=(x:unknown):number=>typeof x==='number'&&Number.isSafeInteger(x)?x:invalid();
const string=(x:unknown):string=>typeof x==='string'&&x.length>0&&x.length<=4096?x:invalid();
const hex=(x:unknown,n:number)=>typeof x==='string'&&x.length===n&&/^[a-f0-9]+$/.test(x)?x:invalid();
const locale=(x:unknown):Locale=>x==='en'||x==='es'?x:invalid();
const same=(a:unknown,b:unknown)=>JSON.stringify(a)===JSON.stringify(b);
export const sameContext=(a:Context,b:Context)=>a.quantity===b.quantity;
export function parseContext(x:unknown):Context{
 const v=object(x),quantity=integer(v.quantity);
 if(Object.keys(v).join(',')!=='quantity'||quantity<1||quantity>24)return invalid();
 return {quantity};
}
function metadata(v:Record<string,unknown>):Metadata{
 if(v.subtitle!==null||v.description!==null||v.extras!==null)return invalid();
 return {title:string(v.title),subtitle:null,description:null,extras:null};
}
function label(v:Record<string,unknown>):Label{
 if(v.extras!==null)return invalid();
 return {text:string(v.text),description:string(v.description),extras:null};
}
const fixedArgs={box_size:6} as const;
const extension:Extension={rule:'custom_rule',handler:'full_boxes',args:fixedArgs,driver:'FiberTimeoutDriver',execution:'trusted-fixed-handler'};
const declared:Condition[]=[
 {edgeId:102,rule:'context_value',params:{key:'quantity',operator:'>=',value:6}},
 {edgeId:103,rule:'context_value',params:{key:'quantity',operator:'>=',value:6}},
 {edgeId:103,rule:'custom_rule',params:{handler:'full_boxes',args:fixedArgs}}
];
export function parseDefinition(value:unknown):Definition{
 const v=object(value),graph=parseGraph(v),rootNodeId=integer(v.rootNodeId);
 if(v.graphCode!=='custom-rules'||v.graphRevision!=='1.0.0'||rootNodeId!==10||
 !same(graph.nodes,[10,90,91,92].map(id=>({id,isTerminal:id!==10})))||
 !same(graph.edges,[90,91,92].map((toNode,i)=>({id:101+i,fromNode:10,toNode}))))return invalid();
 const ms=list(v.metadata).map(row=>{const m=object(row);return {nodeId:integer(m.nodeId),lang:locale(m.lang),...metadata(m)};});
 const ls=list(v.labels).map(row=>{const l=object(row);return {edgeId:integer(l.edgeId),lang:locale(l.lang),...label(l)};});
 const initialContext=parseContext(v.initialContext);
 // Validate the fixed declaration and registration descriptor, not rule outcomes.
 if(!same(v.conditions,declared)||!same(v.extension,extension)||!sameContext(initialContext,{quantity:1})||ms.length!==8||ls.length!==6||
 !graph.nodes.every(n=>['en','es'].every(lang=>ms.filter(m=>m.nodeId===n.id&&m.lang===lang).length===1))||
 !graph.edges.every(e=>['en','es'].every(lang=>ls.filter(l=>l.edgeId===e.id&&l.lang===lang).length===1)))return invalid();
 return {graph,graphCode:v.graphCode,graphRevision:v.graphRevision,checksum:hex(v.checksum,64),extensionChecksum:hex(v.extensionChecksum,64),rootNodeId,metadata:ms,labels:ls,conditions:v.conditions as Condition[],initialContext,extension:v.extension as Extension};
}
export function parseWorkspace(value:unknown):Workspace{
 const v=object(value);if(v.app!=='custom-rules')return invalid();
 return {workspaceId:hex(v.workspaceId,32),expiresAt:integer(v.expiresAt)};
}
function parseHistory(x:unknown):History{
 const h=object(x),nodes=list(h.nodes).map(integer),edges=list(h.edges).map(integer);
 if(h.overflow_policy!=='preserve'||nodes.length!==edges.length+1||nodes.length>2)return invalid();
 return {nodes,edges,overflow_policy:'preserve'};
}
function parseEdges(x:unknown,d:Definition,nodeId:number,lang:Locale):Edge[]{
 const outgoing=list(x).map((row):Edge=>{
  const e=object(row),id=integer(e.id),from=integer(e.from),to=integer(e.to),availability=e.availability;
  if((availability!=='available'&&availability!=='blocked'&&availability!=='pending')||e.enabled!==(availability!=='blocked')||from!==nodeId||
   (id===101&&availability!=='available')||(id!==103&&availability==='pending')||(id===103&&availability==='available')||
   !d.graph.edges.some(g=>g.id===id&&g.fromNode===from&&g.toNode===to))return invalid();
  const reason=e.disabled_reason??e.disabledReason??null;
  if(availability==='blocked'?reason!=='context_value_failed':reason!==null)return invalid();
  const labels=list(e.labels);if(labels.length!==1)return invalid();
  const observed=label(object(labels[0])),expected=d.labels.find(l=>l.edgeId===id&&l.lang===lang);
  if(!expected||!same(observed,label(expected)))return invalid();
  return {id,from,to,label:observed,availability,enabled:availability!=='blocked',reason:reason as string|null};
 });
 if(!same(outgoing.map(e=>e.id),d.graph.edges.filter(e=>e.fromNode===nodeId).map(e=>e.id)))return invalid();
 return outgoing;
}
function identity(v:Record<string,unknown>,d:Definition){
 if(v.graphCode!==d.graphCode||v.graphRevision!==d.graphRevision||v.definitionChecksum!==d.checksum||v.extensionChecksum!==d.extensionChecksum)return invalid();
}
export function parseRun(value:unknown,d:Definition,w:Workspace,expectedLang:Locale):Run{
 const v=object(object(value).run),s=object(v.state),p=object(v.payload),h=parseHistory(s.history),lang=locale(v.lang);
 identity(v,d);
 const nodeId=integer(s.nodeId),n=d.graph.nodes.find(n=>n.id===nodeId),context=parseContext(s.context);
 if(lang!==expectedLang||v.workspaceId!==w.workspaceId||!n||s.isTerminal!==n.isTerminal||p.nodeId!==nodeId||p.type!==(n.isTerminal?'terminal':'node')||
 h.nodes[0]!==d.rootNodeId||h.nodes.at(-1)!==nodeId||h.edges.some((id,i)=>!d.graph.edges.some(e=>e.id===id&&e.fromNode===h.nodes[i]&&e.toNode===h.nodes[i+1]))||
 list(p.outputs).length!==0||(!n.isTerminal&&!sameContext(context,d.initialContext)))return invalid();
 const m=metadata(p),expected=d.metadata.find(m=>m.nodeId===nodeId&&m.lang===lang);
 if(!expected||!same(m,metadata(expected)))return invalid();
 return {workspaceId:w.workspaceId,runId:hex(v.runId,32),revision:hex(v.revision,64),graphCode:d.graphCode,graphRevision:d.graphRevision,checksum:d.checksum,extensionChecksum:d.extensionChecksum,lang,
 state:{nodeId,isTerminal:n.isTerminal,history:h,context},metadata:m,edges:parseEdges(p.edges,d,nodeId,lang)};
}
function operands(x:unknown,candidate:Context):Operands{
 const v=object(x);
 if(Object.keys(v).sort().join(',')!=='actual,has_key,key,operator,value'||v.key!=='quantity'||v.operator!=='>='||v.value!==6||v.actual!==candidate.quantity||v.has_key!==true)return invalid();
 return {key:'quantity',operator:'>=',value:6,actual:candidate.quantity,has_key:true};
}
function scope(v:Record<string,unknown>,d:Definition,r:Run,candidate:Context,lang:Locale,provenance:string):Scope{
 identity(v,d);
 const confirmedContext=parseContext(v.confirmedContext),candidateContext=parseContext(v.candidateContext),h=parseHistory(v.history);
 if(v.workspaceId!==r.workspaceId||v.runId!==r.runId||v.revision!==r.revision||r.checksum!==d.checksum||r.extensionChecksum!==d.extensionChecksum||
 v.lang!==lang||v.provenance!==provenance||v.nodeId!==r.state.nodeId||r.state.isTerminal||!same(h,r.state.history)||
 !sameContext(confirmedContext,r.state.context)||!sameContext(candidateContext,candidate))return invalid();
 return {workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,checksum:d.checksum,extensionChecksum:d.extensionChecksum,lang,nodeId:r.state.nodeId,history:h,confirmedContext,candidateContext};
}
export function parsePreview(value:unknown,d:Definition,r:Run,candidate:Context,lang:Locale):Preview{
 const v=object(object(value).preview),s=scope(v,d,r,candidate,lang,'candidate-preview');
 const edges=parseEdges(v.edges,d,r.state.nodeId,lang);
 const observations=list(v.observations).map((row,i):Observation=>{
  const o=object(row),e=edges[i];
  if(!e||o.edgeId!==e.id||o.availability!==e.availability||o.allowed!==(e.availability==='pending'?null:e.availability==='available'))return invalid();
  const defs=d.conditions.filter(c=>c.edgeId===e.id);
  const conditions=list(o.conditions).map((item,j):Trace=>{
   const t=object(item),c=defs[j];
   if(!c||t.rule!==c.rule)return invalid();
   if(c.rule==='custom_rule'){
    if(t.result!=='pending'||Object.keys(t).sort().join(',')!=='result,rule')return invalid();
    return {rule:c.rule,result:'pending'};
   }
   if(t.result==='pass'){
    if(Object.keys(t).sort().join(',')!=='result,rule')return invalid();
    return {rule:c.rule,result:'pass'};
   }
   if(t.result!=='fail'||t.reason!=='context_value_failed'||t.ek_code!=='EK-RULE-003')return invalid();
   return {rule:c.rule,result:'fail',reason:t.reason,ek_code:t.ek_code,context:operands(t.context,candidate)};
  });
  const last=conditions.at(-1);
  if(e.availability==='pending'){
   if(e.id!==103||o.blocked!==null||o.pendingReason!=='evaluation_deferred'||!same(conditions,[{rule:'context_value',result:'pass'},{rule:'custom_rule',result:'pending'}]))return invalid();
   return {edgeId:e.id,availability:'pending',allowed:null,conditions,blocked:null,pendingReason:'evaluation_deferred'};
  }
  if(o.pendingReason!==null)return invalid();
  if(e.availability==='available'){
   if(o.blocked!==null||conditions.length!==defs.length||conditions.some(t=>t.result!=='pass'))return invalid();
   return {edgeId:e.id,availability:'available',allowed:true,conditions,blocked:null,pendingReason:null};
  }
  const b=object(o.blocked);
  if(last?.result!=='fail'||conditions.slice(0,-1).some(t=>t.result!=='pass')||b.type!=='condition'||b.rule!==last.rule||b.reason!==last.reason||b.ek_code!==last.ek_code||
   !same(operands(b.context,candidate),last.context))return invalid();
  return {edgeId:e.id,availability:'blocked',allowed:false,conditions,blocked:{type:'condition',rule:last.rule,reason:last.reason,ek_code:last.ek_code,context:last.context},pendingReason:null};
 });
 if(observations.length!==edges.length)return invalid();
 if(sameContext(candidate,r.state.context)&&!same(edges.map(({label,...e})=>e),r.edges.map(({label,...e})=>e)))return invalid();
 return {...s,edges,observations};
}
function matchesScope(p:Scope|null|undefined,r:Run|undefined,c:Context,lang:Locale):boolean{
 return !!p&&!!r&&!r.state.isTerminal&&p.workspaceId===r.workspaceId&&p.runId===r.runId&&p.revision===r.revision&&p.checksum===r.checksum&&p.extensionChecksum===r.extensionChecksum&&p.nodeId===r.state.nodeId&&p.lang===lang&&same(p.history,r.state.history)&&sameContext(p.confirmedContext,r.state.context)&&sameContext(p.candidateContext,c);
}
export function matchesPreview(p:Preview|null|undefined,r:Run|undefined,c:Context,lang:Locale):p is Preview{return matchesScope(p,r,c,lang);}
export function matchesTrial(t:Trial|null|undefined,r:Run|undefined,c:Context,lang:Locale):t is Trial{return matchesScope(t,r,c,lang);}
export function parseTrial(value:unknown,d:Definition,r:Run,p:Preview,candidate:Context,lang:Locale):Trial{
 const v=object(object(value).trial),s=scope(v,d,r,candidate,lang,'isolated-trial-navigation');
 if(!matchesPreview(p,r,candidate,lang)||v.edgeId!==103)return invalid();
 const edge=p.observations.find(o=>o.edgeId===103);
 if(!edge)return invalid();
 if(v.outcome==='accepted'){
  const observed=object(v.observed),history=parseHistory(observed.history),context=parseContext(observed.context);
  if(edge.availability!=='pending'||observed.nodeId!==92||!sameContext(context,candidate)||!same(history,{nodes:[10,92],edges:[103],overflow_policy:'preserve'})||v.rejection!==null)return invalid();
  return {...s,edgeId:103,outcome:'accepted',observed:{nodeId:92,context,history},rejection:null};
 }
 if(v.outcome!=='rejected'||v.observed!==null)return invalid();
 const e=object(v.rejection);
 if(e.ekCode!=='EK-SEC-NAV-002'||e.blockedEkCode!=='EK-RULE-003')return invalid();
 const base={ekCode:e.ekCode,blockedEkCode:e.blockedEkCode} as const;
 let rejection:Rejection;
 if(e.rule==='context_value'&&e.reason==='context_value_failed'&&edge.availability==='blocked'){
  const details=operands(e.details,candidate);
  if(!same(details,edge.blocked?.context))return invalid();
  rejection={...base,rule:e.rule,reason:e.reason,details};
 }else if(e.rule==='custom_rule'&&e.reason==='custom_rule_failed'&&edge.availability==='pending'&&same(e.details,{handler:'full_boxes',args:fixedArgs})){
  rejection={...base,rule:e.rule,reason:e.reason,details:{handler:'full_boxes',args:fixedArgs}};
 }else return invalid();
 return {...s,edgeId:103,outcome:'rejected',observed:null,rejection};
}
/** A UI guard, not an engine authorization token. Pending is not available. */
export function canChoose(p:Preview|null|undefined,t:Trial|null|undefined,r:Run|undefined,edgeId:number,candidate:Context,lang:Locale):boolean{
 if(!matchesPreview(p,r,candidate,lang))return false;
 const e=p.observations.find(o=>o.edgeId===edgeId);
 return !!e&&(e.allowed===true||(edgeId===103&&e.availability==='pending'&&matchesTrial(t,r,candidate,lang)&&t.outcome==='accepted'));
}
export function compareExecution(before:Run,after:Run):'same'|'changed'|'inconsistent'{
 if(before.workspaceId!==after.workspaceId||before.graphCode!==after.graphCode||before.graphRevision!==after.graphRevision||before.checksum!==after.checksum||before.extensionChecksum!==after.extensionChecksum)return 'inconsistent';
 if(before.runId!==after.runId||before.revision!==after.revision)return 'changed';
 return same(before.state,after.state)&&same(before.edges.map(({label,...e})=>e),after.edges.map(({label,...e})=>e))?'same':'inconsistent';
}
export class RequestError extends Error{constructor(public readonly status:number,public readonly ekCode:string|null=null){super('A01 request failed: '+status);}}
async function request(path:string,data?:object,signal?:AbortSignal):Promise<unknown>{
 const r=await fetch('/custom-rules/api/'+path,{credentials:'same-origin',cache:'no-store',signal,...(data?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(data)}:{})});
 if(!r.ok){
  const body:unknown=await r.json().catch(()=>null);
  const code=body&&typeof body==='object'&&'ekCode' in body&&typeof body.ekCode==='string'&&/^EK-[A-Z0-9-]{1,48}$/.test(body.ekCode)?body.ekCode:null;
  throw new RequestError(r.status,code);
 }
 return r.json();
}
export const definition=async()=>parseDefinition(await request('definition'));
export const workspace=async()=>parseWorkspace(await request('workspace'));
export const start=async(d:Definition,w:Workspace,lang:Locale)=>parseRun(await request('run/start',{workspaceId:w.workspaceId,lang}),d,w,lang);
export const read=async(d:Definition,w:Workspace,lang:Locale)=>parseRun(await request('run?lang='+lang),d,w,lang);
export const preview=async(d:Definition,r:Run,candidate:Context,lang:Locale,signal?:AbortSignal)=>parsePreview(await request('run/preview',{workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,lang,candidate},signal),d,r,candidate,lang);
export const trial=async(d:Definition,r:Run,p:Preview,candidate:Context,lang:Locale,signal?:AbortSignal)=>parseTrial(await request('run/trial',{workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,lang,candidate},signal),d,r,p,candidate,lang);
export const reset=async(d:Definition,w:Workspace,r:Run,lang:Locale)=>{
 const next=parseRun(await request('run/reset',{workspaceId:w.workspaceId,runId:r.runId,revision:r.revision,lang}),d,w,lang);
 if(next.runId===r.runId||next.revision===r.revision||next.state.nodeId!==d.rootNodeId||next.state.history.edges.length!==0||!sameContext(next.state.context,d.initialContext))return invalid();
 return next;
};
export const choose=async(d:Definition,w:Workspace,r:Run,p:Preview,t:Trial|undefined,edgeId:number,candidate:Context,lang:Locale)=>{
 if(!canChoose(p,t,r,edgeId,candidate,lang))return invalid();
 return parseRun(await request('run/choose',{workspaceId:w.workspaceId,runId:r.runId,revision:r.revision,edgeId,lang,candidate}),d,w,lang);
};

export type ExtensionSource={handler:string;registration:string;checksum:string};
declare const __A01_EXTENSION_SOURCE__:ExtensionSource;
export const extensionSource:ExtensionSource=__A01_EXTENSION_SOURCE__;
export type GraphSource={json:string;dsl:string;handler:string;registration:string};
/** Validate the server response against inspect and the build's fixed source. */
export function parseSource(value:unknown,d:Definition):GraphSource{
 const v=object(value);
 if(v.graphCode!==d.graphCode||v.graphRevision!==d.graphRevision||v.checksum!==d.checksum||
 v.extensionChecksum!==d.extensionChecksum||d.extensionChecksum!==extensionSource.checksum||
 v.handler!==extensionSource.handler||v.registration!==extensionSource.registration)return invalid();
 const code=(x:unknown)=>typeof x==='string'&&x.length>0&&x.length<=131072?x:invalid();
 const json=code(v.json),dsl=code(v.dsl),fixture=object(JSON.parse(json));
 if(fixture.graph_code!==d.graphCode||fixture.graph_version!==d.graphRevision||fixture.graph_id!==62105||fixture.root_node_id!==d.rootNodeId||
 fixture.strict_validation!==true||fixture.default_lang!=='en'||!same(fixture.allowed_langs,['en','es'])||!same(fixture.outputs,[]))return invalid();
 const observed=parseDefinition({graphCode:fixture.graph_code,graphRevision:fixture.graph_version,checksum:v.checksum,extensionChecksum:v.extensionChecksum,rootNodeId:fixture.root_node_id,
  nodes:fixture.nodes,edges:fixture.edges,initialContext:d.initialContext,extension:d.extension,
  metadata:list(fixture.metadata).map(x=>{const m=object(x);return {nodeId:m.node_id,lang:m.lang,title:m.title,subtitle:m.subtitle??null,description:m.description??null,extras:m.extras??null};}),
  labels:list(fixture.labels).map(x=>{const l=object(x);return {edgeId:l.edge_id,lang:l.lang,text:l.text,description:l.description,extras:l.extras??null};}),
  conditions:list(fixture.conditions).map(x=>{const {edge_id,...c}=object(x);return {edgeId:edge_id,...c};})});
 if(!same(observed,d))return invalid();
 return {json,dsl,handler:code(v.handler),registration:code(v.registration)};
}
export const source=async(d:Definition)=>parseSource(await request('source'),d);
