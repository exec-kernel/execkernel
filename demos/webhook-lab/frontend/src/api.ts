import {parseGraph,type GraphView} from '../shared/contracts/inspection';
import type {Locale} from '../shared/ui/locale';

export const nodes=[10,20,90] as const;
export const edgeIds=[101,201] as const;
export const keys=['product','quantity','warehouse','priority'] as const;
export const url='http://showcase-webhook-http:8082/webhook/receive';
export const event='execkernel.node.terminal';
export type Key=typeof keys[number];
const allowed={product:['monitor-27','keyboard','mouse'],warehouse:['valencia','madrid','barcelona'],priority:['standard','urgent']} as const;
export type Context=Partial<Record<Key,string|number>>;
export type Values=Record<string,string|number>;
export type Draft=Partial<Record<Key,string>>;
export type Input={key:Exclude<Key,'quantity'>;type:'select';label:string;options:{value:string;label:string}[]}|{key:'quantity';type:'number';label:string;min:1;max:100;step:1};
export type Metadata={nodeId:number;lang:Locale;title:string;subtitle:string|null;description:string|null;inputs:Input[]};
export type Definition={graph:GraphView;graphCode:'webhook-lab';graphRevision:'1.0.0';checksum:string;rootNodeId:10;metadata:Metadata[];initialContext:Context;webhook:{nodeId:90;event:typeof event;url:typeof url}};
export type Workspace={workspaceId:string;expiresAt:number};
export type RequestEvidence={method:'POST';url:typeof url;contentType:'application/json';body:string};
export type Delivery={status:'not_triggered';attemptsObserved:0;request:null;httpStatus:null;receivedBody:null}
 |{status:'unconfirmed';attemptsObserved:null;request:null;httpStatus:null;receivedBody:null}
 |{status:'unconfirmed'|'rejected';attemptsObserved:1;request:RequestEvidence;httpStatus:number|null;receivedBody:null}
 |{status:'received';attemptsObserved:1;request:RequestEvidence;httpStatus:200;receivedBody:string};
export type Run={workspaceId:string;runId:string;revision:string;lang:Locale;state:{nodeId:number;isTerminal:boolean;history:{nodes:number[];edges:number[]};context:Context};metadata:Metadata;edges:{id:number;from:number;to:number;label:string;availability:'available';enabled:true}[];delivery:Delivery};

const invalid=():never=>{throw new Error('Invalid Webhook Lab response');};
export const obj=(x:unknown):Record<string,unknown>=>x!==null&&typeof x==='object'&&!Array.isArray(x)?x as Record<string,unknown>:invalid();
const list=(x:unknown):unknown[]=>Array.isArray(x)&&x.length<=40?x:invalid();
export const integer=(x:unknown):number=>typeof x==='number'&&Number.isSafeInteger(x)?x:invalid();
const str=(x:unknown):string=>typeof x==='string'&&x.length>0&&x.length<=8192?x:invalid();
const nullable=(x:unknown):string|null=>x===null?null:typeof x==='string'&&x.length<=4096?x:invalid();
export const hex=(x:unknown,n:number):string=>typeof x==='string'&&x.length===n&&/^[a-f0-9]+$/.test(x)?x:invalid();
const locale=(x:unknown):Locale=>x==='en'||x==='es'?x:invalid();
export const same=(a:unknown,b:unknown)=>JSON.stringify(a)===JSON.stringify(b);
export function fields(x:Record<string,unknown>,expected:readonly string[]){
 if(!same(Object.keys(x).sort(),[...expected].sort()))return invalid();
}
function value(k:Key,x:unknown):string|number{
 if(k==='quantity'){
  const n=integer(x);return n>=1&&n<=100?n:invalid();
 }
 return typeof x==='string'&&(allowed[k] as readonly string[]).includes(x)?x:invalid();
}
export function parseValues(x:unknown,step:number):Values{
 if(step!==0&&step!==1)return invalid();
 const v=obj(x),expected=keys.slice(step*2,step*2+2);fields(v,expected);
 return Object.fromEntries(expected.map(k=>[k,value(k,v[k])]));
}
export function parseContext(x:unknown,step:number):Context{
 if(step<0||step>2)return invalid();
 if(step===0&&Array.isArray(x)&&x.length===0)return {};
 const v=obj(x),expected=keys.slice(0,step*2);fields(v,expected);
 return Object.fromEntries(expected.map(k=>[k,value(k,v[k])]));
}
function input(x:unknown,key:Key):Input{
 const v=obj(x);
 if(v.key!==key)return invalid();
 const label=str(v.label);
 if(key==='quantity'){
  fields(v,['key','type','label','min','max','step']);
  if(v.type!=='number'||v.min!==1||v.max!==100||v.step!==1)return invalid();
  return {key,type:'number',label,min:1,max:100,step:1};
 }
 fields(v,['key','type','label','options']);
 if(v.type!=='select')return invalid();
 const options=list(v.options).map(x=>{const o=obj(x);fields(o,['value','label']);return {value:str(o.value),label:str(o.label)};});
 if(!same(options.map(o=>o.value),allowed[key]))return invalid();
 return {key,type:'select',label,options};
}
function metadata(v:Record<string,unknown>,nodeId:number,lang:Locale):Metadata{
 const step=nodes.findIndex(n=>n===nodeId);
 if(step<0)return invalid();
 const extras=v.extras===null?{}:obj(v.extras);
 const expected=keys.slice(step*2,step*2+2);
 fields(extras,step===2?[]:['inputs']);
 const ins=step===2?[]:list(extras.inputs);
 if(ins.length!==expected.length)return invalid();
 return {nodeId,lang,title:str(v.title),subtitle:nullable(v.subtitle),description:nullable(v.description),inputs:ins.map((x,i)=>input(x,expected[i]!))};
}
export function candidate(draft:Draft,inputs:Input[]):Values|undefined{
 if(inputs.length!==2)return undefined;
 const values:Values={};
 for(const i of inputs){
  const v=draft[i.key];
  if(v===undefined||v==='')return undefined;
  if(i.type==='select'){
   if(!i.options.some(o=>o.value===v))return undefined;
   values[i.key]=v;
  }else{
   if(!/^\d+$/.test(v))return undefined;
   const n=Number(v);
   if(!Number.isSafeInteger(n)||n<i.min||n>i.max||(n-i.min)%i.step!==0)return undefined;
   values[i.key]=n;
  }
 }
 return values;
}
export function parseDefinition(x:unknown):Definition{
 const v=obj(x),graph=parseGraph(v),hook=obj(v.webhook);
 fields(hook,['nodeId','event','url']);
 if(v.graphCode!=='webhook-lab'||v.graphRevision!=='1.0.0'||v.rootNodeId!==10||
 !same(graph.nodes,nodes.map(id=>({id,isTerminal:id===90})))||
 !same(graph.edges,edgeIds.map((id,i)=>({id,fromNode:nodes[i],toNode:nodes[i+1]})))||
 list(v.conditions).length!==0||hook.nodeId!==90||hook.event!==event||hook.url!==url||!same(v.initialContext,[]))return invalid();
 const ms=list(v.metadata).map(x=>{const m=obj(x);return metadata(m,integer(m.nodeId),locale(m.lang));});
 if(ms.length!==6||nodes.some(id=>['en','es'].some(l=>ms.filter(m=>m.nodeId===id&&m.lang===l).length!==1))||
 graph.labels.length!==4||edgeIds.some(id=>['en','es'].some(l=>graph.labels.filter(m=>m.edgeId===id&&m.lang===l).length!==1)))return invalid();
 return {graph,graphCode:'webhook-lab',graphRevision:'1.0.0',checksum:hex(v.checksum,64),rootNodeId:10,metadata:ms,initialContext:{},webhook:{nodeId:90,event,url}};
}
export function parseWorkspace(x:unknown):Workspace{
 const v=obj(x);if(v.app!=='webhook-lab')return invalid();
 return {workspaceId:hex(v.workspaceId,32),expiresAt:integer(v.expiresAt)};
}
const deliveryKeys=['status','attemptsObserved','request','httpStatus','receivedBody'];
export const notTriggered:Delivery={status:'not_triggered',attemptsObserved:0,request:null,httpStatus:null,receivedBody:null};
export const unobserved:Delivery={status:'unconfirmed',attemptsObserved:null,request:null,httpStatus:null,receivedBody:null};
function bodyEvidence(raw:unknown,context:Context,runId:string):string{
 const body=str(raw);
 if(new TextEncoder().encode(body).length>8192)return invalid();
 const b=obj(JSON.parse(body));
 fields(b,['event','version','graph','graph_version','event_id','runtime_event_id','operation_id','timestamp','session_id','context_scope','context','node_id','outputs','subscription_id','delivery_id']);
 if(b.event!==event||b.version!=='1.0'||b.graph!=='webhook-lab'||b.graph_version!=='1.0.0'||
 b.session_id!==runId||b.context_scope!=='result'||b.node_id!==90||!same(b.outputs,[])||
 !same(parseContext(b.context,2),context))return invalid();
 for(const k of ['event_id','runtime_event_id','subscription_id','delivery_id'])hex(b[k],64);
 hex(b.operation_id,32);
 if(typeof b.timestamp!=='string'||!/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/.test(b.timestamp)||!Number.isFinite(Date.parse(b.timestamp)))return invalid();
 return body;
}
/** Only the server's observed HTTP exchange can establish reception. */
export function parseDelivery(x:unknown,context:Context,runId:string,terminal:boolean):Delivery{
 const v=obj(x);fields(v,deliveryKeys);
 const none=v.request===null&&v.httpStatus===null&&v.receivedBody===null;
 if(!terminal)return v.status==='not_triggered'&&v.attemptsObserved===0&&none?{...notTriggered}:invalid();
 if(v.status==='unconfirmed'&&v.attemptsObserved===null&&none)return {...unobserved};
 if(v.attemptsObserved!==1)return invalid();
 const r=obj(v.request);fields(r,['method','url','contentType','body']);
 if(r.method!=='POST'||r.url!==url||r.contentType!=='application/json')return invalid();
 const request:RequestEvidence={method:'POST',url,contentType:'application/json',body:bodyEvidence(r.body,context,runId)};
 const status=v.httpStatus===null?null:integer(v.httpStatus);
 if(status!==null&&(status<100||status>599))return invalid();
 if(v.status==='received'){
  if(status!==200||v.receivedBody!==request.body)return invalid();
  return {status:'received',attemptsObserved:1,request,httpStatus:200,receivedBody:v.receivedBody};
 }
 if(v.receivedBody!==null)return invalid();
 if(v.status==='rejected'){
  if(status===null||(status>=200&&status<300))return invalid();
  return {status:'rejected',attemptsObserved:1,request,httpStatus:status,receivedBody:null};
 }
 if(v.status!=='unconfirmed'||status!==null&&(status<200||status>=300))return invalid();
 return {status:'unconfirmed',attemptsObserved:1,request,httpStatus:status,receivedBody:null};
}
export function parseRun(x:unknown,d:Definition,w:Workspace,lang:Locale):Run{
 const v=obj(obj(x).run),s=obj(v.state),p=obj(v.payload),h=obj(s.history);
 const nodeId=integer(s.nodeId),index=nodes.findIndex(n=>n===nodeId),terminal=index===2,runId=hex(v.runId,32);
 if(index<0||v.workspaceId!==w.workspaceId||v.graphCode!==d.graphCode||v.graphRevision!==d.graphRevision||v.definitionChecksum!==d.checksum||v.lang!==lang||
 s.isTerminal!==terminal||p.nodeId!==nodeId||p.type!==(terminal?'terminal':'node')||!same(h.nodes,nodes.slice(0,index+1))||!same(h.edges,edgeIds.slice(0,index))||h.overflow_policy!=='preserve'||list(p.outputs).length!==0)return invalid();
 const context=parseContext(s.context,index),md=metadata(p,nodeId,lang);
 if(!same(md,d.metadata.find(m=>m.nodeId===nodeId&&m.lang===lang)))return invalid();
 const outgoing=list(p.edges);
 if(outgoing.length!==(terminal?0:1))return invalid();
 const edges=outgoing.map(raw=>{
  const e=obj(raw),id=integer(e.id),from=integer(e.from),to=integer(e.to),labels=list(e.labels),label=obj(labels[0]);
  if(id!==edgeIds[index]||from!==nodeId||to!==nodes[index+1]||e.enabled!==true||e.availability!=='available'||labels.length!==1||label.text!==d.graph.labels.find(l=>l.edgeId===id&&l.lang===lang)?.text)return invalid();
  return {id,from,to,label:str(label.text),availability:'available' as const,enabled:true as const};
 });
 return {workspaceId:w.workspaceId,runId,revision:hex(v.revision,64),lang,state:{nodeId,isTerminal:terminal,history:{nodes:list(h.nodes).map(integer),edges:list(h.edges).map(integer)},context},metadata:md,edges,delivery:parseDelivery(v.delivery,context,runId,terminal)};
}
/** Revision identifies the execution, not the receipt. Only the durable
 * placeholder may acquire a transport observation at that same revision. */
export function receiptCompatible(before:Delivery,after:Delivery):boolean{
 return same(before,after)||before.status==='unconfirmed'&&before.attemptsObserved===null&&after.attemptsObserved===1;
}
export function compareRun(before:Run,after:Run):'same'|'diverged'|'inconsistent'{
 if(before.workspaceId!==after.workspaceId)return 'inconsistent';
 if(before.runId!==after.runId||before.revision!==after.revision)return 'diverged';
 return same(before.state,after.state)&&receiptCompatible(before.delivery,after.delivery)?'same':'inconsistent';
}
async function request(path:string,data?:object):Promise<unknown>{
 const r=await fetch('/webhook-lab/api/'+path,{credentials:'same-origin',cache:'no-store',signal:AbortSignal.timeout(20000),...(data?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(data)}:{})});
 if(!r.ok)throw new Error('Webhook Lab request failed: '+r.status);
 return r.json();
}
export const definition=async()=>parseDefinition(await request('definition'));
export const workspace=async()=>parseWorkspace(await request('workspace'));
export const read=async(d:Definition,w:Workspace,lang:Locale):Promise<Run|null>=>{
 const v=await request('run?lang='+lang);return obj(v).run===null?null:parseRun(v,d,w,lang);
};
export const start=async(d:Definition,w:Workspace,lang:Locale)=>parseRun(await request('run/start',{workspaceId:w.workspaceId,lang}),d,w,lang);
const identity=(r:Run,lang:Locale)=>({workspaceId:r.workspaceId,runId:r.runId,revision:r.revision,lang});
export const choose=async(d:Definition,w:Workspace,r:Run,edgeId:number,values:Values,lang:Locale)=>parseRun(await request('run/choose',{...identity(r,lang),edgeId,values}),d,w,lang);
export const reset=async(d:Definition,w:Workspace,r:Run,lang:Locale)=>parseRun(await request('run/reset',identity(r,lang)),d,w,lang);

export const sourceFiles=['Delivery.php','WebhookLabService.php','receive.cjs'] as const;
export type SourceName=typeof sourceFiles[number];
type SourceReference={fixture:string;files:Record<SourceName,string>};
declare const __A03_SOURCE__:SourceReference;
export const sourceReference=__A03_SOURCE__;
export type GraphSource={json:string;dsl:string};
/** Match the exact installed fixture to the build reference and the verified
 * definition. FlowDSL is returned by the real RC2 exporter, not produced here. */
export function parseSource(value:unknown,d:Definition):GraphSource{
 const v=obj(value);
 fields(v,['graphCode','graphRevision','checksum','json','dsl']);
 const code=(x:unknown)=>typeof x==='string'&&x.length>0&&x.length<=131072?x:invalid();
 if(v.graphCode!==d.graphCode||v.graphRevision!==d.graphRevision||v.checksum!==d.checksum)return invalid();
 const json=code(v.json),dsl=code(v.dsl);
 if(json!==sourceReference.fixture)return invalid();
 const fixture=obj(JSON.parse(json));
 if(fixture.graph_code!==d.graphCode||fixture.graph_id!==62107||fixture.graph_version!==d.graphRevision||
 fixture.root_node_id!==d.rootNodeId||fixture.strict_validation!==true||fixture.default_lang!=='en'||
 !same(fixture.allowed_langs,['en','es'])||!same(fixture.outputs,[]))return invalid();
 const terminal=obj(list(fixture.nodes).find(n=>obj(n).id===90));
 if(!same(terminal.webhooks,[{url,events:[event]}]))return invalid();
 const projection=parseDefinition({graphCode:fixture.graph_code,graphRevision:fixture.graph_version,rootNodeId:fixture.root_node_id,
  checksum:d.checksum,nodes:fixture.nodes,edges:fixture.edges,labels:fixture.labels,
  metadata:list(fixture.metadata).map(x=>{const m=obj(x);return {nodeId:m.node_id,lang:m.lang,title:m.title,subtitle:m.subtitle??null,description:m.description??null,extras:m.extras??null};}),
  conditions:fixture.conditions,initialContext:[],webhook:d.webhook});
 if(!same(projection,d)||!dsl.includes(d.graphCode)||!dsl.includes(event)||!dsl.includes(url))return invalid();
 return {json,dsl};
}
export const source=async(d:Definition)=>parseSource(await request('source'),d);
/** Sources are a fixed build reference. Verify the served fixture first. */
export const implementationSource=async(d:Definition,name:SourceName)=>{
 await source(d);
 if(!sourceFiles.includes(name))return invalid();
 const code=sourceReference.files[name];
 return typeof code==='string'&&code.length>0&&code.length<=131072?code:invalid();
};
